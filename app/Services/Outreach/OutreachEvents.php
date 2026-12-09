<?php

namespace App\Services\Outreach;

use App\Models\Notifications\EmailSuppression;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\OutreachDelivery;
use App\Models\Outreach\OutreachSuppression;
use App\Services\PlatformEngagement\Analytics\SendGridEvents;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Outreach delivery events (verified SendGrid webhook + the email's own unsubscribe link):
 *  - first occurrence sets the delivery's delivered/opened/clicked/bounced/complained/unsubscribed time;
 *  - automated opens (privacy prefetch) are stored but never count as an open;
 *  - hard bounce → contact "bounced", address suppressed for outreach AND all platform mail (it doesn't exist);
 *  - complaint → contact "complained", suppressed for outreach;
 *  - unsubscribe → contact "unsubscribed", suppressed for outreach.
 * An event is stored once (provider + event id). Reuses the Platform Engagement SendGrid
 * normalizer; outreach emails carry "out_delivery" instead of "eng_delivery".
 */
class OutreachEvents
{
    private const FIRST = ['delivered' => 'delivered_at', 'opened' => 'opened_at', 'clicked' => 'clicked_at', 'bounced' => 'bounced_at', 'complained' => 'complained_at', 'unsubscribed' => 'unsubscribed_at'];

    public function __construct(private SendGridEvents $sendgrid) {}

    public static function headers(int $deliveryId): array
    {
        return ['X-SMTPAPI' => json_encode(['unique_args' => ['out_delivery' => (string) $deliveryId], 'category' => ['socialeaz-outreach']])];
    }

    public function normalize(mixed $event): ?array
    {
        if (! is_array($event) || ! isset($event['out_delivery']) || isset($event['eng_delivery'])) {
            return null;
        }
        $normalized = $this->sendgrid->normalize(['eng_delivery' => $event['out_delivery']] + $event);

        return $normalized ? ['delivery_id' => $normalized['delivery_id']] + $normalized : null;
    }

    /** @return string recorded | duplicate | ignored */
    public function record(array $event): string
    {
        $delivery = OutreachDelivery::find($event['delivery_id']);
        if (! $delivery || mb_strtolower(trim($delivery->email)) !== $event['email']) {
            return 'ignored';
        }
        $at = Carbon::createFromTimestamp($event['occurred_at'])->setTimezone(config('app.timezone'));
        $inserted = DB::table('outreach_events')->insertOrIgnore([[
            'outreach_delivery_id' => $delivery->id, 'outreach_campaign_id' => $delivery->outreach_campaign_id,
            'provider' => $event['provider'], 'provider_event_id' => $event['provider_event_id'], 'type' => $event['type'],
            'email' => $event['email'], 'url' => $event['url'], 'reason' => $event['reason'], 'machine' => $event['machine'],
            'occurred_at' => $at, 'created_at' => now(),
        ]]);
        if (! $inserted) {
            return 'duplicate';
        }
        $column = self::FIRST[$event['type']] ?? null;
        if ($column && ! ($event['type'] === 'opened' && $event['machine'])) {
            OutreachDelivery::whereKey($delivery->id)->whereNull($column)->update([$column => $at]);
        }
        $this->consequences($delivery, $event);

        return 'recorded';
    }

    /** The recipient used the email's own unsubscribe link (works with any mail provider). */
    public function unsubscribe(OutreachDelivery $delivery, string $source): void
    {
        $this->record([
            'provider' => 'app', 'provider_event_id' => 'unsubscribe:'.$delivery->id, 'delivery_id' => $delivery->id, 'type' => 'unsubscribed',
            'email' => mb_strtolower(trim($delivery->email)), 'url' => null, 'reason' => $source, 'machine' => false, 'occurred_at' => time(),
        ]);
        // Also when the event was already recorded (a second click): the suppression must hold.
        OutreachSuppression::add($delivery->email, 'unsubscribed', $source, $delivery->outreach_campaign_id);
    }

    private function consequences(OutreachDelivery $delivery, array $event): void
    {
        $reason = mb_strtolower((string) $event['reason']);
        $hardBounce = $event['type'] === 'bounced' || ($event['type'] === 'dropped' && str_contains($reason, 'bounced address'));
        $complaint = $event['type'] === 'complained' || ($event['type'] === 'dropped' && str_contains($reason, 'spam reporting address'));
        $contact = fn () => ExternalContact::where('email', $delivery->email);

        if ($hardBounce) {
            EmailSuppression::add($delivery->email, 'bounce', $event['provider']);
            OutreachSuppression::add($delivery->email, 'bounce', $event['provider'], $delivery->outreach_campaign_id);
            $contact()->update(['status' => 'bounced', 'updated_at' => now()]);
        } elseif ($complaint) {
            OutreachSuppression::add($delivery->email, 'complaint', $event['provider'], $delivery->outreach_campaign_id);
            $contact()->update(['status' => 'complained', 'updated_at' => now()]);
        } elseif ($event['type'] === 'unsubscribed') {
            OutreachSuppression::add($delivery->email, 'unsubscribed', $event['provider'], $delivery->outreach_campaign_id);
            $contact()->where('status', 'active')->update(['status' => 'unsubscribed', 'unsubscribed_at' => now(), 'updated_at' => now()]);
        }
    }
}
