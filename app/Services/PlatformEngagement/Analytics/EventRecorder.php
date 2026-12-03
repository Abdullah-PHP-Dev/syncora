<?php

namespace App\Services\PlatformEngagement\Analytics;

use App\Models\Notifications\EmailSuppression;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\User;
use App\Services\PlatformEngagement\PreferenceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stores delivery events and applies what they mean:
 *  - first occurrence sets the delivery's delivered/opened/clicked/bounced/complained/unsubscribed time;
 *  - automated opens (privacy prefetch) are stored but never count as an open;
 *  - hard bounce → the address is suppressed for all platform email (it doesn't exist);
 *  - complaint → unsubscribed from every engagement category (account and security emails still work);
 *  - provider unsubscribe → unsubscribed from the campaign's category.
 * An event is stored once (provider + event id); an event whose delivery or address doesn't
 * match is ignored.
 */
class EventRecorder
{
    private const FIRST = ['delivered' => 'delivered_at', 'opened' => 'opened_at', 'clicked' => 'clicked_at', 'bounced' => 'bounced_at', 'complained' => 'complained_at', 'unsubscribed' => 'unsubscribed_at'];

    public function __construct(private PreferenceService $preferences) {}

    /** @return string recorded | duplicate | ignored */
    public function record(array $event): string
    {
        $delivery = EngagementDelivery::with('execution.campaign.category')->find($event['delivery_id']);
        if (! $delivery || mb_strtolower(trim($delivery->email)) !== $event['email']) {
            return 'ignored';
        }
        $at = Carbon::createFromTimestamp($event['occurred_at'])->setTimezone(config('app.timezone'));

        $inserted = DB::table('engagement_events')->insertOrIgnore([[
            'engagement_delivery_id' => $delivery->id, 'engagement_campaign_id' => $delivery->engagement_campaign_id,
            'provider' => $event['provider'], 'provider_event_id' => $event['provider_event_id'], 'type' => $event['type'],
            'email' => $event['email'], 'url' => $event['url'], 'reason' => $event['reason'], 'machine' => $event['machine'],
            'occurred_at' => $at, 'created_at' => now(),
        ]]);
        if (! $inserted) {
            return 'duplicate';
        }

        $column = self::FIRST[$event['type']] ?? null;
        if ($column && ! ($event['type'] === 'opened' && $event['machine'])) {
            EngagementDelivery::whereKey($delivery->id)->whereNull($column)->update([$column => $at]);
        }
        $this->consequences($delivery, $event);

        return 'recorded';
    }

    /** The recipient used the email's own unsubscribe link (works with any mail provider). */
    public function appUnsubscribe(EngagementDelivery $delivery): void
    {
        $this->record([
            'provider' => 'app', 'provider_event_id' => 'unsubscribe:'.$delivery->id, 'delivery_id' => $delivery->id, 'type' => 'unsubscribed',
            'email' => mb_strtolower(trim($delivery->email)), 'url' => null, 'reason' => null, 'machine' => false, 'occurred_at' => time(),
        ]);
    }

    private function consequences(EngagementDelivery $delivery, array $event): void
    {
        $person = $delivery->user_id ? User::find($delivery->user_id) : null;
        $hardBounce = $event['type'] === 'bounced' || ($event['type'] === 'dropped' && str_contains(mb_strtolower((string) $event['reason']), 'bounced address'));
        $complaint = $event['type'] === 'complained' || ($event['type'] === 'dropped' && str_contains(mb_strtolower((string) $event['reason']), 'spam reporting address'));

        if ($hardBounce) {
            EmailSuppression::add($delivery->email, 'bounce', $event['provider']);
            Log::info('Engagement: address suppressed after a hard bounce.', ['delivery' => $delivery->id]);
        }
        if ($complaint && $person) {
            foreach (EngagementCategory::all() as $category) {
                $this->preferences->set($person, $category, false, 'complaint');
            }
            Log::info('Engagement: unsubscribed from all engagement categories after a complaint.', ['delivery' => $delivery->id]);
        }
        $category = $delivery->execution?->campaign?->category;
        if ($event['type'] === 'unsubscribed' && $event['provider'] !== 'app' && $person && $category) {
            $this->preferences->set($person, $category, false, 'provider_unsubscribe');
        }
    }
}
