<div class="home-option-ecosystem-features">
    @foreach ($features as $feature)
        @php
            $businessFeature = isset($businessFeatures[$feature]);
            $productSlug = $businessFeatures[$feature] ?? $feature;
            ['icon' => $icon, 'color' => $color] = $products[$productSlug];
        @endphp
        <a class="home-option-ecosystem-feature" href="{{ route('product.'.$productSlug) }}" @if ($businessFeature) id="option-{{ $feature }}" @endif>
            <span class="theme-icon theme-icon-{{ $color }}">
                @include('front.pages.sections.home-option-ecosystem-feature-icon')
            </span>
            <div>
                <h4>{{ __('home_option_one.ecosystem_'.$feature.'_title') }}</h4>
                <p>{{ __('home_option_one.ecosystem_'.$feature.'_summary') }}</p>
            </div>
            @if ($feature === 'google')
                <span class="home-option-ecosystem-google-preview" aria-hidden="true">
                    <img src="{{ asset('assets/icons/home-option-integrations/business-profile.svg') }}" alt="" width="48" height="48">
                    <span><i></i><i></i><i></i><i></i></span>
                </span>
            @endif
        </a>
    @endforeach
</div>
