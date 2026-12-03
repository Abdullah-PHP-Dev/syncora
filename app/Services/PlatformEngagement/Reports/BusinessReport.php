<?php

namespace App\Services\PlatformEngagement\Reports;

use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Personalized business figures for one recipient and one report period, from the verified
 * resolvers. A recipient with no own accounts (team member, staff) gets empty values only.
 * Cached per person + period, so retries, the dry run and test sends don't repeat the queries.
 */
class BusinessReport
{
    /** @var MetricResolver[] */
    private array $resolvers;

    public function __construct(PublishingMetrics $publishing, AccountMetrics $accounts, CrmMetrics $crm)
    {
        $this->resolvers = [$publishing, $accounts, $crm];
    }

    /** @return array<string, array{source: string, availability: string, sample: string, resolver: string, available: bool}> */
    public function definitions(): array
    {
        $out = [];
        foreach ($this->resolvers as $resolver) {
            $available = $resolver->available();
            foreach ($resolver->definitions() as $name => $definition) {
                $out[$name] = $definition + ['resolver' => class_basename($resolver), 'available' => $available];
            }
        }

        return $out;
    }

    /** Variables that are counts (usable in "skip when there's no data"). */
    public function countNames(): array
    {
        return array_keys(array_filter($this->definitions(), fn ($d, $name) => ! in_array($name, ['deals_won_value'], true), ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<string, string> */
    public function values(User $person, EngagementCampaign $campaign, CarbonImmutable $occurrence, string $locale): array
    {
        $period = ReportPeriod::for($campaign, $occurrence);
        $scope = ReportScope::for($person);
        $values = ['report_period_label' => $period->label($locale)];
        $empty = array_fill_keys(array_keys($this->definitions()), '');
        if ($scope->isEmpty()) {
            return $values + $empty;
        }
        $minutes = max(0, (int) config('engagement.report_cache_minutes', 60));
        $compute = function () use ($scope, $period, $empty) {
            $figures = $empty;
            foreach ($this->resolvers as $resolver) {
                if ($resolver->available()) {
                    $figures = array_merge($figures, array_intersect_key($resolver->resolve($scope, $period), $empty));
                }
            }

            return $figures;
        };

        return $values + ($minutes ? Cache::remember('engagement-report:'.$scope->key().':'.$period->key(), now()->addMinutes($minutes), $compute) : $compute());
    }

    /** True when every listed figure is empty or 0 (the campaign's "skip if there's no data" rule). */
    public static function lacksData(array $values, array $names): bool
    {
        if (! $names) {
            return false;
        }
        foreach ($names as $name) {
            $value = str_replace(',', '', trim((string) ($values[$name] ?? '')));
            if ($value !== '' && $value !== '0') {
                return false;
            }
        }

        return true;
    }
}
