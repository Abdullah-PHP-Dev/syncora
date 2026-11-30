<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Package;
use App\Models\SellerBundle;
use App\Services\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\JsonResponse;

class SubscriptionController extends Controller
{

	/**
	 * @param SubscriptionService $subscriptionService
	 */
	public function __construct(private SubscriptionService $subscriptionService ) {

	}
	/**
	 * Show all packages
	 */
	public function select()
	{
		$packages = Bundle::where('is_active', true)->where('is_free', false)
			->orderBy('sort_order')
			->get();

		return view('admin.subscriptions.subs', compact('packages'));
	}

	/**
	 * Checkout page (confirm package)
	 */
	public function checkout(Request $request)
	{

		$package = Bundle::findOrFail($request->package_id);

		return view('admin.subscriptions.checkout', compact('package'));
	}

	public function showCheckout(Request $request)
	{
		$planId = $request->get('plan_id', $request->get('bundle_id'));
		$cycle = $request->get('cycle', 'monthly');

		$package = Bundle::where('is_active', true)->findOrFail($planId);

        $policy = app(\App\Services\SubscriptionChangePolicy::class);
        if (! $policy->canSelect($policy->current($request->user()), $package)) {
            return redirect()->route('admin.subscription.select')->with('error', __('subscriptions.downgrade_blocked'));
        }

		return view('admin.subscriptions.checkout', compact('package',
			'planId',
			'cycle'
		));
	}



	/**
	 * Activate subscription (after payment success)
	 */
	public function activate(Request $request)
	{
		$user = auth()->user();
		$seller = $user->seller ?? $user;

		$package = Package::findOrFail($request->package_id);

		SellerBundle::updateOrCreate(
			['seller_id' => $seller->id],
			[
				'package_id' => $package->id,
				'price' => $package->price,
				'currency' => $package->currency,
				'status' => 'active',
				'payment_status' => 'paid',
				'starts_at' => Carbon::now(),
				'expires_at' => Carbon::now()->addMonth(),
				'payment_gateway' => 'manual',
				'transaction_id' => null,
				'auto_renew' => false,
			]
		);

		return redirect()->route('dashboard')
			->with('success', 'Subscription activated successfully!');
	}

	/**
	 * Cancel subscription
	 */
	/** Stop automatic renewal: the plan keeps every feature until its end date, then ends. */
	public function cancel(\App\Services\SubscriptionRenewalService $renewals)
	{
		$subscription = $renewals->cancel(auth()->user());

		return back()->with('success', __('subscriptions.renewal.cancelled', ['date' => $subscription->end_date?->translatedFormat('j M Y')]));
	}

	/** Undo a cancellation before the end date. */
	public function resume(\App\Services\SubscriptionRenewalService $renewals)
	{
		$subscription = $renewals->resume(auth()->user());

		return back()->with('success', __('subscriptions.renewal.resumed', ['date' => $subscription->end_date?->translatedFormat('j M Y')]));
	}
	public function plans(Request $request): JsonResponse
	{

		$user                = Auth::user();
        $policy = app(\App\Services\SubscriptionChangePolicy::class);
		$currentSubscription = $policy->current($user);
		$currentBundleId     = $currentSubscription ? $currentSubscription->bundle_id : null;
		$packages            = Bundle::where('is_active', true)->where('is_free', false)->orderBy('sort_order')->get();
        // The administrator's feature catalog (Plans > Features): what each plan includes, in admin order.
        $catalog = \App\Models\PackageFeature::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
		$packages            = $packages->values()->map(function ($package, $index) use ($currentBundleId, $currentSubscription, $policy, $catalog) {
			$monthlyPrice  = (float)$package->price;
			$yearlyPrice   = (float)data_get($package->meta, 'yearly_price', $monthlyPrice * 12);
			$monthlyPlanId = $package->monthly_plan_id ?? $package->id;
			$yearlyPlanId  = $package->yearly_plan_id ?? $package->id;
			$features      = is_array($package->features) ? $package->features : json_decode($package->features ?? '{}', true);
			$features      = is_array($features) ? $features : [];
			$isCurrent     = $currentBundleId == $package->id;
			$isRecommended = $package->is_popular;


			return [

				'id'          => $package->id,
				'name'        => $package->name,
				'description' => $package->description ?? 'Everything you need to grow your business.',
				'currency'    => $package->currency ?? 'SAR',
				'monthly'     => [
					'price'   => $monthlyPrice,
					'plan_id' => $monthlyPlanId,
				],

				'yearly' => [
					'price'   => $yearlyPrice,
					'plan_id' => $yearlyPlanId,
				],

				'display_features' => $package->display_features,
                'entitlements' => $catalog->map(fn ($feature) => [
                    'key' => $feature->key,
                    'name' => $feature->name,
                    'type' => $feature->type,
                    'value' => ($package->entitlement_settings ?? [])[$feature->key] ?? null,
                ])->values(),
                'is_popular' => $package->is_popular,
                'features'       => $features,
				'is_current'     => $isCurrent,
                'can_select' => $policy->canSelect($currentSubscription, $package),
                'selection_message' => $policy->canSelect($currentSubscription, $package) ? null : __('subscriptions.downgrade_blocked'),
                'selection_label' => $isCurrent ? __('subscriptions.renew') : __('subscriptions.upgrade'),
                'blocked_label' => __('subscriptions.available_after_expiry'),
				'is_recommended' => $isRecommended,
				'checkout_url'   => route('admin.subscription.checkout'),

			];
		});

		$current = null;

		if ($currentSubscription) {

			$current = [

				'bundle_id'   => $currentSubscription->bundle_id,
				'bundle_name' => optional($currentSubscription->bundle)->name ?? $currentSubscription->bundle_name ?? 'Current Plan',
				'start_date'  => $currentSubscription->start_date,
				'end_date'    => $currentSubscription->end_date,
				'status'      => $currentSubscription->status,
			];
		}

		return response()->json([

			                        'success' => true,
			                        'data'    => [
				                        'current_subscription' => $current,
				                        'packages'             => $packages,
			                        ],
		                        ]);
	}

	public function checkoutData(Request $request): JsonResponse
	{
		$planId = $request->get('plan_id', $request->get('bundle_id'));
		$cycle = in_array($request->get('cycle'), ['monthly', 'yearly'])
			? $request->get('cycle')
			: 'monthly';

		$package = Bundle::where('is_active', true)
			->where('is_free', false)
			->whereKey($planId)
			->first();

		if (!$package) {
			return response()->json([
				                        'success' => false,
				                        'message' => 'Subscription plan not found.'
			                        ], 404);
		}

        app(\App\Services\SubscriptionChangePolicy::class)->assertCanSelect($request->user(), $package);
		$monthlyPrice = (float) $package->price;
		$yearlyPrice = (float) data_get(
			$package->meta,
			'yearly_price',
			$monthlyPrice * 12
		);

		$monthlyPlanId = $package->monthly_plan_id ?? $package->id;
		$yearlyPlanId = $package->yearly_plan_id ?? $package->id;

		$features = is_array($package->features)
			? $package->features
			: json_decode($package->features ?? '{}', true);

		$features = is_array($features) ? $features : [];

		$currentPlanId = $cycle === 'yearly'
			? $yearlyPlanId
			: $monthlyPlanId;

		return response()->json([
			                        'success' => true,
			                        'data' => [
				                        'id' => $package->id,
				                        'name' => $package->name,
				                        'description' => $package->description
					                        ?? 'Everything you need to grow your business.',
				                        'currency' => $package->currency ?? 'SAR',
				                        'monthly' => [
					                        'price' => $monthlyPrice,
					                        'plan_id' => $monthlyPlanId,
				                        ],
				                        'yearly' => [
					                        'price' => $yearlyPrice,
					                        'plan_id' => $yearlyPlanId,
				                        ],
				                        'selected' => [
					                        'cycle' => $cycle,
					                        'plan_id' => $currentPlanId,
					                        'price' => $cycle === 'yearly'
						                        ? $yearlyPrice
						                        : $monthlyPrice,
				                        ],
				                        'display_features' => $package->display_features,
                                        'features' => $features,
				                        'checkout_url' => route('admin.subscription.checkout.process'),
			                        ]
		                        ]);
	}



    public function coupon(Request $request, \App\Services\CouponService $coupons): JsonResponse
    {
        $data = $request->validate([
            'bundle_id' => ['required', 'integer'],
            'cycle' => ['required', \Illuminate\Validation\Rule::in(['monthly', 'yearly'])],
            'coupon_code' => ['required', 'string', 'max:50'],
            'payment_method' => ['required', \Illuminate\Validation\Rule::in(['card', 'wallet', 'cashback', 'tamara', 'tabby'])],
        ]);
        $bundle = Bundle::where('is_active', true)->where('is_free', false)->findOrFail($data['bundle_id']);
        app(\App\Services\SubscriptionChangePolicy::class)->assertCanSelect($request->user(), $bundle);
        $quote = $coupons->quote($request->user(), $bundle, $data['cycle'], $data['coupon_code'], $data['payment_method']);
        return response()->json(['success' => true, 'message' => __('coupons.applied')] + $quote)->header('Cache-Control', 'no-store');
    }

    public function checkoutProcess(Request $request)
    {
        $data = $request->validate([
            'bundle_id' => ['required', 'integer'],
            'cycle' => ['required', \Illuminate\Validation\Rule::in(['monthly', 'yearly'])],
            'payment_method' => ['required', \Illuminate\Validation\Rule::in(['card', 'wallet', 'cashback', 'tamara', 'tabby'])],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'checkout_key' => ['required', 'uuid'],
            'expected_total' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            // "Renew automatically" (card only): the card is saved and charged each period until cancelled.
            'auto_renew' => ['nullable', 'boolean'],
        ]);
        $method = $data['payment_method'];
        $gateway = in_array($method, ['tamara', 'tabby'], true) ? $method : null;
        $bundle = Bundle::findOrFail($data['bundle_id']);
        $result = app(\App\Services\SubscriptionCheckoutService::class)->start(
            $request->user(), $bundle, $data['cycle'], $gateway ? 'installment' : $method,
            $gateway, $data['coupon_code'] ?? null, $data['checkout_key'], $data['expected_total'] ?? null,
            (bool) ($data['auto_renew'] ?? false),
        );
        if (! ($result['success'] ?? false)) {
            return response()->json($result, ($result['pending'] ?? false) ? 409 : 422);
        }
        return response()->json(['success' => true, 'checkout_url' => $result['redirect_url'] ?? route('dashboard')]);
    }
}
