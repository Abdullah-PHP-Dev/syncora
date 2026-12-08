@php
    $brandPath = 'assets/icons/home-option-integrations/';
    $socialPlatforms = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'threads' => 'Threads',
        'tiktok' => 'TikTok',
        'x' => 'X',
        'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube',
        'pinterest' => 'Pinterest',
        'snapchat' => 'Snapchat',
    ];
    $serviceGroups = [
        'messaging' => [
            ['whatsapp', 'WhatsApp Business', route('product.engagement')],
            ['telegram', 'Telegram', route('product.engagement')],
        ],
        'google_services' => [
            ['google-analytics', 'Google Analytics 4', '#option-google'],
            ['google-ads', 'Google Ads', '#option-ads'],
            ['search-console', 'Search Console', '#option-google'],
            ['business-profile', 'Google Business Profile', '#option-google'],
        ],
    ];
@endphp

<section class="home-option-section home-option-platforms" id="channels" aria-labelledby="option-platforms-title">
    <header class="home-option-section-header">
        <span class="home-option-section-badge">
            @include('front.partials.home-icon', ['icon' => 'link'])
            {{ __('home_option_one.integration_badge') }}
        </span>
        <h2 id="option-platforms-title">{{ __('home_option_one.integration_title_start') }} <span>{{ __('home_option_one.integration_title_accent') }}</span> {{ __('home_option_one.integration_title_end') }}</h2>
        <p>{{ __('home_option_one.integration_intro') }}</p>
    </header>

    <div class="home-option-platform-layout">
        <section class="home-option-platform-group home-option-platform-social" aria-labelledby="option-platform-social-title">
            <header class="home-option-platform-group-header">
                <span class="home-option-platform-group-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m12 3 9 5-9 5-9-5 9-5Zm9 9-9 5-9-5m18 4-9 5-9-5"/>
                    </svg>
                </span>
                <div>
                    <h3 id="option-platform-social-title">{{ __('home_option_one.integration_social') }}</h3>
                    <p>{{ __('home_option_one.integration_social_intro') }}</p>
                </div>
            </header>
            <ul class="home-option-platform-tiles">
                @foreach ($socialPlatforms as $brand => $platform)
                    <li class="home-option-platform-tile">
                        <img src="{{ asset($brand === 'x' ? 'assets/icons/social/x.svg' : $brandPath.$brand.'.svg') }}" alt="" width="36" height="36" loading="lazy">
                        <bdi>{{ $platform }}</bdi>
                    </li>
                @endforeach
            </ul>
        </section>

        @foreach ($serviceGroups as $group => $services)
            <section class="home-option-platform-group" aria-labelledby="option-platform-{{ $group }}-title">
                <header class="home-option-platform-group-header">
                    <span class="home-option-platform-group-icon">
                        @if ($group === 'google_services')
                            <img src="{{ asset($brandPath.'google.svg') }}" alt="" width="32" height="32">
                        @else
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true">
                                <path d="M20 11.5a8 8 0 0 1-8 8H5l1.6-3.2A8 8 0 1 1 20 11.5Z"/>
                                <path d="M8.5 11.5h.01m3.5 0h.01m3.5 0h.01" stroke-width="2.3" stroke-linecap="round"/>
                            </svg>
                        @endif
                    </span>
                    <div>
                        <h3 id="option-platform-{{ $group }}-title">{{ __('home_option_one.integration_'.$group) }}</h3>
                        <p>{{ __('home_option_one.integration_'.$group.'_intro') }}</p>
                    </div>
                </header>
                <ul class="home-option-platform-services">
                    @foreach ($services as [$brand, $platform, $url])
                        <li>
                            <a class="home-option-platform-service" href="{{ $url }}">
                                <img src="{{ asset($brandPath.$brand.'.svg') }}" alt="" width="36" height="36" loading="lazy">
                                <span><strong><bdi>{{ $platform }}</bdi></strong><small>{{ __('home_option_one.integration_'.$brand) }}</small></span>
                                <span class="home-option-platform-chevron">@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>

    <footer class="home-option-platform-footer">
        <ul class="home-option-platform-benefits">
            @foreach (['setup', 'official', 'sync'] as $benefit)
                <li>
                    <span class="home-option-platform-benefit-icon">
                        @if ($benefit === 'official')
                            @include('front.partials.home-icon', ['icon' => 'shield'])
                        @else
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                @if ($benefit === 'setup')
                                    <path d="M13 2 3 14h7l-1 8 12-13h-8l1-7Z"/>
                                @else
                                    <path d="M20 5v5h-5M4 19v-5h5M4.4 9a8 8 0 0 1 13.2-4L20 8M4 16l2.4 3A8 8 0 0 0 19.6 15"/>
                                @endif
                            </svg>
                        @endif
                    </span>
                    <div>
                        <strong>{{ __('home_option_one.integration_'.$benefit) }}</strong>
                        <small>{{ __('home_option_one.integration_'.$benefit.'_detail') }}</small>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="home-option-section-actions">
            <a class="theme-button theme-button-primary" href="{{ route('product.integrations') }}">{{ __('Learn more') }} <span aria-hidden="true">→</span></a>
        </div>
    </footer>
</section>
