<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCampaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * When a campaign runs. Schedules are data, never one class per campaign:
 *
 *   weekly    {type: weekly, days: [0..6] (0 = Sunday), time: "09:00"}
 *   monthly   {type: monthly, day: "first" | "last" | 1..31, time}   (31 in a 30-day month = its last day)
 *   once      {type: once, at: "2026-12-20 10:00"}
 *   interval  {type: interval, every: N, unit: days | weeks, time}    (counted from the start date)
 *
 * Occurrences are wall-clock times in the campaign's timezone. With "recipient local time"
 * the run starts when the first timezone on Earth (UTC+14) reaches that time and each person
 * is sent at that time in their own timezone.
 */
class ScheduleCalculator
{
    public const TYPES = ['weekly', 'monthly', 'once', 'interval'];

    private const EARLIEST = '+14:00';

    private const LATEST = '-12:00';

    /** Validate and normalise schedule input. */
    public function normalize(array $input): array
    {
        $data = Validator::make($input, [
            'type' => ['required', Rule::in(self::TYPES)],
            'days' => ['required_if:type,weekly', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:0,6'],
            'day' => ['required_if:type,monthly', 'nullable', function ($attribute, $value, $fail) {
                if (! in_array($value, ['first', 'last'], true) && ! (ctype_digit((string) $value) && (int) $value >= 1 && (int) $value <= 31)) {
                    $fail(__('engagement.validation.month_day'));
                }
            }],
            'time' => ['required_unless:type,once', 'nullable', 'date_format:H:i'],
            'at' => ['required_if:type,once', 'nullable', 'date_format:Y-m-d H:i'],
            'every' => ['required_if:type,interval', 'nullable', 'integer', 'between:1,365'],
            'unit' => ['required_if:type,interval', 'nullable', Rule::in(['days', 'weeks'])],
        ])->validate();

        return match ($data['type']) {
            'weekly' => ['type' => 'weekly', 'days' => array_values(array_unique(array_map('intval', $data['days']))), 'time' => $data['time']],
            'monthly' => ['type' => 'monthly', 'day' => in_array($data['day'], ['first', 'last'], true) ? $data['day'] : (int) $data['day'], 'time' => $data['time']],
            'once' => ['type' => 'once', 'at' => $data['at']],
            'interval' => ['type' => 'interval', 'every' => (int) $data['every'], 'unit' => $data['unit'], 'time' => $data['time']],
        };
    }

    /** The first occurrence strictly after $after (wall-clock, campaign timezone), within the start/end dates. */
    public function nextOccurrence(EngagementCampaign $campaign, \DateTimeInterface $after): ?CarbonImmutable
    {
        $tz = $campaign->timezone ?: config('engagement.defaults.timezone');
        $after = CarbonImmutable::instance($after)->setTimezone($tz);
        $start = $campaign->starts_at ? CarbonImmutable::instance($campaign->starts_at)->setTimezone($tz) : null;
        if ($start && $after->lt($start)) {
            $after = $start->subSecond();
        }
        $next = $this->after($campaign->schedule ?? [], $after, $tz, $start ?? CarbonImmutable::instance($campaign->created_at ?? now())->setTimezone($tz));
        if (! $next || ($campaign->ends_at && $next->gt(CarbonImmutable::instance($campaign->ends_at)))) {
            return null;
        }

        return $next;
    }

    /** @return CarbonImmutable[] the next $count occurrences, for the editor and the dry run */
    public function upcoming(EngagementCampaign $campaign, int $count = 5, ?\DateTimeInterface $from = null): array
    {
        $list = [];
        $cursor = $from ?? now();
        while (count($list) < $count && ($next = $this->nextOccurrence($campaign, $cursor))) {
            $list[] = $next;
            $cursor = $next;
        }

        return $list;
    }

    /** When the run for this occurrence starts (UTC). */
    public function dueAt(EngagementCampaign $campaign, CarbonImmutable $occurrence): CarbonImmutable
    {
        return $campaign->send_mode === 'recipient_local'
            ? self::db(CarbonImmutable::parse($occurrence->format('Y-m-d H:i:s'), self::EARLIEST))
            : self::db($occurrence);
    }

    /** Dates are stored and compared in the application timezone (Eloquent/the query builder don't convert). */
    public static function db(\DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(config('app.timezone'));
    }

    /** The occurrence a stored next_run_at stands for (inverse of dueAt). */
    public function occurrenceFor(EngagementCampaign $campaign, \DateTimeInterface $dueAt): CarbonImmutable
    {
        $tz = $campaign->timezone ?: config('engagement.defaults.timezone');
        $due = CarbonImmutable::instance($dueAt);

        return $campaign->send_mode === 'recipient_local'
            ? CarbonImmutable::parse($due->setTimezone(self::EARLIEST)->format('Y-m-d H:i:s'), $tz)
            : $due->setTimezone($tz);
    }

    /** The last moment anyone may still be sent this occurrence (catch-up window included). */
    public function lastSendAt(EngagementCampaign $campaign, CarbonImmutable $occurrence): CarbonImmutable
    {
        $base = $campaign->send_mode === 'recipient_local'
            ? CarbonImmutable::parse($occurrence->format('Y-m-d H:i:s'), self::LATEST)
            : $occurrence;

        return self::db($base)->addHours(max(0, (int) $campaign->catch_up_hours));
    }

    /** The moment one person should get this occurrence. */
    public function sendTimeFor(EngagementCampaign $campaign, CarbonImmutable $occurrence, ?string $recipientTimezone): CarbonImmutable
    {
        if ($campaign->send_mode !== 'recipient_local') {
            return self::db($occurrence);
        }
        $tz = $recipientTimezone && in_array($recipientTimezone, timezone_identifiers_list(), true) ? $recipientTimezone : $occurrence->timezoneName;

        return self::db(CarbonImmutable::parse($occurrence->format('Y-m-d H:i:s'), $tz));
    }

    /** Deterministic: the same period always gives the same key (the unique index does the rest). */
    public function runKey(EngagementCampaign $campaign, CarbonImmutable $occurrence): string
    {
        $schedule = $campaign->schedule ?? [];
        $period = match ($schedule['type'] ?? null) {
            'weekly' => count($schedule['days'] ?? []) > 1 ? $occurrence->format('o-\WW-N') : $occurrence->format('o-\WW'),
            'monthly' => $occurrence->format('Y-m'),
            'once' => 'once',
            default => $occurrence->format('Y-m-d'),
        };

        return 'campaign:'.$campaign->id.'|'.$period;
    }

    public function describe(array $schedule, string $locale): string
    {
        $days = trans('engagement.days', [], $locale);

        return match ($schedule['type'] ?? null) {
            'weekly' => match (true) {
                count(array_unique(array_map('intval', $schedule['days'] ?? []))) === 7 => trans('engagement.schedule.daily_at', ['time' => $schedule['time'] ?? ''], $locale),
                ($w = array_map('intval', $schedule['days'] ?? [])) && ! array_diff($w, [0, 1, 2, 3, 4]) && count(array_unique($w)) === 5 => trans('engagement.schedule.weekdays_at', ['days' => implode(', ', array_map(fn ($d) => $days[$d] ?? $d, [0, 1, 2, 3, 4])), 'time' => $schedule['time'] ?? ''], $locale),
                default => trans('engagement.schedule.weekly_on', ['days' => implode(', ', array_map(fn ($d) => $days[$d] ?? $d, $schedule['days'] ?? [])), 'time' => $schedule['time'] ?? ''], $locale),
            },
            'monthly' => trans('engagement.schedule.monthly_on', ['day' => match ($schedule['day'] ?? null) {
                'first' => trans('engagement.schedule.first_day', [], $locale), 'last' => trans('engagement.schedule.last_day', [], $locale),
                default => trans('engagement.schedule.day_n', ['n' => $schedule['day'] ?? ''], $locale),
            }, 'time' => $schedule['time'] ?? ''], $locale),
            'once' => trans('engagement.schedule.once_at', ['at' => $schedule['at'] ?? ''], $locale),
            'interval' => trans('engagement.schedule.every', ['n' => $schedule['every'] ?? 1, 'unit' => trans('engagement.schedule.units.'.($schedule['unit'] ?? 'days'), [], $locale), 'time' => $schedule['time'] ?? ''], $locale),
            default => '—',
        };
    }

    private function after(array $schedule, CarbonImmutable $after, string $tz, CarbonImmutable $anchor): ?CarbonImmutable
    {
        $at = fn (CarbonImmutable $day, ?string $time) => $day->setTimeFromTimeString(($time ?: '09:00').':00');

        switch ($schedule['type'] ?? null) {
            case 'weekly':
                $days = array_map('intval', $schedule['days'] ?? []);
                for ($i = 0; $i <= 7; $i++) {
                    $candidate = $at($after->startOfDay()->addDays($i), $schedule['time'] ?? null);
                    if (in_array($candidate->dayOfWeek, $days, true) && $candidate->gt($after)) {
                        return $candidate;
                    }
                }

                return null;
            case 'monthly':
                for ($i = 0; $i <= 12; $i++) {
                    $month = $after->startOfMonth()->addMonthsNoOverflow($i);
                    $day = match ($schedule['day'] ?? 'first') {
                        'first' => 1, 'last' => $month->daysInMonth, default => min((int) $schedule['day'], $month->daysInMonth),
                    };
                    $candidate = $at($month->setDay($day), $schedule['time'] ?? null);
                    if ($candidate->gt($after)) {
                        return $candidate;
                    }
                }

                return null;
            case 'once':
                $candidate = CarbonImmutable::createFromFormat('Y-m-d H:i', (string) ($schedule['at'] ?? ''), $tz);

                return $candidate && $candidate->gt($after) ? $candidate->second(0) : null;
            case 'interval':
                $stepDays = max(1, (int) ($schedule['every'] ?? 1)) * (($schedule['unit'] ?? 'days') === 'weeks' ? 7 : 1);
                $first = $at($anchor->startOfDay(), $schedule['time'] ?? null);
                if ($first->gt($after)) {
                    return $first;
                }
                $steps = intdiv((int) $first->diffInDays($after, true), $stepDays);
                for ($k = max(0, $steps - 1); $k <= $steps + 2; $k++) {
                    $candidate = $first->addDays($k * $stepDays);
                    if ($candidate->gt($after)) {
                        return $candidate;
                    }
                }

                return null;
        }

        return null;
    }
}
