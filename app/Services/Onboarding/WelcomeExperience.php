<?php

namespace App\Services\Onboarding;

use App\Models\User;
use App\Services\Auth\EmailVerification;
use App\Services\CouponService;
use App\Services\DashboardService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The one-time welcome modal for a newly registered seller.
 *
 * arm() is called once, after a registration succeeded. pending() gives the app layout the modal's data
 * while the welcome is waiting. seen() ends it: the browser calls it once the person had time to see the
 * modal or used it (welcome.js), so a page load that was dropped or repeated never costs the welcome, and a
 * later refresh or sign-in never repeats it. The marker is per account (not per session), so confirming the email on another device works.
 *
 * Nothing here may ever break registration or a page: failures are reported and the modal is skipped.
 */
class WelcomeExperience
{
    /** Someone who confirms their email later than this is no longer "just registered". */
    private const DAYS = 30;

    public function __construct(private CouponService $coupons) {}

    public function arm(User $user): void
    {
        rescue(fn () => Cache::put($this->key($user), (string) Str::uuid(), now()->addDays(self::DAYS)));
    }

    /** The modal's data while the welcome is waiting to be seen. $preview: always, for local design checks. */
    public function pending(?User $user, bool $preview = false): ?array
    {
        return rescue(function () use ($user, $preview) {
            if ($user && $preview) {
                return $this->props($user, 'preview');
            }
            // Still locked on the verification screen: keep the welcome for when they are in.
            if (! $user || $user->mustVerifyBeforeUse()) {
                return null;
            }
            $id = Cache::get($this->key($user));

            return $id ? $this->props($user, $id) : null;
        });
    }

    /** The modal is on the person's screen: never show it again. */
    public function seen(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function props(User $user, string $id): array
    {
        $labels = trans('welcome');
        // Gave a website or profile at registration: the welcome continues to the growth report.
        $report = rescue(fn () => app(\App\Services\Growth\GrowthAnalyzer::class)->waiting($user), null, false);
        if ($report) {
            $name = rescue(fn () => app(\App\Services\Growth\UrlInspector::class)->displayName((string) $report->url), null, false);
            // The name is set apart (U+2068/2069), so "@name" reads correctly inside Arabic text.
            $labels['start'] = $name ? __('welcome.start_report', ['name' => "\u{2068}".Str::limit($name, 24, '…')."\u{2069}"]) : $labels['start_report_unnamed'];
        }

        return [
            // Also remembered in the browser, so Back to a cached copy of the page stays quiet.
            'id' => $id,
            'name' => Str::limit(trim((string) $user->name), 60),
            // A coupon problem must only cost the coupon card, not the welcome.
            'offers' => rescue(fn () => $this->offers($user), []),
            'urls' => [
                'start' => match (true) {
                    (bool) $report => route('admin.growth.show'),
                    $user->hasEligibleConnection() => url(app(DashboardService::class)->url($user)),
                    default => app(EmailVerification::class)->destination($user),
                },
                'seen' => route('welcome.seen'),
                'plans' => route('admin.subscription.select'),
            ],
            'images' => [
                'logo' => asset('assets/images/welcome/logo.webp'),
                'gift' => asset('assets/images/welcome/gift.webp'),
            ],
            'labels' => $labels,
        ];
    }

    /** Ready-to-show offers; one card when the same coupon is best for both billing cycles. */
    private function offers(User $user): array
    {
        return collect($this->coupons->bestOffers($user))
            ->map(fn (array $offer, string $cycle) => $offer + ['cycle' => $cycle])
            ->groupBy(fn (array $offer) => $offer['coupon']->id.':'.$offer['bundles']->pluck('id')->join(','))
            ->map(function (Collection $group) {
                ['coupon' => $coupon, 'bundles' => $bundles, 'all_bundles' => $all] = $group->first();
                $money = fn ($amount) => __('welcome.gift.money', ['amount' => $this->number($amount), 'currency' => $this->currency($coupon->currency)]);
                $percentage = $coupon->type === 'percentage';

                return [
                    'code' => $coupon->code,
                    'cycle' => __('welcome.gift.'.($group->count() > 1 ? 'both' : $group->first()['cycle'])),
                    'value' => $percentage ? $this->number($coupon->value).'%' : $money($coupon->value),
                    'notes' => array_values(array_filter([
                        $percentage && $coupon->maximum_discount !== null ? __('welcome.gift.up_to', ['amount' => $money($coupon->maximum_discount)]) : null,
                        $all ? null : __('welcome.gift.plans_only', ['plans' => $bundles->pluck('name')->join(__('welcome.gift.separator'))]),
                        $coupon->ends_at ? __('welcome.gift.until', ['date' => $coupon->ends_at->locale(app()->getLocale())->translatedFormat('j F Y')]) : null,
                    ])),
                ];
            })->values()->all();
    }

    private function number(float|string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }

    private function currency(string $code): string
    {
        return app()->getLocale() === 'ar' && $code === 'SAR' ? 'ريال' : $code;
    }

    private function key(User $user): string
    {
        return 'welcome-modal:'.$user->id;
    }
}
