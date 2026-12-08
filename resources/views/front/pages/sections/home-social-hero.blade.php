<section class="theme-hero" aria-labelledby="hero-title">
    <div class="theme-hero-copy">
        <p class="theme-eyebrow">{{ __('CREATE · COLLABORATE · GROW') }}</p>
        <h1 id="hero-title">{{ __('Social media') }} <br>{{ __('made') }} <span>{{ __('eaz.') }}</span></h1>
        <p class="theme-hero-lead">{{ __('The all-in-one AI social media workspace') }}<br class="theme-desktop-break"> {{ __('for creators, teams and agencies.') }}</p>
        @include('front.pages.sections.home-hero-actions')
        @include('front.pages.sections.home-creator-proof')
    </div>
    <div class="theme-hero-art">
        <img class="hero-illustration" src="{{ asset('assets/images/home-theme/hero.webp') }}" width="546" height="309" alt="{{ __('Creator surrounded by social platforms, engagement and follower growth') }}" fetchpriority="high">
    </div>
</section>
