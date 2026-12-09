<?php

namespace App\Services\Outreach;

use App\Models\Outreach\OutreachDelivery;
use Illuminate\Support\Facades\DB;

/**
 * Campaign analytics - counted, never estimated:
 *  - queued / sent / failed / skipped: the app's own records ("sent" = accepted by the mail server);
 *  - delivered / bounced / complained / opened / clicked: ONLY from verified provider events; null
 *    ("not reported") while no provider event exists for the scope, never 0;
 *  - opened excludes automated opens and is still approximate (image blocking, privacy proxies);
 *  - unsubscribed: the email's own link plus provider unsubscribes.
 */
class OutreachStats
{
    public function for(?int $campaignId = null): array
    {
        $deliveries = fn () => OutreachDelivery::query()->when($campaignId, fn ($q, $id) => $q->where('outreach_campaign_id', $id));
        $row = $deliveries()->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN status IN ('queued', 'sending') THEN 1 ELSE 0 END) as queued,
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

        $tracked = DB::table('outreach_events')->where('provider', '!=', 'app')
            ->when($campaignId, fn ($q, $id) => $q->where('outreach_campaign_id', $id))->exists();
        $provider = fn (string $k) => $tracked ? $n($k) : null;
        $rate = fn (?int $part, int $whole) => $part === null || $whole === 0 ? null : round($part * 100 / $whole, 1);
        $sent = $n('sent');
        $delivered = $provider('delivered');

        return [
            'tracked' => $tracked, 'total' => $n('total'),
            'queued' => $n('queued'), 'sent' => $sent, 'failed' => $n('failed'), 'skipped' => $n('skipped'),
            'delivered' => $delivered, 'bounced' => $provider('bounced'), 'complained' => $provider('complained'),
            'opened' => $provider('opened'), 'clicked' => $provider('clicked'), 'unsubscribed' => $n('unsubscribed'),
            'rates' => [
                'delivered' => $rate($delivered, $sent), 'bounce' => $rate($provider('bounced'), $sent),
                'open' => $rate($provider('opened'), (int) $delivered), 'click' => $rate($provider('clicked'), (int) $delivered),
                'unsubscribe' => $rate($n('unsubscribed'), $sent),
            ],
        ];
    }

    /** Sends and provider events per day (for the campaign chart). @return array<string, array<string, int>> */
    public function daily(int $campaignId, int $days = 14): array
    {
        $since = now()->subDays($days - 1)->startOfDay();
        $series = [];
        for ($d = $since->copy(); $d->lte(now()); $d->addDay()) {
            $series[$d->toDateString()] = ['sent' => 0, 'opened' => 0, 'clicked' => 0];
        }
        $sent = DB::table('outreach_deliveries')->where('outreach_campaign_id', $campaignId)->where('sent_at', '>=', $since)
            ->selectRaw('DATE(sent_at) as d, COUNT(*) as n')->groupByRaw('DATE(sent_at)')->pluck('n', 'd');
        foreach ($sent as $day => $count) {
            isset($series[$day]) && $series[$day]['sent'] = (int) $count;
        }
        DB::table('outreach_events')->where('outreach_campaign_id', $campaignId)->whereIn('type', ['opened', 'clicked'])->where('machine', false)
            ->where('occurred_at', '>=', $since)->selectRaw('DATE(occurred_at) as d, type, COUNT(DISTINCT outreach_delivery_id) as n')
            ->groupByRaw('DATE(occurred_at), type')->get()->each(function ($row) use (&$series) {
                isset($series[$row->d]) && $series[$row->d][$row->type] = (int) $row->n;
            });

        return $series;
    }
}
