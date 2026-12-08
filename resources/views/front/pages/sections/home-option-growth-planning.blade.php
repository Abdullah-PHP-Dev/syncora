@php
    $growthCopy = fn ($key) => __('home_option_growth.'.$key);
    $growthLocale = app()->getLocale() === 'ar' ? 'ar' : 'en';
    $growthBrands = 'assets/icons/home-option-integrations/';
    $growthCards = ['google' => 'google-growth', 'planner' => 'scheduling-publishing'];
@endphp

<section class="home-option-growth-planning" aria-label="{{ $growthCopy('section') }}">
    @foreach ($growthCards as $feature => $slug)
        <article class="home-growth-card" id="{{ $feature === 'planner' ? 'planner' : 'google-growth' }}" aria-labelledby="home-growth-{{ $feature }}-title">
            <header class="home-growth-heading">
                <span class="home-growth-heading-icon" aria-hidden="true">
                    @if ($feature === 'google')
                        <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.9"><circle cx="16" cy="16" r="13"/><ellipse cx="16" cy="16" rx="6" ry="13"/><path d="M3 16h26M6 9h20M6 23h20"/></svg>
                    @else
                        @include('front.partials.home-icon', ['icon' => 'calendar'])
                    @endif
                </span>
                <div class="home-growth-heading-copy">
                    <h2 id="home-growth-{{ $feature }}-title">{{ $growthCopy($feature.'_title') }}</h2>
                    <p>{{ $growthCopy($feature.'_description') }}</p>
                    <a class="home-growth-link" href="https://labs.socialeaz.com/{{ $growthLocale }}/product/{{ $slug }}" aria-label="{{ __('Learn more') }} — {{ $growthCopy($feature.'_title') }}">
                        {{ __('Learn more') }} <span aria-hidden="true">→</span>
                    </a>
                </div>
            </header>
            @include('front.pages.sections.home-option-growth-'.$feature)
        </article>
    @endforeach
</section>
