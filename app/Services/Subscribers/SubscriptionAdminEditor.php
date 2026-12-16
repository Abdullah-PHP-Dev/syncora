<?php

namespace App\Services\Subscribers;

use App\Models\Bundle;
use App\Models\Subscription;
use App\Models\SubscriptionCycle;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * An administrator changing a subscriber's plan or expiry date by hand, after confirming
 * with a one-time code. Every change is written to the activity log (who, what, from, to, why).
 */
class SubscriptionAdminEditor
{
    public const LOG = 'subscriptions';
    public const EVENT = 'admin_change';

    /** Identifies one exact change, so a code sent for it cannot confirm a different one. */
    public static function fingerprint(User $subscriber, Bundle $bundle, string $endDate): string
    {
        return hash('sha256', implode('|', [$subscriber->id, $bundle->id, $endDate]));
    }

    /** The current values, as the form and the log show them. */
    public function current(User $subscriber): array
    {
        $subscription = $subscriber->subscription()->with('bundle')->latest('id')->first();

        return [
            'bundle_id' => $subscription?->bundle_id,
            'plan' => $subscription ? ($subscription->bundle?->name_en ?? $subscription->bundle_name) : null,
            'end_date' => $subscription?->end_date?->toDateString(),
            'status' => $subscription?->status,
        ];
    }

    public function apply(User $subscriber, Bundle $bundle, Carbon $endDate, string $reason, User $admin, ?string $ip = null): Activity
    {
        return DB::transaction(function () use ($subscriber, $bundle, $endDate, $reason, $admin, $ip) {
            $before = $this->current($subscriber);
            $subscription = $subscriber->subscription()->latest('id')->lockForUpdate()->first();
            $live = $endDate->copy()->endOfDay()->isFuture();
            $values = [
                'bundle_id' => $bundle->id, 'bundle_name' => $bundle->name_en, 'end_date' => $endDate->toDateString(),
                'status' => $live ? ($bundle->is_free ? 'trial' : 'active') : 'expired', 'is_active' => $live,
            ];

            if ($subscription) {
                $subscription->update($values);
            } else {
                $subscription = Subscription::create($values + ['user_id' => $subscriber->id, 'start_date' => today()]);
            }

            if ($before['bundle_id'] !== $bundle->id || $before['end_date'] !== $endDate->toDateString()) {
                SubscriptionCycle::create([
                    'subscription_id' => $subscription->id, 'user_id' => $subscriber->id, 'bundle_id' => $bundle->id,
                    'start_date' => min(today(), $endDate->copy()->startOfDay()), 'end_date' => $endDate->toDateString(),
                    'type' => self::EVENT, 'status' => $live ? 'active' : 'expired',
                ]);
            }

            return activity(self::LOG)
                ->performedOn($subscription)
                ->causedBy($admin)
                ->event(self::EVENT)
                ->withProperties([
                    'subscriber_id' => $subscriber->id,
                    'old' => $before,
                    'new' => ['bundle_id' => $bundle->id, 'plan' => $bundle->name_en, 'end_date' => $endDate->toDateString(), 'status' => $values['status']],
                    'reason' => $reason,
                    'verified_by' => 'email_otp',
                    'ip' => $ip,
                ])
                ->log('Subscription changed by an administrator');
        });
    }

    public function count(User $subscriber): int
    {
        return $this->logQuery($subscriber)->count();
    }

    private function logQuery(User $subscriber)
    {
        $ids = Subscription::query()->where('user_id', $subscriber->id)->pluck('id');

        return Activity::query()->where('log_name', self::LOG)->where('event', self::EVENT)
            ->where('subject_type', (new Subscription)->getMorphClass())->whereIn('subject_id', $ids);
    }

    /** One page of administrator changes to this subscriber's subscription, newest first. */
    public function log(User $subscriber, int $page, int $perPage = 10): array
    {
        $query = $this->logQuery($subscriber)->with('causer')->latest('id');
        $result = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => collect($result->items())->map(fn (Activity $a) => [
                'id' => $a->id,
                'at' => $a->created_at?->toIso8601String(),
                'by' => $a->causer ? ['name' => $a->causer->name, 'email' => $a->causer->email] : null,
                'old' => $a->properties['old'] ?? [],
                'new' => $a->properties['new'] ?? [],
                'reason' => $a->properties['reason'] ?? null,
                'verified' => ($a->properties['verified_by'] ?? null) === 'email_otp',
            ])->values(),
            'pagination' => ['page' => $result->currentPage(), 'pages' => max(1, $result->lastPage()), 'total' => $result->total(),
                'from' => (int) $result->firstItem(), 'to' => (int) $result->lastItem()],
        ];
    }
}
