@php
    $billingCopy = fn ($key) => __('home_option_subscription.'.$key);
    $paidPlans = $plans->where('is_free', false);
    $featuredPlan = $paidPlans->firstWhere('slug', 'pro') ?? $paidPlans->firstWhere('is_popular', true) ?? $paidPlans->first();
    $allowanceIcons = [
        'publishing_accounts' => 'layers',
        'advertising_accounts' => 'ads',
        'scheduled_published_posts' => 'calendar',
    ];
    $allowances = $features->keyBy('key');
    $tamaraAvailable = filled(config('services.payment.tamara.base_url')) && filled(config('services.payment.tamara.api_token'));
@endphp

<section class="home-option-subscription" id="simple-billing" aria-labelledby="option-subscription-title">
    <header class="option-subscription-intro">
        <span class="option-subscription-eyebrow">
            @include('front.pages.sections.home-option-ecosystem-layers')
            {{ $billingCopy('label') }}
        </span>
        <h2 id="option-subscription-title">{{ $billingCopy('title_start') }} <span>{{ $billingCopy('title_end') }}</span></h2>
        <svg class="option-subscription-underline" viewBox="0 0 106 17" fill="none" stroke="currentColor" stroke-linecap="round" aria-hidden="true"><path d="M3 13C46 2 79 2 102 9" stroke-width="4"/><path d="M48 10c11-1 22 0 30 2" stroke-width="2"/></svg>
        <p>{{ $billingCopy('description') }}</p>
        <ul class="option-subscription-benefits">
            @foreach ($billingCopy('benefits') as $benefit)
                <li>
                    <span class="option-subscription-check">@include('front.partials.home-icon', ['icon' => 'check'])</span>
                    <span>{{ $benefit }}</span>
                </li>
            @endforeach
        </ul>
    </header>

    <article class="option-subscription-plan" aria-labelledby="option-subscription-plan-title">
        @if ($featuredPlan)
            @php
                $saving = $presentation->yearlySaving($featuredPlan);
                $popularPlan = $featuredPlan->slug === 'pro' || $featuredPlan->is_popular;
                $monthlyPrice = number_format($featuredPlan->price, $featuredPlan->price == (int) $featuredPlan->price ? 0 : 2);
                $yearlyPrice = number_format($featuredPlan->yearly_price, $featuredPlan->yearly_price == (int) $featuredPlan->yearly_price ? 0 : 2);
                $monthlyNote = __('Billed monthly');
                $yearlyNote = __(':amount :currency / month, billed yearly', ['amount' => number_format($featuredPlan->yearly_price / 12, 2), 'currency' => $featuredPlan->currency]);
                $user = auth()->user();
                $canCheckout = $user && !$user->isTeamMember() && $user->hasRole('seller');
                $managePlan = fn ($cycle) => $canCheckout
                    ? route('admin.subscription.checkout', ['plan_id' => $featuredPlan->id, 'cycle' => $cycle])
                    : route('pricing', ['billing' => $cycle]).'#plan-comparison';
            @endphp
            @if ($popularPlan)
                <span class="option-subscription-badge">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 2 3 6.1 6.8 1-4.9 4.8 1.2 6.8-6.1-3.2-6.1 3.2 1.2-6.8-4.9-4.8 6.8-1z"/></svg>
                    {{ $billingCopy('popular_badge') }}
                </span>
            @endif
            <header class="option-subscription-plan-heading">
                <span class="option-subscription-crown">
                    <svg viewBox="0 0 28 28" fill="currentColor" aria-hidden="true"><path d="m3 10 6 5 5-9 5 9 6-5-2.4 12H5.4zM5.4 24h17.2v2H5.4z"/><circle cx="3" cy="9" r="2"/><circle cx="14" cy="5" r="2"/><circle cx="25" cy="9" r="2"/></svg>
                </span>
                <div>
                    <h3 id="option-subscription-plan-title">{{ $billingCopy($popularPlan ? 'popular' : 'featured') }}</h3>
                    <p><bdi>{{ $featuredPlan->name }}</bdi><span aria-hidden="true"> · </span>{{ __('Explore a package from our current plans.') }}</p>
                </div>
            </header>
            <div class="option-subscription-plan-top">
                <nav class="option-subscription-period" aria-label="{{ $billingCopy('billing_period') }}">
                    <a href="{{ route('home.option-one', ['billing' => 'monthly']) }}#simple-billing" data-billing="monthly" @class(['is-selected' => !$yearly]) @if (!$yearly) aria-current="true" @endif>{{ __('Monthly') }}</a>
                    <a href="{{ route('home.option-one', ['billing' => 'yearly']) }}#simple-billing" data-billing="yearly" @class(['is-selected' => $yearly]) @if ($yearly) aria-current="true" @endif>{{ __('Yearly') }}</a>
                </nav>
                @if ($saving > 0)
                    <span class="option-subscription-saving" data-saving @if (!$yearly) hidden @endif>{{ __('Save up to :percent%', ['percent' => $saving]) }}</span>
                @endif
            </div>
            <div class="option-subscription-plan-body">
                <div class="option-subscription-plan-price">
                    <div class="option-subscription-rate" aria-live="polite" aria-atomic="true">
                        <bdi><strong data-price data-monthly="{{ $monthlyPrice }}" data-yearly="{{ $yearlyPrice }}">{{ $yearly ? $yearlyPrice : $monthlyPrice }}</strong> {{ $featuredPlan->currency }}</bdi>
                        <span data-period data-monthly="{{ __('/ month') }}" data-yearly="{{ __('/ year') }}">{{ $yearly ? __('/ year') : __('/ month') }}</span>
                    </div>
                    <p class="option-subscription-billing-note">
                        <span class="option-subscription-note-size" aria-hidden="true">{{ $yearlyNote }}</span>
                        <span data-billing-note data-monthly="{{ $monthlyNote }}" data-yearly="{{ $yearlyNote }}">{{ $yearly ? $yearlyNote : $monthlyNote }}</span>
                    </p>
                </div>
                <a href="{{ $managePlan($yearly ? 'yearly' : 'monthly') }}" class="theme-button theme-button-primary option-subscription-manage" data-plan-cta data-monthly="{{ $managePlan('monthly') }}" data-yearly="{{ $managePlan('yearly') }}">{{ __('Manage Plan') }} <span class="option-subscription-arrow" aria-hidden="true">→</span></a>
            </div>

            <dl class="option-subscription-allowances">
                @foreach ($allowanceIcons as $key => $icon)
                    @if ($allowances->has($key) && isset($featuredPlan->entitlement_settings[$key]))
                        @php
                            [$amount, $period] = array_pad(explode(' · ', $presentation->value($featuredPlan, $allowances->get($key)), 2), 2, null);
                            $monthlyPosts = $key === 'scheduled_published_posts' && $period === __('Per month');
                        @endphp
                        <div>
                            <dt>
                                <span class="option-subscription-icon">
                                    @if ($icon === 'layers')
                                        @include('front.pages.sections.home-option-ecosystem-layers')
                                    @elseif ($icon === 'ads')
                                        @include('front.pages.sections.home-option-ecosystem-feature-icon', ['feature' => 'ads'])
                                    @else
                                        @include('front.partials.home-icon', ['icon' => $icon])
                                    @endif
                                </span>
                                <span>{{ $billingCopy($monthlyPosts ? 'monthly_posts' : $key) }}</span>
                            </dt>
                            <dd><bdi>{{ $amount }}</bdi>@if ($period && !$monthlyPosts)<small>{{ $period }}</small>@endif</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        @else
            <h3 id="option-subscription-plan-title">{{ $billingCopy('featured') }}</h3>
            <p>{{ $billingCopy('no_plan') }}</p>
        @endif
    </article>

    <div class="option-subscription-payment-column">
        <article class="option-subscription-payment" aria-labelledby="option-subscription-payment-title">
            <header>
                <span class="option-subscription-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M6 15h3m3 0h2"/></svg>
                </span>
                <div>
                    <h3 id="option-subscription-payment-title">{{ $billingCopy('payment_title') }}</h3>
                    <p>{{ $billingCopy('payment_description') }}</p>
                </div>
            </header>
            <ul class="option-subscription-logos">
                <li class="option-subscription-card-logos">
                    <img src="{{ asset('assets/icons/home-option-subscription/visa.svg') }}" alt="Visa" loading="lazy">
                    <img src="{{ asset('assets/icons/home-option-subscription/mastercard.svg') }}" alt="Mastercard" loading="lazy">
                </li>
                <li><img src="{{ asset('assets/icons/home-option-subscription/apple-pay.svg') }}" alt="Apple Pay" loading="lazy"></li>
                @if ($tamaraAvailable)
                    <li><img src="{{ asset('assets/img/payment/tammara.png') }}" alt="Tamara" loading="lazy"></li>
                @endif
                <li class="option-subscription-payment-soon">
                    <img src="{{ asset('assets/icons/home-option-subscription/tabby.svg') }}" alt="Tabby" loading="lazy">
                    <small>{{ __('Coming soon') }}</small>
                </li>
            </ul>
        </article>
        <aside class="option-subscription-usage" aria-label="{{ $billingCopy('usage_title') }}">
            <span class="option-subscription-icon">@include('front.partials.home-icon', ['icon' => 'document'])</span>
            <p>{{ $billingCopy('usage_description') }}</p>
        </aside>
    </div>
</section>
