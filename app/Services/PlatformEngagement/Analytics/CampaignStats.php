<?php

namespace App\Services\PlatformEngagement\Analytics;

use App\Models\PlatformEngagement\EngagementDelivery;
use Illuminate\Support\Facades\DB;

/**
 * Delivery analytics for all campaigns, one campaign or one run - counted, never estimated.
 *
 *  - waiting / sent / failed / skipped: the app's own records ("sent" = accepted by the mail server);
 *  - delivered / bounced / complained / opened / clicked: ONLY from verified provider events. While
 *    no provider event exists for the scope they are null ("not reported"), never 0;
 *  - opened excludes automated opens (privacy prefetch) and is still approximate;
 *  - unsubscribed: the email's own unsubscribe link (any provider) plus provider unsubscribes.
 */
class CampaignStats
{
    /** @param array{campaign?: int, execution?: int, since?: \DateTimeInterface} $scope */
    public function for(array $scope = []): array
    {
        $deliveries = fn () => EngagementDelivery::query()
            ->when($scope['campaign'] ?? null, fn ($q, $id) => $q->where('engagement_campaign_id', $id))
            ->when($scope['execution'] ?? null, fn ($q, $id) => $q->where('engagement_execution_id', $id))
            ->when($scope['since'] ?? null, fn ($q, $since) => $q->where('created_at', '>=', $since));

        $row = $deliveries()->selectRaw("
            SUM(CASE WHEN status IN ('queued', 'sending') THEN 1 ELSE 0 END) as waiting,
            SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
            SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped,
            SUM(CASE WHEN delivered_at IS NOT NULL THEN 1 ELSE 0 END) as delivered,
            SUM(CASE WHEN bounced_at IS NOT NULL THEN 1 ELSE 0 END) as bounced,
            SUM(CASE WHEN complained_at IS NOT NULL THEN 1 ELSE 0 END) as complained,
            SUM(CASE WHEN opened_at IS NOT NULL THEN 1 ELSE 0 END) as opened,
            SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) as clicked,
            SUM(CASE WHEN unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) as unsubscribed
        ")->first();
        $n = fn (string $k) => (int) ($row->{$k} ?? 0);

        $events = fn () => DB::table('engagement_events')->where('provider', '!=', 'app')
            ->whereIn('engagement_delivery_id', $deliveries()->select('id'));
        $tracked = $events()->exists();
        $machineOpens = $tracked ? (int) $events()->where('type', 'opened')->where('machine', true)->distinct()->count('engagement_delivery_id') : 0;

        $provider = fn (string $k) => $tracked ? $n($k) : null;
        $rate = fn (?int $part, int $whole) => $part === null || $whole === 0 ? null : round($part * 100 / $whole, 1);
        $sent = $n('sent');
        $delivered = $provider('delivered');

        return [
            'tracked' => $tracked,
            'waiting' => $n('waiting'), 'sent' => $sent, 'failed' => $n('failed'), 'skipped' => $n('skipped'),
            'delivered' => $delivered, 'bounced' => $provider('bounced'), 'complained' => $provider('complained'),
            'opened' => $provider('opened'), 'clicked' => $provider('clicked'), 'machine_opens' => $machineOpens,
            'unsubscribed' => $n('unsubscribed'),
            'rates' => [
                'delivered' => $rate($delivered, $sent),
                'bounce' => $rate($provider('bounced'), $sent),
                'open' => $rate($provider('opened'), (int) $delivered),
                'click' => $rate($provider('clicked'), (int) $delivered),
                'unsubscribe' => $rate($n('unsubscribed'), $sent),
            ],
        ];
    }
}
