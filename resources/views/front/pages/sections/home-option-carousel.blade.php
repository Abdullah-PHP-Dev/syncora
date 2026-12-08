<section class="home-option-carousel" data-home-carousel aria-label="{{ __('home_option_one.ecosystem') }}">
    <div class="home-option-carousel-controls" data-carousel-controls hidden>
        <button type="button" data-carousel-toggle
            data-play-label="{{ __('home_option_one.play_banners') }}"
            data-pause-label="{{ __('home_option_one.pause_banners') }}"
            aria-label="{{ __('home_option_one.pause_banners') }}">
            <span data-carousel-toggle-icon aria-hidden="true">Ⅱ</span>
        </button>
        <button type="button" data-carousel-picker="0" aria-controls="option-hero-social" aria-pressed="true" aria-label="{{ __('home_option_one.social_banner_title') }}"></button>
        <button type="button" data-carousel-picker="1" aria-controls="option-hero-business" aria-pressed="false" aria-label="{{ __('home_option_one.business_title') }} {{ __('home_option_one.business_accent') }}"></button>
    </div>

    <div class="home-option-carousel-stage">
        <div class="home-option-carousel-arrows" data-carousel-arrows hidden>
            <button type="button" class="home-option-carousel-arrow" data-carousel-step="-1" aria-label="{{ __('home_option_one.previous_banner') }}">
                <span>@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span>
            </button>
            <button type="button" class="home-option-carousel-arrow" data-carousel-step="1" aria-label="{{ __('home_option_one.next_banner') }}">
                <span>@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span>
            </button>
        </div>
        <div data-carousel-slide id="option-hero-social">
            @include('front.pages.sections.home-social-hero')
        </div>
        <div data-carousel-slide id="option-hero-business" hidden inert>
            <section class="theme-hero home-option-business-hero" aria-labelledby="option-growth-hero-title">
                <div class="theme-hero-copy">
                    <p class="theme-eyebrow">{{ __('home_option_one.business_eyebrow') }}</p>
                    <h1 id="option-growth-hero-title">{{ __('home_option_one.business_title') }}<br><span>{{ __('home_option_one.business_accent') }}</span></h1>
                    <p class="theme-hero-lead">{{ __('home_option_one.business_banner_summary') }}</p>
                    @include('front.pages.sections.home-hero-actions')
                    @include('front.pages.sections.home-creator-proof')
                </div>
                @include('front.pages.sections.home-option-journey')
            </section>
        </div>
    </div>
</section>
