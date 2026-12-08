@php
    $googleGrowthRows = [
        ['google-analytics', 'Google Analytics 4', 'traffic', 'bars'],
        ['search-console', 'Search Console', 'search', 'trend'],
        ['google-ads', 'Google Ads', 'campaigns', 'bars'],
        ['speed', $growthCopy('speed'), 'devices', 'score'],
        ['business-profile', $growthCopy('profile'), 'updates', 'pin'],
    ];
@endphp

<figure class="home-growth-art home-growth-google">
    <div class="home-growth-laptop" aria-hidden="true">
        <img class="home-growth-plant" src="{{ asset('assets/icons/home-option-showcases/plant.svg') }}" alt="" width="56" height="88" loading="lazy">
        <div class="home-growth-laptop-screen">
            <img class="home-growth-wordmark" src="{{ asset('assets/icons/home-option-growth/google-wordmark.svg') }}" alt="" width="110" height="36" loading="lazy">
            <svg class="home-growth-search" viewBox="0 0 180 31" fill="none">
                <rect x="1" y="1" width="178" height="29" rx="14.5" fill="white" stroke="var(--growth-blue-edge)" stroke-width="2"/>
                <path d="M14 15h29" stroke="var(--growth-blue-edge)" stroke-width="4" stroke-linecap="round"/>
                <circle cx="159" cy="14" r="4" stroke="var(--theme-blue)" stroke-width="2"/>
                <path d="m162 17 4 4" stroke="var(--theme-blue)" stroke-width="2" stroke-linecap="round"/>
            </svg>
            <svg class="home-growth-laptop-chart" viewBox="0 0 186 74">
                <g fill="var(--growth-art-blue)"><rect x="6" y="58" width="23" height="11" rx="2" opacity=".54"/><rect x="36" y="50" width="23" height="19" rx="2" opacity=".61"/><rect x="66" y="45" width="23" height="24" rx="2" opacity=".67"/><rect x="96" y="36" width="23" height="33" rx="2" opacity=".79"/><rect x="126" y="21" width="23" height="48" rx="2" opacity=".9"/></g>
                <path d="M35 39c27 5 52-1 75-23l-6-4 15-4-5 15-3-4C88 42 62 48 35 42z" fill="var(--growth-art-blue)"/>
            </svg>
        </div>
        <svg class="home-growth-laptop-base" viewBox="0 0 275 33">
            <path d="M38 2h200l34 15-5 8a12 12 0 0 1-10 4H68c-14 0-19-3-30-6L3 11Z" fill="#778cb1"/>
            <path d="M38 2h200l34 15-203 8L3 11Z" fill="#d2ddef"/>
            <path d="M50 5h173l21 7-176 5-36-6z" fill="#506386"/>
            <path d="M50 8h175M56 11l172-1m-166 4 171-2" stroke="#c3cfe2" stroke-width=".8" stroke-dasharray="6 2"/>
            <path d="m105 17 57-1 16 4-58 2z" fill="#edf2fa"/>
        </svg>
        <span class="home-growth-ads-badge"><img src="{{ asset($growthBrands.'google-ads.svg') }}" alt="" width="37" height="37" loading="lazy"></span>
    </div>

    <div class="home-growth-google-panel">
        <ul class="home-growth-google-services">
            @foreach ($googleGrowthRows as [$brand, $name, $description, $visual])
                <li class="home-growth-service home-growth-service-{{ $brand }}">
                    <span class="home-growth-service-icon" aria-hidden="true">
                        @if ($brand === 'speed')
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M3 17a9 9 0 1 1 18 0M5 11l2 1m5-5v2m7 2-2 1m-5 4 4-5"/><circle cx="12" cy="16" r="1.2"/></svg>
                        @else
                            <img src="{{ asset($growthBrands.$brand.'.svg') }}" alt="" width="26" height="26" loading="lazy">
                        @endif
                    </span>
                    <span class="home-growth-service-copy"><strong><bdi>{{ $name }}</bdi></strong><small>{{ $growthCopy($description) }}</small></span>
                    <span class="home-growth-service-metric" aria-hidden="true">
                        @switch($visual)
                            @case('bars')
                                <svg viewBox="0 0 44 28" fill="currentColor"><rect x="2" y="20" width="5" height="7" rx="1"/><rect x="10" y="15" width="5" height="12" rx="1"/><rect x="18" y="10" width="5" height="17" rx="1"/><rect x="26" y="7" width="5" height="20" rx="1"/><rect x="34" y="2" width="5" height="25" rx="1"/></svg>
                                @break
                            @case('trend')
                                <svg viewBox="0 0 44 28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 23 10-10 6 5 8-9 6 3 8-9m-6 0h6v6"/></svg>
                                @break
                            @case('score')
                                <bdi class="home-growth-speed-score">98</bdi>
                                @break
                            @case('pin')
                                <svg viewBox="0 0 44 28" fill="none"><path d="M14 11c0 5-6 9-6 9s-6-4-6-9a6 6 0 0 1 12 0Z" fill="currentColor"/><circle cx="8" cy="11" r="2" fill="white"/><path d="M20 9h22m-22 7h15" stroke="currentColor" stroke-width="3" stroke-linecap="round" opacity=".6"/></svg>
                                @break
                        @endswitch
                    </span>
                </li>
            @endforeach
        </ul>
        <p class="home-growth-sample">{{ $growthCopy('sample') }}</p>
    </div>
</figure>
