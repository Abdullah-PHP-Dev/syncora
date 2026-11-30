<?php

namespace App\Services;

use App\Models\Bundle;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Notifications\Notify;
use Illuminate\Support\Facades\Log;

/**
 * Automatic renewal and "cancel at period end".
 *
 * A seller who ticked "Renew automatically" at card checkout has their saved
 * Tap card charged for the next period on the plan's last day (and once more
 * the day before, so a declined card leaves time to act). The charge goes
 * through SubscriptionCheckoutService::start like any purchase - same price,
 * VAT, policy and fulfilment - with an idempotency key per period, so a period
 * is never charged twice. Payment success/failure notifications come from
 * BillingNotifications as for every payment.
 *
 * Cancelling stops renewal; the plan keeps every module until its end date,
 * then ends like any expired plan (data kept). Resuming before then undoes it.
 */
class SubscriptionRenewalService
{
    public function __construct(private SubscriptionCheckoutService $checkout, private PackageAccessService $access) {}

    /** Renew what is due. Returns [renewed, failed, skipped]. */
    public function renewDue(): array
    {
        $counts = ['renewed' => 0, 'failed' => 0, 'skipped' => 0];
        if (! Subscription::supportsRenewal()) {
            return $counts; // migration not run yet
        }
        Subscription::query()->where('auto_renew', true)->whereNull('cancelled_at')
            ->where('status', 'active')->where('is_active', true)
            ->whereDate('end_date', '>=', now()->toDateString())->whereDate('end_date', '<=', now()->addDay()->toDateString())
            ->orderBy('id')->limit(1000)->get()
            ->each(function (Subscription $subscription) use (&$counts) {
                $counts[$this->renew($subscription)]++;
            });

        return $counts;
    }

    /** @return 'renewed'|'failed'|'skipped' */
    public function renew(Subscription $subscription): string
    {
        // One attempt per day; a renewed subscription has moved its end date past tomorrow.
        if ($subscription->renewal_attempted_at?->isToday() || ! $subscription->renewsAutomatically()) {
            return 'skipped';
        }
        $user = User::find($subscription->user_id);
        $bundle = Bundle::find($subscription->bundle_id);
        $subscription->forceFill(['renewal_attempted_at' => now()])->save();

        $problem = match (true) {
            ! $user || $user->is_active === false => 'account_inactive',
            ! $bundle || ! $bundle->is_active || $bundle->is_free => 'plan_unavailable',
            default => null,
        };
        if ($problem) {
            return $this->failed($subscription, $user, __('subscriptions.renewal.'.$problem));
        }

        $cycle = $subscription->renewal_cycle ?: ((int) $subscription->billing_period === 12 ? 'yearly' : 'monthly');
        // A stable key per subscription, period and day: retries and overlapping runs never charge twice.
        $key = \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'socialeaz-renewal:'.$subscription->id.':'.$subscription->end_date->toDateString().':'.now()->toDateString())->toString();
        try {
            $result = $this->checkout->start($user, $bundle, $cycle, 'card', 'tap', null, $key, null, true, $subscription->renewal_payment);
        } catch (\Throwable $e) {
            Log::warning('Automatic renewal failed.', ['subscription' => $subscription->id, 'error' => $e->getMessage()]);

            return $this->failed($subscription, $user, __('subscriptions.renewal.error'));
        }

        if (! empty($result['success']) && ($result['payment_type'] ?? null) === 'instant') {
            return 'renewed';
        }
        if (! empty($result['pending'])) {
            return 'skipped'; // Tap answers later (webhook); the payment flow fulfils it.
        }

        // A decline: BillingNotifications already told the owner (billing.payment_failed).
        $subscription->forceFill(['renewal_failed_at' => now()])->save();

        return 'failed';
    }

    public function cancel(User $user): Subscription
    {
        $subscription = $this->current($user);
        $subscription->forceFill(['cancelled_at' => now(), 'auto_renew' => false])->save();
        rescue(fn () => Notify::event('billing.subscription_cancelled', [
            'workspace' => $user->id, 'subject' => $subscription, 'url' => route('admin.subscription.usage'),
            'dates' => ['end' => $subscription->end_date?->copy()->endOfDay()], 'params' => ['plan' => (string) $subscription->bundle_name],
            'dedup' => 'cancelled:'.now()->timestamp,
        ]), null, false);

        return $subscription;
    }

    /** Undo a cancellation before the end date; renewal resumes with the saved card. */
    public function resume(User $user): Subscription
    {
        $subscription = $this->current($user);
        abort_unless($subscription->cancelled_at && ! empty($subscription->renewal_payment['card_id'] ?? null), 422, __('subscriptions.renewal.no_card'));
        $subscription->forceFill(['cancelled_at' => null, 'auto_renew' => true, 'renewal_failed_at' => null])->save();

        return $subscription;
    }

    /** The seller's running paid plan (never a trial, never someone else's). */
    private function current(User $user): Subscription
    {
        $subscription = Subscription::where('user_id', $user->id)->latest('id')->first();
        abort_unless($subscription && $this->access->active($subscription) && $subscription->status === 'active'
            && ! Bundle::whereKey($subscription->bundle_id)->value('is_free'), 422, __('subscriptions.renewal.not_paid'));

        return $subscription;
    }

    private function failed(Subscription $subscription, ?User $user, string $reason): string
    {
        $subscription->forceFill(['renewal_failed_at' => now()])->save();
        if ($user) {
            rescue(fn () => Notify::event('billing.renewal_failed', [
                'workspace' => $user->id, 'subject' => $subscription, 'url' => route('admin.subscription.select'),
                'dates' => ['end' => $subscription->end_date?->copy()->endOfDay()], 'params' => ['plan' => (string) $subscription->bundle_name, 'reason' => $reason],
                'dedup' => 'renewal_failed:'.$subscription->end_date?->toDateString().':'.now()->toDateString(),
            ]), null, false);
        }

        return 'failed';
    }
}
