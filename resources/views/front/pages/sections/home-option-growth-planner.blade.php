@php
    $calendarBrands = [
        'facebook' => 'Facebook', 'instagram' => 'Instagram', 'threads' => 'Threads',
        'tiktok' => 'TikTok', 'x' => 'X', 'youtube' => 'YouTube',
        'linkedin' => 'LinkedIn', 'business-profile' => 'Google Business Profile', 'pinterest' => 'Pinterest',
    ];
@endphp

<figure class="home-growth-art home-growth-planner" aria-label="{{ $growthCopy('calendar_example') }}">
    <ul class="home-growth-planner-brands">
        @foreach ($calendarBrands as $mark => $name)
            <li class="home-growth-brand-{{ $mark }}"><img src="{{ asset($mark === 'x' ? 'assets/icons/social/x.svg' : $growthBrands.$mark.'.svg') }}" alt="{{ $name }}" width="26" height="26" loading="lazy"></li>
        @endforeach
    </ul>
    <svg class="home-growth-planner-arrow" viewBox="0 0 125 56" fill="none" aria-hidden="true">
        <path d="M4 36c25 31 65 19 105-19" stroke="var(--theme-hover)" stroke-width="1.4" stroke-dasharray="5 4" stroke-linecap="round"/>
        <path d="M100 14 123 5l-7 23z" fill="var(--growth-art-blue)"/>
    </svg>

    <div class="home-growth-calendar" aria-hidden="true">
        <div class="home-growth-calendar-toolbar">
            <span class="home-growth-calendar-brand">@include('front.partials.home-icon', ['icon' => 'calendar']) <strong>{{ $growthCopy('calendar') }}</strong></span>
            <span class="home-growth-calendar-date"><span class="home-growth-calendar-nav">‹ ›</span><bdi>{{ $growthCopy('month_label') }}</bdi></span>
            <span class="home-growth-calendar-views"><span>{{ $growthCopy('week') }}</span><strong>{{ $growthCopy('month') }}</strong></span>
        </div>
        <div class="home-growth-calendar-days">
            @foreach ($growthCopy('days') as $day)
                <span>{{ $day }}</span>
            @endforeach
        </div>
        <div class="home-growth-calendar-posts">
            <div class="home-growth-calendar-lines">@for ($day = 0; $day < 21; $day++)<span></span>@endfor</div>
            @foreach (['instagram', 'linkedin', 'facebook', 'youtube', 'x'] as $mark)
                <div class="home-growth-post home-growth-post-{{ $mark }}">
                    <img src="{{ asset($mark === 'x' ? 'assets/icons/social/x.svg' : $growthBrands.$mark.'.svg') }}" alt="" width="18" height="18" loading="lazy">
                    <span></span>
                </div>
            @endforeach
            @foreach (['plants', 'coast', 'terrace'] as $scene)
                <div class="home-growth-thumbnail home-growth-thumbnail-{{ $scene }}">
                    @include('front.pages.sections.home-option-growth-thumbnail')
                </div>
            @endforeach
        </div>
    </div>
</figure>
