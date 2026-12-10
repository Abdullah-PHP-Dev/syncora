<?php

namespace App\Services\Outreach;

use App\Jobs\Outreach\ResolveOutreachAudience;
use App\Jobs\Outreach\SendOutreachEmail;
use App\Mail\EngagementMail;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\OutreachCampaign;
use App\Models\Outreach\OutreachDelivery;
use App\Models\User;
use App\Services\Notifications\Links;
use App\Services\Outreach\Import\ContactImporter;
use App\Services\PlatformEmails\EmailBranding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Runs outreach campaigns. Every step is safe to repeat:
 *  1. a due campaign moves scheduled → processing with a compare-and-set (one scheduler wins);
 *  2. its audience becomes one delivery row per eligible contact (unique campaign + contact);
 *  3. due deliveries are queued at the configured per-minute rate and daily limit; each send
 *     claims its row (queued → sending) before mailing, so a retried job never mails twice.
 * Eligibility (consent, suppression, unsubscribe, exclusion) is checked again right before
 * each email, so a contact who unsubscribed after launch is never emailed.
 */
class OutreachRunner
{
    public function __construct(private OutreachAudience $audience, private OutreachRenderer $renderer, private OutreachAudit $audit) {}

    // ── Lifecycle ────────────────────────────────────────────────────────────

    /** @return string[] what stops this campaign from launching */
    public function readiness(OutreachCampaign $campaign): array
    {
        $campaign->loadMissing('template.contents');
        $problems = [];
        $found = $this->renderer->contentFor($campaign->template, $campaign->locale);
        if (! $found) {
            $problems[] = __('outreach.readiness.no_template');
        } else {
            if ($unsupported = $this->renderer->unsupportedVariables($campaign, $found[0])) {
                $problems[] = __('outreach.readiness.unsupported_variables', ['vars' => implode(', ', array_map(fn ($v) => '{{ '.$v.' }}', $unsupported))]);
            }
            if (trim((string) ($campaign->subject ?: ($found[0]['subject'] ?? ''))) === '') {
                $problems[] = __('outreach.readiness.no_subject');
            }
        }
        if (! $this->allowedSenders()) {
            $problems[] = __('outreach.readiness.no_sender_configured');
        } elseif ($campaign->sender_email && ! in_array(mb_strtolower($campaign->sender_email), $this->allowedSenders(), true)) {
            $problems[] = __('outreach.readiness.sender_not_allowed');
        }
        if (config('outreach.require_dedicated_mailer') && ! config('outreach.mailer')) {
            $problems[] = __('outreach.readiness.no_dedicated_mailer');
        }
        if (config('outreach.mailer') && ! config('mail.mailers.'.config('outreach.mailer'))) {
            $problems[] = __('outreach.readiness.unknown_mailer', ['mailer' => config('outreach.mailer')]);
        }
        if ($this->audience->estimate((array) $campaign->audience)['eligible'] === 0) {
            $problems[] = __('outreach.readiness.no_eligible');
        }

        return $problems;
    }

    /** Draft → Scheduled (now or at a time). Nothing is sent while OUTREACH_SENDING_ENABLED is off. */
    public function launch(OutreachCampaign $campaign, User $by, ?\DateTimeInterface $at = null): void
    {
        abort_unless($campaign->status === 'draft', 422, __('outreach.errors.not_draft'));
        if ($problems = $this->readiness($campaign)) {
            throw ValidationException::withMessages(['campaign' => $problems]);
        }
        $moved = OutreachCampaign::whereKey($campaign->id)->where('status', 'draft')
            ->update(['status' => 'scheduled', 'scheduled_at' => $at ?? now(), 'updated_by' => $by->id, 'updated_at' => now(), 'error' => null]);
        abort_unless($moved, 422, __('outreach.errors.not_draft'));
        $this->audit->log($by, $campaign, 'campaign_launched', ['scheduled_at' => ($at ?? now())->format(DATE_ATOM)]);
    }

    /** Scheduled → Draft (to edit it again before anything was queued). */
    public function unschedule(OutreachCampaign $campaign, User $by): void
    {
        abort_unless(OutreachCampaign::whereKey($campaign->id)->where('status', 'scheduled')->update(['status' => 'draft', 'updated_by' => $by->id, 'updated_at' => now()]), 422);
        $this->audit->log($by, $campaign, 'campaign_unscheduled');
    }

    public function pause(OutreachCampaign $campaign, User $by): void
    {
        abort_unless(in_array($campaign->status, ['scheduled', 'processing', 'sending'], true), 422, __('outreach.errors.cannot_pause'));
        $moved = OutreachCampaign::whereKey($campaign->id)->where('status', $campaign->status)
            ->update(['status' => 'paused', 'paused_from' => $campaign->status, 'updated_by' => $by->id, 'updated_at' => now()]);
        abort_unless($moved, 422, __('outreach.errors.cannot_pause'));
        $this->audit->log($by, $campaign, 'campaign_paused');
    }

    public function resume(OutreachCampaign $campaign, User $by): void
    {
        abort_unless($campaign->status === 'paused', 422);
        // Queued emails go on; a campaign paused before its audience was resolved waits for the scheduler again.
        $to = OutreachDelivery::where('outreach_campaign_id', $campaign->id)->exists() ? 'sending' : 'scheduled';
        OutreachCampaign::whereKey($campaign->id)->where('status', 'paused')->update(['status' => $to, 'paused_from' => null, 'updated_by' => $by->id, 'updated_at' => now()]);
        $this->audit->log($by, $campaign, 'campaign_resumed');
    }

    public function cancel(OutreachCampaign $campaign, User $by): void
    {
        abort_unless(in_array($campaign->status, ['scheduled', 'processing', 'sending', 'paused'], true), 422, __('outreach.errors.cannot_cancel'));
        OutreachCampaign::whereKey($campaign->id)->update(['status' => 'cancelled', 'completed_at' => now(), 'updated_by' => $by->id, 'updated_at' => now()]);
        OutreachDelivery::where('outreach_campaign_id', $campaign->id)->where('status', OutreachDelivery::QUEUED)
            ->update(['status' => OutreachDelivery::SKIPPED, 'reason' => 'campaign_cancelled', 'updated_at' => now()]);
        $this->audit->log($by, $campaign, 'campaign_cancelled');
    }

    // ── Scheduler (outreach:run, every minute) ───────────────────────────────

    public function startDue(): int
    {
        $started = 0;
        OutreachCampaign::where('status', 'scheduled')->where('scheduled_at', '<=', now())->orderBy('scheduled_at')->limit(20)->pluck('id')
            ->each(function (int $id) use (&$started) {
                if (OutreachCampaign::whereKey($id)->where('status', 'scheduled')->update(['status' => 'processing', 'started_at' => now(), 'updated_at' => now()])) {
                    $started++;
                    ContactImporter::queued()
                        ? ResolveOutreachAudience::dispatch($id)->onQueue(config('outreach.queue'))
                        : $this->resolve($id);
                }
            });

        return $started;
    }

    public function resolve(int $campaignId): void
    {
        $lock = Cache::lock('outreach-resolve:'.$campaignId, 900);
        if (! $lock->get()) {
            return;
        }
        try {
            $campaign = OutreachCampaign::find($campaignId);
            if (! $campaign || $campaign->status !== 'processing') {
                return;
            }
            $audience = (array) $campaign->audience;
            $total = $this->audience->query($audience)->count();
            $this->audience->query($audience)->eligible()->select('external_contacts.id', 'external_contacts.email')
                ->chunkById(1000, function ($contacts) use ($campaign) {
                    $now = now();
                    DB::table('outreach_deliveries')->insertOrIgnore($contacts->map(fn ($c) => [
                        'outreach_campaign_id' => $campaign->id, 'external_contact_id' => $c->id, 'email' => $c->email,
                        'status' => OutreachDelivery::QUEUED, 'scheduled_for' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ])->all());
                }, 'external_contacts.id', 'id');
            $queued = OutreachDelivery::where('outreach_campaign_id', $campaign->id)->count();
            // Only if nobody paused or cancelled it meanwhile.
            OutreachCampaign::whereKey($campaign->id)->where('status', 'processing')->update([
                'status' => $queued ? 'sending' : 'completed', 'completed_at' => $queued ? null : now(),
                'audience_total' => $total, 'audience_excluded' => max(0, $total - $queued), 'updated_at' => now(),
            ]);
            OutreachCampaign::whereKey($campaign->id)->where('status', 'paused')->update(['audience_total' => $total, 'audience_excluded' => max(0, $total - $queued)]);
        } catch (\Throwable $e) {
            OutreachCampaign::whereKey($campaignId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Sends due deliveries - at most the per-minute rate, never past the daily limit, nothing unless
     * sending is enabled. Cron mode sends them here, one by one, until the deadline; queue mode hands
     * them to the queue.
     */
    public function dispatchDue(?float $deadline = null): int
    {
        if (! config('outreach.sending_enabled')) {
            return 0;
        }
        $today = OutreachDelivery::where(fn ($q) => $q->where('sent_at', '>=', now()->startOfDay())->orWhere('status', OutreachDelivery::SENDING))->count();
        // Runs can come more often than once a minute (scheduler + admin pages), so the rate counts real sends of the last 60 seconds.
        $lastMinute = OutreachDelivery::where('sent_at', '>', now()->subMinute())->count();
        $limit = min(max(0, max(1, (int) config('outreach.limits.send_rate_per_minute')) - $lastMinute), max(0, (int) config('outreach.limits.daily_limit') - $today));
        if ($limit <= 0) {
            return 0;
        }
        $ids = OutreachDelivery::where('status', OutreachDelivery::QUEUED)->where('scheduled_for', '<=', now())
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(15)))
            ->whereIn('outreach_campaign_id', OutreachCampaign::where('status', 'sending')->select('id'))
            ->orderBy('scheduled_for')->orderBy('id')->limit($limit)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        if (! ContactImporter::queued()) {
            $sent = 0;
            foreach ($ids as $id) {
                if ($deadline && microtime(true) >= $deadline) {
                    break; // the rest goes out in the next run
                }
                // Only count emails the mail server accepted (a failed attempt is retried later).
                $sent += $this->send($id) === OutreachDelivery::SENT ? 1 : 0;
            }

            return $sent;
        }
        OutreachDelivery::whereIn('id', $ids)->update(['dispatched_at' => now()]);
        foreach ($ids as $id) {
            SendOutreachEmail::dispatch($id)->onQueue(config('outreach.queue'));
        }

        return $ids->count();
    }

    /** @return string the delivery's status afterwards */
    public function send(int $deliveryId): string
    {
        $delivery = OutreachDelivery::find($deliveryId);
        if (! $delivery || $delivery->status !== OutreachDelivery::QUEUED) {
            return $delivery?->status ?? 'missing';
        }
        // Claim the row: from here on this email can be sent at most once.
        if (! OutreachDelivery::whereKey($delivery->id)->where('status', OutreachDelivery::QUEUED)
            ->update(['status' => OutreachDelivery::SENDING, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()])) {
            return 'claimed';
        }
        $delivery->refresh();

        return $this->deliver($delivery);
    }

    private function deliver(OutreachDelivery $delivery): string
    {
        $campaign = OutreachCampaign::with('template.contents')->find($delivery->outreach_campaign_id);
        $skip = function (string $reason) use ($delivery) {
            $delivery->forceFill(['status' => OutreachDelivery::SKIPPED, 'reason' => $reason])->save();

            return OutreachDelivery::SKIPPED;
        };
        $requeue = function () use ($delivery) {
            $delivery->forceFill(['status' => OutreachDelivery::QUEUED, 'dispatched_at' => null, 'attempts' => max(0, $delivery->attempts - 1)])->save();

            return OutreachDelivery::QUEUED;
        };

        if (! $campaign || in_array($campaign->status, ['cancelled', 'failed'], true)) {
            return $skip('campaign_cancelled');
        }
        if ($campaign->status === 'paused' || ! config('outreach.sending_enabled')) {
            return $requeue();
        }
        $contact = $delivery->external_contact_id ? ExternalContact::find($delivery->external_contact_id) : null;
        if (! $contact) {
            return $skip('contact_deleted');
        }
        if ($contact->email !== $delivery->email) {
            return $skip('email_changed');
        }
        if ($reason = $contact->ineligibleReason()) {
            return $skip($reason);
        }
        $found = $this->renderer->contentFor($campaign->template, $campaign->locale);
        if (! $found) {
            $delivery->forceFill(['status' => OutreachDelivery::FAILED, 'reason' => 'no_published_template', 'failed_at' => now()])->save();

            return OutreachDelivery::FAILED;
        }
        [$content, $locale] = $found;

        try {
            $sent = Links::withPublicRoot(function () use ($campaign, $contact, $content, $locale, $delivery) {
                $vars = $this->renderer->values($contact->variables(), $locale, self::unsubscribeUrl($delivery));
                $layout = $this->renderer->layout($campaign, $content, $vars, $locale);
                $headers = config('outreach.provider') === 'sendgrid' ? OutreachEvents::headers($delivery->id) : [];
                $mail = new EngagementMail($layout, $locale, $this->sender($campaign), 'slz-out-'.$delivery->id, $headers);

                return $this->mailer()->to($delivery->email)->send($mail);
            });
            $delivery->forceFill(['status' => OutreachDelivery::SENT, 'sent_at' => now(), 'error' => null, 'reason' => null,
                'provider_message_id' => $sent?->getMessageId() ? mb_substr($sent->getMessageId(), 0, 191) : null])->save();
            ExternalContact::whereKey($contact->id)->update(['last_emailed_at' => now()]);

            return OutreachDelivery::SENT;
        } catch (\Throwable $e) {
            report($e);
            // Temporary failures are retried with a growing delay; after the last attempt it is failed.
            $retry = $delivery->attempts < (int) config('outreach.limits.max_attempts', 3);
            $delivery->forceFill($retry
                ? ['status' => OutreachDelivery::QUEUED, 'dispatched_at' => null, 'scheduled_for' => now()->addMinutes(5 * $delivery->attempts), 'error' => mb_substr($e->getMessage(), 0, 500)]
                : ['status' => OutreachDelivery::FAILED, 'reason' => 'send_error', 'failed_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return $delivery->status;
        }
    }

    /** Closes sends a dead worker left half-way (never retried: it may have gone out) and finished campaigns. */
    public function finalize(): void
    {
        OutreachDelivery::where('status', OutreachDelivery::SENDING)->where('updated_at', '<', now()->subMinutes((int) config('outreach.limits.stale_sending_minutes', 60)))
            ->update(['status' => OutreachDelivery::FAILED, 'reason' => 'interrupted', 'failed_at' => now(), 'updated_at' => now()]);
        OutreachCampaign::where('status', 'sending')->limit(100)->pluck('id')->each(function (int $id) {
            $open = OutreachDelivery::where('outreach_campaign_id', $id)->whereIn('status', [OutreachDelivery::QUEUED, OutreachDelivery::SENDING])->exists();
            if (! $open) {
                OutreachCampaign::whereKey($id)->where('status', 'sending')->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    // ── Test email (one address, sample data) ────────────────────────────────

    public function sendTest(OutreachCampaign $campaign, string $to, User $by): void
    {
        $campaign->loadMissing('template.contents');
        $found = $this->renderer->contentFor($campaign->template, $campaign->locale, true);
        if (! $found) {
            throw ValidationException::withMessages(['test' => __('outreach.readiness.no_template')]);
        }
        [$content, $locale] = $found;
        Links::withPublicRoot(function () use ($campaign, $content, $locale, $to) {
            $vars = $this->renderer->values(OutreachRenderer::SAMPLE, $locale, url('/outreach/unsubscribe/sample'));
            $layout = $this->renderer->layout($campaign, $content, $vars, $locale);
            $layout['subject'] = '['.__('outreach.campaigns.test_prefix', [], $locale).'] '.$layout['subject'];
            $layout['test'] = true;
            $this->mailer()->to($to)->send(new EngagementMail($layout, $locale, $this->sender($campaign), 'slz-out-test-'.$campaign->id));
        });
        $this->audit->log($by, $campaign, 'campaign_test_sent', ['to' => $to]);
    }

    // ── Sender ───────────────────────────────────────────────────────────────

    public function allowedSenders(): array
    {
        return array_values(array_unique(array_map('mb_strtolower', array_filter(array_merge(
            (array) config('outreach.allowed_senders', []), [config('outreach.from.address')],
        )))));
    }

    public function sender(OutreachCampaign $campaign): array
    {
        $brand = EmailBranding::get();
        $email = $campaign->sender_email && in_array(mb_strtolower($campaign->sender_email), $this->allowedSenders(), true)
            ? $campaign->sender_email : (config('outreach.from.address') ?: $brand['sender_email']);

        return ['email' => $email, 'name' => $campaign->sender_name ?: (config('outreach.from.name') ?: $brand['sender_name']),
            'reply_to' => $campaign->reply_to ?: $brand['reply_to']];
    }

    public function mailer()
    {
        return config('outreach.mailer') ? Mail::mailer(config('outreach.mailer')) : Mail::mailer();
    }

    /** Signed, long-lived (unsubscribing must work long after the email was sent). No login needed. */
    public static function unsubscribeUrl(OutreachDelivery $delivery): string
    {
        return URL::signedRoute('outreach.unsubscribe', ['delivery' => $delivery->id]);
    }
}
