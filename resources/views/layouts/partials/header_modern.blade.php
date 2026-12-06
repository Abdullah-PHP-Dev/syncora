<header class="theme-header">
    <div class="theme-nav">
        <a href="{{ route('home') }}" class="theme-brand" aria-label="{{ __('Socialeaz home') }}">
            <img src="{{ asset('assets/images/home-theme/logo.webp') }}" alt="Socialeaz" width="145" height="40">
        </a>
        <button class="theme-menu-toggle" type="button" aria-controls="primary-navigation" aria-expanded="false" aria-label="{{ __('Toggle menu') }}"><span aria-hidden="true">☰</span></button>
        <nav id="primary-navigation" class="theme-links" aria-label="{{ __('Primary navigation') }}">
            <details class="theme-product-dropdown theme-product-dropdown-wide" data-product-dropdown>
                <summary>{{ __('Product') }} <span class="theme-dropdown-chevron" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span></summary>
                <div class="theme-product-menu">
                    @foreach(['growth' => __('BUSINESS GROWTH'), 'social' => __('SOCIAL MEDIA')] as $group => $groupLabel)
                    <p class="theme-product-menu-label">{{ $groupLabel }}</p>
                    <div class="theme-product-menu-grid theme-product-menu-grid-wide">
                        @foreach(collect(config('marketing-products'))->where('group', $group) as $slug => $menuProduct)
                            <a class="theme-product-menu-item" href="{{ route('product.'.$slug) }}" @if(request()->routeIs('product.'.$slug)) aria-current="page" @endif>
                                <span class="theme-icon theme-icon-{{ $menuProduct['color'] }}">@include('front.partials.home-icon', ['icon' => $menuProduct['icon']])</span>
                                <span class="theme-product-menu-copy"><strong>{{ $menuProduct['title'][app()->getLocale()] ?? $menuProduct['title']['en'] }}</strong><small>{{ $menuProduct['menu'][app()->getLocale()] ?? $menuProduct['menu']['en'] }}</small></span>
                            </a>
                        @endforeach
                    </div>
                    @endforeach
                </div>
            </details>
            <details class="theme-product-dropdown" data-solutions-dropdown>
                <summary>{{ __('Solutions') }} <span class="theme-dropdown-chevron" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span></summary>
                <div class="theme-product-menu">
                    <p class="theme-product-menu-label">{{ __('FIND YOUR WORKFLOW') }}</p>
                    <div class="theme-product-menu-grid">
                        @foreach(config('marketing-solutions') as $slug => $solution)
                            <a class="theme-product-menu-item" href="{{ route('solutions.'.$slug) }}">
                                <span class="theme-icon theme-icon-{{ $solution['color'] }}">@include('front.partials.home-icon', ['icon' => $solution['icon']])</span>
                                <span class="theme-product-menu-copy"><strong>{{ $solution['title'][app()->getLocale()] ?? $solution['title']['en'] }}</strong><small>{{ $solution['menu'][app()->getLocale()] ?? $solution['menu']['en'] }}</small></span>
                            </a>
                        @endforeach
                    </div>
                </div>
            </details>
            <a href="{{ route('services') }}" @if(request()->routeIs('services')) aria-current="page" @endif>{{ __('Services') }}</a>
            <a href="{{ route('pricing') }}">{{ __('Pricing') }}</a>
            <a href="{{ route('contact') }}" @if(request()->routeIs('contact')) aria-current="page" @endif>{{ __('Contact') }}</a>
        </nav>
        <div class="theme-nav-actions">
            <a href="{{ route('login') }}">{{ __('Log in') }}</a>
            <a href="{{ route('register') }}" class="theme-button theme-button-primary theme-button-small">{{ __('Get started') }} <span>→</span></a>
        </div>
        <details class="theme-language-dropdown">
            <summary aria-label="{{ __('Choose language') }}">{{ app()->getLocale() === 'ar' ? 'العربية' : 'EN' }} <span class="theme-dropdown-chevron" aria-hidden="true">@include('front.partials.home-icon', ['icon' => 'chevron-down'])</span></summary>
            <nav aria-label="{{ __('Language') }}">
                @foreach (['en' => 'English', 'ar' => 'العربية'] as $locale => $label)
                    <a href="{{ LaravelLocalization::getLocalizedURL($locale, request()->fullUrl(), [], true) }}"
                       lang="{{ $locale }}" hreflang="{{ $locale }}"
                       @if(app()->getLocale() === $locale) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </details>
    </div>
</header>
