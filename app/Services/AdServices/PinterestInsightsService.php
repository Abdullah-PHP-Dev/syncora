<?php

namespace App\Services\AdServices;

use App\Models\Admin\AdCampaign;
use App\Services\AdServices\Concerns\BuildsCampaignInsights;
use App\Support\Ads\PinterestApi;
use App\Support\Ads\PinterestApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reporting and campaign import for the Pinterest campaigns page, from
 * Pinterest API v5 analytics (GET ad_accounts/{id}/campaigns/analytics and
 * GET ad_accounts/{id}/analytics) and GET ad_accounts/{id}/campaigns. The
 * result has the same shape as FacebookAdService::insights(), so
 * MetaCampaigns.vue renders it.
 *
 * Pinterest rules followed here: analytics reach at most 90 days back and
 * 250 campaigns per request; money columns are micro units of the ad
 * account's currency; dates are read in the ad account's time zone.
 * A previous period that would start more than 90 days back is left out
 * (null), never estimated. Placements, regions and ages need asynchronous
 * targeting reports, so they are null too.
 */
class PinterestInsightsService
{
    use BuildsCampaignInsights;

    private const MAX_DAYS_BACK = 90;

    private const BATCH = 250;

    private const COLUMNS = [
        'SPEND_IN_MICRO_DOLLAR', 'TOTAL_IMPRESSION', 'TOTAL_CLICKTHROUGH', 'OUTBOUND_CLICK_1', 'TOTAL_IMPRESSION_USER',
        'TOTAL_ENGAGEMENT', 'TOTAL_VIDEO_MRC_VIEWS', 'TOTAL_CONVERSIONS', 'TOTAL_LEAD', 'TOTAL_CHECKOUT',
        'TOTAL_CHECKOUT_VALUE_IN_MICRO_DOLLAR',
    ];

    /** Result per campaign objective: [result_type, metric]. */
    public const RESULTS = [
        'AWARENESS' => ['impression', 'impressions'],
        'CONSIDERATION' => ['link_click', 'clicks'],
        'VIDEO_COMPLETION' => ['video_view', 'video_views'],
        'VIDEO_VIEW' => ['video_view', 'video_views'],
        'WEB_CONVERSION' => ['conversion', 'all_conversions'],
        'SALES' => ['conversion', 'all_conversions'],
        'CATALOG_SALES' => ['conversion', 'all_conversions'],
        'LEADS' => ['lead', 'leads'],
    ];

    public function __construct(private PinterestApi $api)
    {
    }

    public static function forUser(int $userId): ?self
    {
        $api = PinterestApi::forUser($userId);

        return $api ? new self($api) : null;
    }

    public function insights(int $days = 30, bool $fresh = false): array
    {
        $account = $this->api->account;
        $key = 'pinterest_insights:v1:' . $account->id . ':' . $days . ':' . now()->toDateString();
        if ($fresh) {
            Cache::forget($key);
        }

        try {
            return Cache::remember($key, now()->addMinutes(15), function () use ($days, $account) {
                $until = now($this->timezone())->subDay()->startOfDay();
                $since = $until->copy()->subDays($days - 1);
                $local = AdCampaign::where('user_id', $account->user_id)->where('platform', 'pinterest')->whereNotNull('ad_campaign_id')
                    ->where(fn ($q) => $q->where('social_account_id', $account->id)->orWhereNull('social_account_id'))
                    ->get(['id', 'ad_campaign_id', 'objective'])->keyBy('ad_campaign_id');
                $ids = $local->keys()->map(fn ($id) => (string) $id)->all();

                $current = $this->campaignRows($this->campaignTotals($ids, $since, $until), $local);
                $prevSince = $since->copy()->subDays($days);
                $previous = $prevSince->gte(now($this->timezone())->startOfDay()->subDays(self::MAX_DAYS_BACK))
                    ? $this->insightTotals($this->campaignRows($this->campaignTotals($ids, $prevSince, $since->copy()->subDay()), $local))
                    : null;
                $totals = $this->insightTotals($current);

                $account->forceFill(['metadata' => array_merge($account->metadata ?? [], ['insights_synced_at' => now()->toIso8601String()])])->save();

                return [
                    'success' => true,
                    'days' => $days,
                    'since' => $since->toDateString(),
                    'until' => $until->toDateString(),
                    'currency' => $account->adDetails->currency ?? ($account->metadata['currency'] ?? null),
                    'platform' => 'pinterest',
                    'all_placements_spend' => $totals['spend'],
                    'totals' => ['current' => $totals, 'previous' => $previous],
                    'campaigns' => $current,
                    'details' => $this->details($since, $until, $totals['result_type']),
                    'synced_at' => now()->toIso8601String(),
                ];
            });
        } catch (PinterestApiException $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'reconnect' => $e->isAuthError()];
        }
    }

    /** Imports the ad account's campaigns, for this seller and this ad account only. Archived ones are left out. */
    public function syncCampaigns(): array
    {
        $account = $this->api->account;

        try {
            $campaigns = $this->api->all('ad_accounts/' . $this->api->adAccountId() . '/campaigns', ['entity_statuses' => ['ACTIVE', 'PAUSED']]);
        } catch (PinterestApiException $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'reconnect' => $e->isAuthError()];
        }

        $synced = 0;
        foreach ($campaigns as $c) {
            if (empty($c['id'])) {
                continue;
            }
            $daily = isset($c['daily_spend_cap']) && $c['daily_spend_cap'] ? $c['daily_spend_cap'] / 1e6 : null;
            $total = isset($c['lifetime_spend_cap']) && $c['lifetime_spend_cap'] ? $c['lifetime_spend_cap'] / 1e6 : null;
            AdCampaign::updateOrCreate(
                ['user_id' => $account->user_id, 'platform' => 'pinterest', 'ad_campaign_id' => (string) $c['id']],
                [
                    'social_account_id' => $account->id,
                    'name' => $c['name'] ?? (string) $c['id'],
                    'objective' => $c['objective_type'] ?? null,
                    'daily_budget' => $daily,
                    'budget' => $total,
                    'budget_mode' => $total !== null ? 'total' : ($daily !== null ? 'daily' : null),
                    'start_time' => ! empty($c['start_time']) ? Carbon::createFromTimestamp((int) $c['start_time']) : null,
                    'end_time' => ! empty($c['end_time']) ? Carbon::createFromTimestamp((int) $c['end_time']) : null,
                    'status' => ($c['status'] ?? '') === 'ACTIVE',
                ]
            );
            $synced++;
        }

        $account->syncAdDetails(['last_synced_at' => now()]);

        return ['success' => true, 'data' => ['synced' => $synced]];
    }

    private function timezone(): string
    {
        $tz = $this->api->account->adDetails->timezone ?? null;

        return $tz && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC';
    }

    /** Rows keyed by local campaign id. */
    private function campaignRows(array $byCampaign, $local): array
    {
        $out = [];
        foreach ($byCampaign as $remote => $m) {
            $campaign = $local[$remote] ?? null;
            [$type, $metric] = self::RESULTS[strtoupper((string) $campaign?->objective)] ?? [null, null];

            $out[$campaign?->id ?? $remote] = $this->insightRow($m, $type, $metric ? (float) $m[$metric] : null);
        }

        return $out;
    }

    /** TOTAL analytics per campaign over [since, until], in requests of up to 250 campaigns. */
    private function campaignTotals(array $ids, Carbon $since, Carbon $until): array
    {
        $out = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $rows = $this->api->get('ad_accounts/' . $this->api->adAccountId() . '/campaigns/analytics', $this->range($since, $until) + [
                'campaign_ids' => $batch,
                'columns' => array_merge(['CAMPAIGN_ID'], self::COLUMNS),
                'granularity' => 'TOTAL',
            ]);
            foreach ((array) $rows as $row) {
                if (is_array($row) && ! empty($row['CAMPAIGN_ID'])) {
                    $out[(string) $row['CAMPAIGN_ID']] = $this->metrics($row);
                }
            }
        }

        return $out;
    }

    /** Daily account series, account totals (with unique reach) and today's spend. */
    private function details(Carbon $since, Carbon $until, ?string $resultType): array
    {
        $part = function (callable $build) {
            try {
                return $build();
            } catch (PinterestApiException $e) {
                if ($e->isAuthError()) {
                    throw $e;
                }
                Log::info('Pinterest insight part unavailable', ['account' => $this->api->account->id, 'error' => $e->getMessage()]);

                return null;
            }
        };

        $daily = $part(function () use ($since, $until, $resultType) {
            $rows = collect((array) $this->accountAnalytics($since, $until, 'DAY'))->filter(fn ($r) => is_array($r) && ! empty($r['DATE']))->keyBy('DATE');
            $out = [];
            for ($d = $since->copy(); $d->lte($until); $d->addDay()) {
                $m = $this->metrics($rows[$d->toDateString()] ?? []);
                $out[] = [
                    'date' => $d->toDateString(),
                    'spend' => $m['spend'],
                    'results' => match ($resultType) {
                        'impression' => (float) $m['impressions'],
                        'link_click' => (float) $m['clicks'],
                        'video_view' => (float) $m['video_views'],
                        'conversion' => (float) $m['all_conversions'],
                        'lead' => (float) $m['leads'],
                        default => null,
                    },
                    'impressions' => $m['impressions'],
                    'link_clicks' => $m['clicks'],
                    'purchase_value' => $m['purchase_value'],
                    'conversions' => $m['conversions'],
                ];
            }

            return $out;
        });

        $account = $part(function () use ($since, $until) {
            $m = $this->metrics(((array) $this->accountAnalytics($since, $until, 'TOTAL'))[0] ?? []);

            return ['spend' => $m['spend'], 'impressions' => $m['impressions'], 'reach' => $m['reach'], 'link_clicks' => $m['clicks'],
                'purchase_value' => $m['purchase_value'], 'conversions' => $m['conversions']];
        });

        $today = $part(function () {
            $day = now($this->timezone())->startOfDay();

            return $this->metrics(((array) $this->accountAnalytics($day, $day, 'TOTAL'))[0] ?? [])['spend'];
        });

        return [
            'result_type' => $resultType,
            'daily' => $daily,
            'funnel' => null,
            'placements' => null,
            'regions' => null,
            'ages' => null,
            'account' => $account,
            'today_spend' => $today,
        ];
    }

    private function accountAnalytics(Carbon $since, Carbon $until, string $granularity): array
    {
        return $this->api->get('ad_accounts/' . $this->api->adAccountId() . '/analytics', $this->range($since, $until) + [
            'columns' => self::COLUMNS,
            'granularity' => $granularity,
        ]);
    }

    private function range(Carbon $since, Carbon $until): array
    {
        $params = ['start_date' => $since->toDateString(), 'end_date' => $until->toDateString()];
        if ($this->timezone() !== 'UTC') {
            $params['reporting_timezone'] = 'AD_ACCOUNT_TIME_ZONE';
        }

        return $params;
    }

    /** One analytics row as numbers (money in account currency units). */
    private function metrics(array $r): array
    {
        $n = fn (string $k) => is_numeric($r[$k] ?? null) ? (float) $r[$k] : 0.0;

        return [
            'spend' => round($n('SPEND_IN_MICRO_DOLLAR') / 1e6, 2),
            'impressions' => (int) $n('TOTAL_IMPRESSION'),
            'clicks' => (int) $n('TOTAL_CLICKTHROUGH'),
            'outbound_clicks' => (int) $n('OUTBOUND_CLICK_1'),
            'reach' => (int) $n('TOTAL_IMPRESSION_USER'),
            'engagements' => (int) $n('TOTAL_ENGAGEMENT'),
            'video_views' => (int) $n('TOTAL_VIDEO_MRC_VIEWS'),
            'all_conversions' => (int) $n('TOTAL_CONVERSIONS'),
            'leads' => (int) $n('TOTAL_LEAD'),
            // Purchases (checkouts) and their value, as the Pinterest tag reported them.
            'conversions' => (int) $n('TOTAL_CHECKOUT'),
            'purchase_value' => round($n('TOTAL_CHECKOUT_VALUE_IN_MICRO_DOLLAR') / 1e6, 2),
        ];
    }
}
