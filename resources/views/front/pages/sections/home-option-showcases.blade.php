@php
    $showcases = [
        'ads' => 'advertising',
        'crm' => 'crm',
        'agent' => 'ai-business-agent',
        'email' => 'email-marketing',
    ];
    $showcaseCopy = fn ($key) => __('home_option_showcases.'.$key);
@endphp

<section class="home-option-showcases" aria-labelledby="home-option-showcases-title">
    <header class="home-option-section-header">
        <h2 id="home-option-showcases-title">{{ $showcaseCopy('heading') }}</h2>
    </header>
    <div class="home-option-showcase-grid">
        @foreach ($showcases as $feature => $slug)
            @php($label = __('home_option_one.ecosystem_'.$feature.'_title'))
            <article class="home-option-showcase home-option-showcase-{{ $feature }}" aria-labelledby="showcase-{{ $feature }}-title">
                <header class="home-option-showcase-heading">
                    <span class="home-option-showcase-icon" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2.15" stroke-linecap="round" stroke-linejoin="round">
                            @switch($feature)
                                @case('ads')
                                    <path d="M5 13h5l13-6v18l-13-6H5a3 3 0 0 1-3-3v-1a2 2 0 0 1 3-2Zm5 6 3 8h4l-3-6m12-8 4-3m-3 7h4m-5 4 4 3"/>
                                    @break
                                @case('crm')
                                    <circle cx="16" cy="9" r="4"/><path d="M7 27v-3c0-4 4-7 9-7s9 3 9 7v3Zm2-14a3.5 3.5 0 1 1 0-6m14 6a3.5 3.5 0 1 0 0-6M5 24H2v-3a6 6 0 0 1 6-5m19 8h3v-3a6 6 0 0 0-6-5"/>
                                    @break
                                @case('agent')
                                    <rect x="6" y="10" width="20" height="16" rx="5"/><path d="M16 10V5M2 15v5m28-5v5m-17 1h6"/><circle cx="16" cy="4" r="1"/><circle cx="11" cy="16" r="1"/><circle cx="21" cy="16" r="1"/>
                                    @break
                                @case('email')
                                    <rect x="3" y="6" width="26" height="20" rx="2"/><path d="m4 8 12 10L28 8"/>
                                    @break
                            @endswitch
                        </svg>
                    </span>
                    <div class="home-option-showcase-title">
                        <p>{{ $label }}</p>
                        <h3 id="showcase-{{ $feature }}-title">{{ $showcaseCopy($feature.'_title') }}</h3>
                    </div>
                    <p class="home-option-showcase-description">{{ $showcaseCopy($feature.'_description') }}</p>
                    <a class="home-option-showcase-link" href="https://labs.socialeaz.com/{{ app()->getLocale() === 'ar' ? 'ar' : 'en' }}/product/{{ $slug }}" aria-label="{{ __('Learn more') }} — {{ $label }}">
                        {{ __('Learn more') }} <span class="home-option-showcase-arrow" aria-hidden="true">→</span>
                    </a>
                </header>

                @include('front.pages.sections.home-option-showcase-art')
            </article>
        @endforeach
    </div>
</section>
