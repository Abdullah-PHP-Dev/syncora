<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Lifecycle triggers: a recurring (daily) campaign that only reaches the people who have just
 * entered a stage, each of them once per "episode".
 *
 *  - inactive {days, window}: last activity between `days` and `days + window` days ago (unknown
 *    activity never matches). Episode = the date of that last activity, so someone who comes back
 *    and goes quiet again can get it again - but never twice for the same quiet spell.
 *  - upgrade {after_days}: account owners on an active free plan, active in the last 14 days and
 *    signed up at least `after_days` ago. Episode = the free subscription. Skipped for anyone who
 *    had a billing or usage notification in the last few days (those are transactional, see below).
 *
 * Trial ending, subscription expiring / expired and renewal reminders are NOT triggers here: the
 * transactional notifications (NotificationScanner::billing) already send them, mandatory and
 * deduplicated, and usage thresholds (UsageNotifications) already warn at 80% / 100%.
 */
class LifecycleTriggers
{
    public const TYPES = ['inactive', 'upgrade'];

    /** A skipped delivery with one of these reasons may be tried again on a later day; any other outcome closes the episode. */
    public const RETRYABLE = ['frequency_cap_day', 'frequency_cap_week', 'missed_window', 'no_longer_applies'];

    public const UPGRADE_ACTIVE_WITHIN_DAYS = 14;

    public const TRANSACTIONAL_COOLDOWN_DAYS = 3;

    public function normalize(?array $input): ?array
    {
        $type = $input['type'] ?? '';
        if ($type === '' || $type === 'none') {
            return null;
        }
        $data = Validator::make($input, [
            'type' => ['required', Rule::in(self::TYPES)],
            'days' => ['required_if:type,inactive', 'nullable', 'integer', 'between:1,365'],
            'window' => ['nullable', 'integer', 'between:1,30'],
            'after_days' => ['nullable', 'integer', 'between:0,365'],
        ])->validate();

        return $data['type'] === 'inactive'
            ? ['type' => 'inactive', 'days' => (int) $data['days'], 'window' => (int) ($data['window'] ?? 7)]
            : ['type' => 'upgrade', 'after_days' => (int) ($data['after_days'] ?? 14)];
    }

    /**
     * The person's current episode for this campaign's trigger, or null when they are not in the
     * stage now. $ownerSubscription is the account owner's latest subscription.
     */
    public function episode(EngagementCampaign $campaign, User $person, bool $isOwner, ?Subscription $ownerSubscription, ?Carbon $lastActive, bool $recentTransactional = false): ?string
    {
        $trigger = $campaign->trigger;
        if (! is_array($trigger) || empty($trigger['type'])) {
            return null;
        }

        if ($trigger['type'] === 'inactive') {
            if (! $lastActive) {
                return null;
            }
            $days = (int) $lastActive->diffInDays(now(), true);
            $from = (int) ($trigger['days'] ?? 0);

            return $days >= $from && $days < $from + max(1, (int) ($trigger['window'] ?? 7)) ? 'inactive:'.$lastActive->toDateString() : null;
        }

        if ($trigger['type'] === 'upgrade') {
            $active = $ownerSubscription && app(\App\Services\PackageAccessService::class)->active($ownerSubscription);
            $inStage = $isOwner && $active && $ownerSubscription->bundle?->is_free
                && $lastActive && $lastActive->gte(now()->subDays(self::UPGRADE_ACTIVE_WITHIN_DAYS))
                && $person->created_at && $person->created_at->lte(now()->subDays((int) ($trigger['after_days'] ?? 14)))
                && ! $recentTransactional;

            return $inStage ? 'upgrade:'.$ownerSubscription->id : null;
        }

        return null;
    }

    /** @return array<int, true> owner ids with a billing or usage notification in the cool-down window */
    public function recentTransactional(array $ownerIds): array
    {
        if (! $ownerIds || ! Schema::hasTable('notification_events')) {
            return [];
        }

        return DB::table('notification_events')->whereIn('workspace_id', $ownerIds)
            ->where(fn ($q) => $q->where('event', 'like', 'billing.%')->orWhere('event', 'like', 'usage.%'))
            ->where('occurred_at', '>=', now()->subDays(self::TRANSACTIONAL_COOLDOWN_DAYS))
            ->distinct()->pluck('workspace_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * Which of these (user id => episode) already had this campaign for that episode: sent, on its
     * way, or closed for a lasting reason (unsubscribed, suppressed…).
     *
     * @param  array<int, string>  $episodes
     * @return array<int, true>
     */
    public function handled(EngagementCampaign $campaign, array $episodes): array
    {
        if (! $episodes) {
            return [];
        }

        return EngagementDelivery::where('engagement_campaign_id', $campaign->id)->whereIn('user_id', array_keys($episodes))
            ->whereIn('episode', array_unique(array_values($episodes)))
            ->where(fn ($q) => $q->whereIn('status', [EngagementDelivery::QUEUED, EngagementDelivery::SENDING, EngagementDelivery::SENT, EngagementDelivery::FAILED])
                ->orWhere(fn ($q) => $q->where('status', EngagementDelivery::SKIPPED)->where(fn ($q) => $q->whereNull('reason')->orWhereNotIn('reason', self::RETRYABLE))))
            ->get(['user_id', 'episode'])
            ->filter(fn ($row) => ($episodes[$row->user_id] ?? null) === $row->episode)
            ->mapWithKeys(fn ($row) => [(int) $row->user_id => true])->all();
    }

    public static function isTriggered(EngagementCampaign $campaign): bool
    {
        return is_array($campaign->trigger) && in_array($campaign->trigger['type'] ?? null, self::TYPES, true);
    }
}
