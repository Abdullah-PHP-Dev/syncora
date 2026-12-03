<?php

namespace App\Services\PlatformEngagement\Reports;

use App\Models\PlatformEngagement\EngagementCampaign;
use Carbon\CarbonImmutable;

/**
 * The period a report covers, in the campaign's timezone: the 7 days before the run, the
 * previous calendar month, or the 30 days before the run. "auto" follows the schedule
 * (monthly → previous month, weekly → previous 7 days, otherwise 30 days).
 */
final class ReportPeriod
{
    public const TYPES = ['auto', 'previous_7_days', 'previous_month', 'previous_30_days'];

    private function __construct(public readonly string $type, public readonly CarbonImmutable $from, public readonly CarbonImmutable $to, public readonly CarbonImmutable $occurrence) {}

    public static function for(EngagementCampaign $campaign, CarbonImmutable $occurrence): self
    {
        $occurrence = $occurrence->setTimezone($campaign->timezone ?: config('engagement.defaults.timezone'));
        $type = self::resolveType($campaign);

        return match ($type) {
            'previous_month' => new self($type, $occurrence->subMonthNoOverflow()->startOfMonth(), $occurrence->subMonthNoOverflow()->endOfMonth(), $occurrence),
            'previous_7_days' => new self($type, $occurrence->subDays(7), $occurrence->subSecond(), $occurrence),
            default => new self('previous_30_days', $occurrence->subDays(30), $occurrence->subSecond(), $occurrence),
        };
    }

    public static function resolveType(EngagementCampaign $campaign): string
    {
        $type = $campaign->report_period ?: 'auto';
        if ($type !== 'auto') {
            return in_array($type, self::TYPES, true) ? $type : 'previous_30_days';
        }

        return match ($campaign->schedule['type'] ?? null) {
            'monthly' => 'previous_month',
            'weekly' => 'previous_7_days',
            default => 'previous_30_days',
        };
    }

    public function key(): string
    {
        return $this->type.':'.$this->from->format('YmdHi').'-'.$this->to->format('YmdHi');
    }

    /** "November 2026" for a month, otherwise "26 Nov – 2 Dec 2026". */
    public function label(string $locale): string
    {
        if ($this->type === 'previous_month') {
            return $this->from->locale($locale)->translatedFormat('F Y');
        }
        $from = $this->from->locale($locale);
        $to = $this->to->locale($locale);

        return $from->translatedFormat($from->year === $to->year ? 'j M' : 'j M Y').' – '.$to->translatedFormat('j M Y');
    }
}
