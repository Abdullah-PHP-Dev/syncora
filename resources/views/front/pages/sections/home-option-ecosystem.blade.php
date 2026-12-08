@php
    $products = config('marketing-products');
    $businessFeatures = [
        'ads' => 'advertising-management',
        'crm' => 'crm-sales',
        'email' => 'email-marketing',
        'agent' => 'ai-business-agent',
        'google' => 'google-business-website-growth',
    ];
    $socialFeatures = [
        'content-creation', 'ai-assistant', 'engagement', 'analytics',
        'scheduling-publishing', 'integrations', 'collaboration',
    ];
    $socialLogos = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'x' => 'X', 'youtube' => 'YouTube', 'linkedin' => 'LinkedIn', 'snapchat' => 'Snapchat'];
@endphp

<section class="home-option-section home-option-ecosystem" id="tools" aria-labelledby="option-growth-title">
    <header class="home-option-section-header">
        <span class="home-option-section-badge">
            @include('front.pages.sections.home-option-ecosystem-layers')
            {{ __('home_option_one.ecosystem_eyebrow') }}
        </span>
        <h2 id="option-growth-title">{{ __('home_option_one.ecosystem_headline_start') }} <span>{{ __('home_option_one.ecosystem_headline_accent') }}</span></h2>
        <p>{{ __('home_option_one.ecosystem_intro') }}</p>
    </header>

    <div class="home-option-suites">
        <article class="home-option-suite home-option-suite-business theme-product-card" aria-labelledby="option-business-suite">
            <div class="home-option-suite-copy">
                <div class="home-option-suite-heading">
                    <span class="theme-icon theme-icon-blue home-option-suite-icon">
                        @include('front.pages.sections.home-option-ecosystem-layers')
                    </span>
                    <div>
                        <h3 id="option-business-suite">{{ __('home_option_one.business_suite') }}</h3>
                        <p>{{ __('home_option_one.business_suite_intro') }}</p>
                    </div>
                </div>
                <div class="home-option-suite-growth-icons" aria-hidden="true">
                    @foreach ($businessFeatures as $feature => $productSlug)
                        @php
                            ['icon' => $icon, 'color' => $color] = $products[$productSlug];
                        @endphp
                        <span class="theme-icon theme-icon-{{ $color }}">
                            @include('front.pages.sections.home-option-ecosystem-feature-icon')
                        </span>
                    @endforeach
                </div>
            </div>

            <figure class="home-option-suite-preview home-option-suite-dashboard">
                <figcaption>
                    <img src="{{ asset('assets/images/home-theme/logo.webp') }}" width="61" height="17" alt="Socialeaz">
                    <small>{{ __('home_option_one.ecosystem_sample_data') }}</small>
                </figcaption>
                <div class="home-option-suite-dashboard-content">
                    <div class="home-option-suite-sidebar" aria-hidden="true">
                        @foreach (['browser', 'chart', 'team', 'calendar', 'link'] as $icon)
                            <span>@include('front.partials.home-icon', ['icon' => $icon])</span>
                        @endforeach
                    </div>
                    <div class="home-option-suite-performance">
                        <strong>{{ __('home_option_one.business_dashboard') }}</strong>
                        <svg class="home-option-suite-line" viewBox="0 0 210 58" preserveAspectRatio="none" aria-hidden="true">
                            <path class="home-option-suite-chart-grid" d="M0 15h210M0 33h210M0 51h210"/>
                            <path class="home-option-suite-chart-area" d="M0 50C15 48 23 35 38 40S61 49 77 31s28-6 40-1 25-16 39-14 20 13 31 4 17-13 23-17v55H0Z"/>
                            <path class="home-option-suite-chart-line" d="M0 50C15 48 23 35 38 40S61 49 77 31s28-6 40-1 25-16 39-14 20 13 31 4 17-13 23-17"/>
                        </svg>
                        <dl class="home-option-suite-metrics">
                            @foreach (['new_leads' => '148', 'ecosystem_deals_won' => '24', 'ecosystem_sessions' => '12.4K'] as $metric => $value)
                                <div><dt>{{ __('home_option_one.'.$metric) }}</dt><dd><bdi>{{ $value }}</bdi></dd></div>
                            @endforeach
                        </dl>
                    </div>
                </div>
            </figure>

            @include('front.pages.sections.home-option-ecosystem-features', ['features' => array_keys($businessFeatures)])
        </article>

        <article class="home-option-suite home-option-suite-social theme-product-card" aria-labelledby="option-social-suite">
            <div class="home-option-suite-copy">
                <div class="home-option-suite-heading">
                    <span class="theme-icon theme-icon-blue home-option-suite-icon">
                        @include('front.pages.sections.home-option-ecosystem-layers')
                    </span>
                    <div>
                        <h3 id="option-social-suite">{{ __('home_option_one.social_suite') }}</h3>
                        <p>{{ __('home_option_one.social_suite_intro') }}</p>
                    </div>
                </div>
                <ul class="home-option-suite-platforms" aria-label="{{ __('home_option_one.integration_social') }}">
                    @foreach ($socialLogos as $brand => $label)
                        <li><img src="{{ asset($brand === 'x' ? 'assets/icons/social/x.svg' : 'assets/icons/home-option-integrations/'.$brand.'.svg') }}" alt="{{ $label }}" width="26" height="26" loading="lazy"></li>
                    @endforeach
                </ul>
            </div>
            <figure class="home-option-suite-preview home-option-suite-publishing">
                <span class="home-option-suite-preview-calendar" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'calendar'])</span>
                <figcaption>
                    <strong>{{ __('home_option_one.ecosystem_create_post') }}</strong>
                    <small>{{ __('home_option_one.ecosystem_sample_post') }}</small>
                </figcaption>
                <div class="home-option-suite-placeholder" aria-hidden="true"><span></span><span></span></div>
                <svg class="home-option-suite-thumbnail" viewBox="0 0 120 55" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
                    <circle cx="57" cy="19" r="7"/>
                    <path d="M0 51 25 26q5-5 10 0l25 21 16-13q5-4 10 0l28 21H0Z"/>
                    <path d="m22 55 42-26q6-4 11 1l25 16 10-5 10 10v4Z"/>
                </svg>
            </figure>

            @include('front.pages.sections.home-option-ecosystem-features', ['features' => $socialFeatures])
        </article>
    </div>

    <div class="home-option-section-actions">
        <a class="theme-button theme-button-primary" href="{{ route('pricing') }}#plan-comparison">{{ __('home_option_one.explore_ecosystem') }} <span aria-hidden="true">→</span></a>
        <a class="theme-button theme-button-outline" href="https://www.youtube.com/watch?v=sZ7QQ071v8Q" target="_blank" rel="noopener">
            @include('front.partials.home-icon', ['icon' => 'play']) {{ __('home_option_one.watch_crm_overview') }}
        </a>
    </div>
</section>
