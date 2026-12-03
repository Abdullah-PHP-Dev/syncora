<?php

namespace App\Services\PlatformEngagement;

use App\Jobs\PlatformEngagement\ResolveEngagementAudience;
use App\Jobs\PlatformEngagement\SendEngagementEmail;
use App\Mail\EngagementMail;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\PlatformEngagement\EngagementExecution;
use App\Models\User;
use App\Services\Notifications\Links;
use App\Services\PlatformEngagement\Analytics\SendGridEvents;
use App\Services\PlatformEngagement\Reports\BusinessReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Runs campaigns. Every step is safe to repeat:
 *
 *  1. due campaigns → one execution per period (unique campaign_id + run_key), then the
 *     campaign's next run is moved on with a compare-and-set, so overlapping schedulers
 *     can't both act;
 *  2. the audience is resolved into one delivery row per person (unique execution + user);
 *  3. due deliveries are handed to the queue at the configured rate; each send claims its
 *     row (queued → sending) before mailing, so a retried job never mails twice.
 *
 * A run missed for longer than the campaign's catch-up window (server down, campaign paused)
 * is recorded as missed and never sent late.
 */
class CampaignRunner
{
    public function __construct(
        private ScheduleCalculator $schedule,
        private AudienceResolver $audience,
        private CampaignRenderer $renderer,
        private VariableRegistry $variables,
        private FrequencyCap $caps,
        private EngagementTemplates $templates,
        private BusinessReport $report,
        private AiRecommendations $ai,
    ) {}

    // ── Lifecycle ────────────────────────────────────────────────────────────

    /** Draft/Paused → Active, once everything it needs is in place. */
    public function activate(EngagementCampaign $campaign, User $by): EngagementCampaign
    {
        $campaign->loadMissing('category', 'template.contents');
        $problems = $this->readiness($campaign);
        if ($problems) {
            throw ValidationException::withMessages(['campaign' => $problems]);
        }
        $next = $this->schedule->nextOccurrence($campaign, now());
        $campaign->forceFill(['status' => 'active', 'next_run_at' => $this->schedule->dueAt($campaign, $next), 'updated_by' => $by->id])->save();
        $this->templates->audit($by, $campaign, 'campaign_activated', ['next_run_at' => $campaign->next_run_at?->toIso8601String()]);

        return $campaign;
    }

    public function pause(EngagementCampaign $campaign, User $by): void
    {
        abort_unless($campaign->status === 'active', 422, __('engagement.errors.not_active'));
        $campaign->forceFill(['status' => 'paused', 'updated_by' => $by->id])->save();
        $this->templates->audit($by, $campaign, 'campaign_paused');
    }

    public function archive(EngagementCampaign $campaign, User $by): void
    {
        $campaign->forceFill(['status' => 'archived', 'next_run_at' => null, 'updated_by' => $by->id])->save();
        // Anything not yet sent for it is cancelled.
        EngagementDelivery::where('engagement_campaign_id', $campaign->id)->where('status', EngagementDelivery::QUEUED)
            ->update(['status' => EngagementDelivery::SKIPPED, 'reason' => 'campaign_archived', 'updated_at' => now()]);
        $this->templates->audit($by, $campaign, 'campaign_archived');
    }

    /** @return string[] what stops this campaign from running */
    public function readiness(EngagementCampaign $campaign): array
    {
        $problems = [];
        if (! $campaign->category?->is_active) {
            $problems[] = __('engagement.errors.category_inactive');
        }
        if (! $this->renderer->contentFor($campaign->template, $campaign->default_locale)) {
            $problems[] = __('engagement.errors.no_published_template');
        }
        if (! $this->schedule->nextOccurrence($campaign, now())) {
            $problems[] = __('engagement.errors.no_future_run');
        }
        if (LifecycleTriggers::isTriggered($campaign) && ($campaign->schedule['type'] ?? '') === 'once') {
            $problems[] = __('engagement.errors.trigger_needs_recurring');
        }
        if ($campaign->sender_email && ! in_array(mb_strtolower($campaign->sender_email), $this->allowedSenders(), true)) {
            $problems[] = __('engagement.errors.sender_not_allowed');
        }

        return $problems;
    }

    public function allowedSenders(): array
    {
        return array_values(array_unique(array_map('mb_strtolower', array_filter(array_merge(
            config('engagement.allowed_senders', []), [config('engagement.from.address'), \App\Services\PlatformEmails\EmailBranding::get()['sender_email'] ?? null],
        )))));
    }

    // ── Scheduler (engagement:run, every minute) ─────────────────────────────

    /** @return array{started: int, missed: int} */
    public function startDue(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $counts = ['started' => 0, 'missed' => 0];
        EngagementCampaign::with('category')->where('status', 'active')->whereNotNull('next_run_at')->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')->limit(50)->get()
            ->each(function (EngagementCampaign $campaign) use ($now, &$counts) {
                $due = $campaign->next_run_at;
                $occurrence = $this->schedule->occurrenceFor($campaign, $due);
                $next = $this->schedule->nextOccurrence($campaign, $occurrence);
                // Compare-and-set: only the runner that moves next_run_at on starts this period.
                $moved = EngagementCampaign::whereKey($campaign->id)->where('status', 'active')->where('next_run_at', $due)->update([
                    'next_run_at' => $next ? $this->schedule->dueAt($campaign, $next) : null,
                    'status' => $next ? 'active' : 'completed',
                    'last_run_at' => $now, 'updated_at' => now(),
                ]);
                if (! $moved) {
                    return;
                }
                $missed = $now->gt($this->schedule->lastSendAt($campaign, $occurrence));
                $execution = $this->createExecution($campaign, $this->schedule->runKey($campaign, $occurrence), 'schedule', $occurrence, null, $missed ? 'missed' : 'pending');
                if (! $execution) {
                    return; // this period already has its run
                }
                if ($missed) {
                    $counts['missed']++;
                    Log::info('Engagement campaign run missed its window; not sent late.', ['campaign' => $campaign->id, 'run' => $execution->run_key]);

                    return;
                }
                $counts['started']++;
                ResolveEngagementAudience::dispatch($execution->id)->onQueue(config('engagement.queue'));
            });

        return $counts;
    }

    /** "Run now": a separate run with its own key (an extra send, never a replacement for the scheduled one). */
    public function runNow(EngagementCampaign $campaign, User $by): EngagementExecution
    {
        abort_unless($campaign->status === 'active', 422, __('engagement.errors.not_active'));
        $occurrence = CarbonImmutable::now($campaign->timezone);
        $execution = $this->createExecution($campaign, 'manual:'.Str::uuid(), 'manual', $occurrence, $by, 'pending');
        ResolveEngagementAudience::dispatch($execution->id)->onQueue(config('engagement.queue'));
        $this->templates->audit($by, $campaign, 'campaign_run_manually', ['execution' => $execution->id]);

        return $execution;
    }

    private function createExecution(EngagementCampaign $campaign, string $runKey, string $trigger, CarbonImmutable $occurrence, ?User $by, string $status): ?EngagementExecution
    {
        $inserted = DB::table('engagement_executions')->insertOrIgnore([[
            'engagement_campaign_id' => $campaign->id, 'run_key' => $runKey, 'trigger' => $trigger, 'status' => $status,
            'scheduled_for' => ScheduleCalculator::db($occurrence), 'started_by' => $by?->id, 'created_at' => now(), 'updated_at' => now(),
            'finished_at' => $status === 'missed' ? now() : null,
        ]]);

        return $inserted ? EngagementExecution::where('engagement_campaign_id', $campaign->id)->where('run_key', $runKey)->first() : null;
    }

    // ── Audience → delivery rows ─────────────────────────────────────────────

    public function resolve(int $executionId): void
    {
        // Claim: only one worker resolves a run.
        if (! EngagementExecution::whereKey($executionId)->where('status', 'pending')->update(['status' => 'resolving', 'started_at' => now(), 'updated_at' => now()])) {
            return;
        }
        $execution = EngagementExecution::with('campaign.category')->findOrFail($executionId);
        $campaign = $execution->campaign;
        // scheduled_for is the occurrence itself (wall clock in the campaign's timezone).
        $occurrence = CarbonImmutable::instance($execution->scheduled_for)->setTimezone($campaign->timezone);
        $deadline = $this->deadline($execution, $campaign, $occurrence);
        $rows = [];
        $flush = function () use (&$rows) {
            if ($rows) {
                DB::table('engagement_deliveries')->insertOrIgnore($rows);
                $rows = [];
            }
        };

        try {
            $this->audience->each($campaign, function (User $person, ?string $reason, ?string $episode = null) use (&$rows, $flush, $execution, $campaign, $occurrence, $deadline) {
                $at = $execution->trigger === 'manual' ? now() : $this->schedule->sendTimeFor($campaign, $occurrence, $person->timezone);
                if (! $reason && $at->gt($deadline)) {
                    $reason = 'missed_window';
                }
                $rows[] = [
                    'engagement_execution_id' => $execution->id, 'engagement_campaign_id' => $campaign->id, 'user_id' => $person->id,
                    'email' => mb_substr((string) $person->email, 0, 191), 'locale' => $this->audience->locale($person) ?: $campaign->default_locale,
                    'status' => $reason ? EngagementDelivery::SKIPPED : EngagementDelivery::QUEUED, 'reason' => $reason, 'episode' => $episode,
                    'scheduled_for' => ScheduleCalculator::db($at->max(CarbonImmutable::now())), 'created_at' => now(), 'updated_at' => now(),
                ];
                if (count($rows) >= 500) {
                    $flush();
                }
            });
            $flush();
            $execution->forceFill(['status' => 'sending'])->save();
            $execution->refreshCounts();
        } catch (\Throwable $e) {
            $execution->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()])->save();
            throw $e;
        }
        $this->finish($execution);
    }

    // ── Delivery ─────────────────────────────────────────────────────────────

    /** Hands due deliveries to the queue, at most the configured number per minute. */
    public function dispatchDue(): int
    {
        $limit = max(1, (int) EngagementSettings::get('send_rate_per_minute'));
        $ids = EngagementDelivery::where('status', EngagementDelivery::QUEUED)->where('scheduled_for', '<=', now())
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(15)))
            ->whereIn('engagement_campaign_id', EngagementCampaign::whereIn('status', ['active', 'completed'])->select('id'))
            ->orderBy('scheduled_for')->limit($limit)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        EngagementDelivery::whereIn('id', $ids)->update(['dispatched_at' => now()]);
        foreach ($ids as $id) {
            SendEngagementEmail::dispatch($id)->onQueue(config('engagement.queue'));
        }

        return $ids->count();
    }

    /** @return string the delivery's status afterwards */
    public function send(int $deliveryId): string
    {
        $delivery = EngagementDelivery::find($deliveryId);
        if (! $delivery || $delivery->status !== EngagementDelivery::QUEUED) {
            return $delivery?->status ?? 'missing';
        }
        // One person at a time, so the frequency cap can't be raced by two campaigns.
        $lock = Cache::lock('engagement-person:'.($delivery->user_id ?? $delivery->email), 60);
        if (! $lock->get()) {
            $delivery->forceFill(['dispatched_at' => null])->save();

            return EngagementDelivery::QUEUED;
        }
        try {
            // Claim the row: from here on this email can be sent at most once.
            if (! EngagementDelivery::whereKey($delivery->id)->where('status', EngagementDelivery::QUEUED)
                ->update(['status' => EngagementDelivery::SENDING, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()])) {
                return 'claimed';
            }
            $delivery->refresh();

            return $this->deliver($delivery);
        } finally {
            $lock->release();
        }
    }

    private function deliver(EngagementDelivery $delivery): string
    {
        $execution = EngagementExecution::with('campaign.category', 'campaign.template.contents')->find($delivery->engagement_execution_id);
        $campaign = $execution?->campaign;
        $person = $delivery->user_id ? User::find($delivery->user_id) : null;
        $skip = fn (string $reason) => tap(EngagementDelivery::SKIPPED, fn () => $delivery->forceFill(['status' => EngagementDelivery::SKIPPED, 'reason' => $reason])->save());

        if (! $campaign || $campaign->status === 'archived') {
            return $skip('campaign_archived');
        }
        if ($campaign->status === 'paused') {
            $delivery->forceFill(['status' => EngagementDelivery::QUEUED, 'dispatched_at' => null, 'attempts' => max(0, $delivery->attempts - 1)])->save();

            return EngagementDelivery::QUEUED;
        }
        if (! $person) {
            return $skip('account_deleted');
        }
        $occurrence = CarbonImmutable::instance($execution->scheduled_for)->setTimezone($campaign->timezone);
        if (now()->gt($this->deadline($execution, $campaign, $occurrence))) {
            return $skip('missed_window');
        }
        if ($reason = $this->audience->reasonFor($person, $campaign)) {
            return $skip($reason);
        }
        // A lifecycle email only while the person is still in that stage (e.g. not after they came back).
        if (! $this->audience->stillInTrigger($person, $campaign, $delivery->episode)) {
            return $skip('no_longer_applies');
        }
        if (! $campaign->ignore_caps && ($reason = $this->caps->exceeded($person->id, $delivery->id))) {
            return $skip($reason);
        }
        $found = $this->renderer->contentFor($campaign->template, $delivery->locale ?: $campaign->default_locale);
        if (! $found) {
            $delivery->forceFill(['status' => EngagementDelivery::FAILED, 'reason' => 'no_published_template', 'failed_at' => now()])->save();

            return EngagementDelivery::FAILED;
        }
        [$content, $locale] = $found;

        try {
            $noData = false;
            $sent = Links::withPublicRoot(function () use ($campaign, $person, $content, $locale, $occurrence, $delivery, &$noData) {
                $vars = $this->variables->values($person, $campaign, $locale, $occurrence);
                // A report with nothing to report is not sent (never an email of empty or made-up figures).
                if (BusinessReport::lacksData($vars, (array) $campaign->skip_without_data)) {
                    $noData = true;

                    return null;
                }
                if ($campaign->category) {
                    $vars['unsubscribe_url'] = PreferenceService::unsubscribeUrl($person, $campaign->category, $delivery->id);
                }
                if (AiRecommendations::wanted($campaign, $content)) {
                    $vars['recommendation'] = $this->ai->for($person, $campaign, $vars, $locale)['text'];
                }
                $layout = $this->renderer->layout($campaign, $content, $vars, $locale);
                // Tagged with its delivery id so the provider's events (delivered, bounce, open…) can be matched back.
                $headers = config('engagement.provider') === 'sendgrid' ? SendGridEvents::headers($delivery->id) : [];
                $mail = new EngagementMail($layout, $locale, $this->sender($campaign), 'slz-eng-'.$delivery->id, $headers);

                return $this->mailer()->to($delivery->email)->send($mail);
            });
            if ($noData) {
                return $skip('no_report_data');
            }
            $delivery->forceFill(['status' => EngagementDelivery::SENT, 'locale' => $locale, 'sent_at' => now(), 'error' => null,
                'provider_message_id' => $sent?->getMessageId() ? mb_substr($sent->getMessageId(), 0, 191) : null])->save();

            return EngagementDelivery::SENT;
        } catch (\Throwable $e) {
            report($e);
            $retry = $delivery->attempts < (int) config('engagement.max_attempts', 3);
            $delivery->forceFill($retry
                ? ['status' => EngagementDelivery::QUEUED, 'dispatched_at' => null, 'scheduled_for' => now()->addMinutes(5 * $delivery->attempts), 'error' => mb_substr($e->getMessage(), 0, 500)]
                : ['status' => EngagementDelivery::FAILED, 'reason' => 'send_error', 'failed_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return $delivery->status;
        }
    }

    /** The last moment this run may still send (a manual run: its catch-up hours from when it was started). */
    private function deadline(EngagementExecution $execution, EngagementCampaign $campaign, CarbonImmutable $occurrence): CarbonImmutable
    {
        return $execution->trigger === 'manual'
            ? CarbonImmutable::instance($execution->created_at)->addHours(max(1, (int) $campaign->catch_up_hours))
            : $this->schedule->lastSendAt($campaign, $occurrence);
    }

    /** Closes sends a dead worker left half-way (never retried: it may have gone out) and finished runs. */
    public function finalize(): void
    {
        EngagementDelivery::where('status', EngagementDelivery::SENDING)->where('updated_at', '<', now()->subMinutes((int) config('engagement.stale_sending_minutes', 60)))
            ->update(['status' => EngagementDelivery::FAILED, 'reason' => 'interrupted', 'failed_at' => now(), 'updated_at' => now()]);
        EngagementExecution::where('status', 'sending')->orderBy('id')->limit(100)->get()->each(fn (EngagementExecution $e) => $this->finish($e));
    }

    private function finish(EngagementExecution $execution): void
    {
        $execution->refreshCounts();
        $open = EngagementDelivery::where('engagement_execution_id', $execution->id)->whereIn('status', [EngagementDelivery::QUEUED, EngagementDelivery::SENDING])->exists();
        if (! $open) {
            $execution->forceFill(['status' => 'completed', 'finished_at' => $execution->finished_at ?? now()])->save();
        }
    }

    // ── Dry run (never sends, never writes) ──────────────────────────────────

    public function dryRun(EngagementCampaign $campaign, ?CarbonImmutable $at = null, int $samples = 3): array
    {
        $campaign->loadMissing('category', 'template.contents');
        $at ??= $this->schedule->nextOccurrence($campaign, now()) ?: CarbonImmutable::now($campaign->timezone);
        $estimate = $this->audience->estimate($campaign, 50);
        $previews = [];
        foreach (collect($estimate['samples'])->whereNull('reason')->take($samples) as $row) {
            $person = User::find($row['id']);
            $found = $person ? $this->renderer->contentFor($campaign->template, $row['locale'] ?: $campaign->default_locale, true) : null;
            if (! $found) {
                continue;
            }
            [$content, $locale] = $found;
            $vars = $this->variables->values($person, $campaign, $locale, $at);
            $recommendation = AiRecommendations::wanted($campaign, $content)
                ? $this->ai->for($person, $campaign, $vars, $locale, generate: false) // never calls the AI
                : ['text' => $vars['recommendation'] ?? '', 'source' => 'rules'];
            $vars['recommendation'] = $recommendation['text'];
            $layout = $this->renderer->layout($campaign, $content, $vars, $locale);
            $figures = array_filter(array_intersect_key($vars, $this->report->definitions()), fn ($v) => $v !== '');
            $previews[] = ['to' => $row['email'], 'locale' => $locale, 'subject' => $layout['subject'], 'figures' => $figures, 'recommendation' => $recommendation,
                'period' => $vars['report_period_label'] ?? '', 'skip' => BusinessReport::lacksData($vars, (array) $campaign->skip_without_data)];
        }

        return [
            'estimate' => $estimate,
            'previews' => $previews,
            'readiness' => $this->readiness($campaign),
            'upcoming' => array_map(fn ($o) => $o->toIso8601String(), $this->schedule->upcoming($campaign, 10)),
            'run_key' => $campaign->id ? $this->schedule->runKey($campaign, $at) : null,
            'ai' => $campaign->ai_recommendation ? $this->ai->estimate($estimate['eligible']) : null,
            'trigger' => LifecycleTriggers::isTriggered($campaign) ? $campaign->trigger : null,
        ];
    }

    public function sender(EngagementCampaign $campaign): array
    {
        $brand = \App\Services\PlatformEmails\EmailBranding::get();
        $email = $campaign->sender_email && in_array(mb_strtolower($campaign->sender_email), $this->allowedSenders(), true)
            ? $campaign->sender_email : (config('engagement.from.address') ?: $brand['sender_email']);

        return ['email' => $email, 'name' => $campaign->sender_name ?: (config('engagement.from.name') ?: $brand['sender_name']), 'reply_to' => $brand['reply_to']];
    }

    public function mailer()
    {
        return config('engagement.mailer') ? Mail::mailer(config('engagement.mailer')) : Mail::mailer();
    }
}
