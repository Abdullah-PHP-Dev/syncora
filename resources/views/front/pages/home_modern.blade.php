@extends('layouts.apps')

@section('title', __('Socialeaz — Your all-in-one business growth platform'))
@section('meta_description', __('Social media, ads, CRM, email marketing, an AI business agent and Google tools in one platform for growing businesses and agencies.'))

@push('styles')
@vite('resources/css/marketing-home.css')
<link rel="stylesheet" href="{{ asset('assets/css/product-pages.css') }}?v={{ filemtime(public_path('assets/css/product-pages.css')) }}">
@endpush

@php
    $products = collect(config('marketing-products'));
    $copy = fn ($value) => $value[app()->getLocale()] ?? $value['en'];
    $modules = [
        ['calendar', 'pink', 'Social media', 'Publishing, inbox & analytics'],
        ['megaphone', 'amber', 'Advertising', 'Campaigns & real spend'],
        ['contacts', 'green', 'CRM', 'Leads, deals & automations'],
        ['mail', 'blue', 'Email marketing', 'Campaigns & reports'],
        ['bot', 'purple', 'AI Business Agent', 'Answers from your FAQs'],
        ['globe', 'cyan', 'Google growth', 'Analytics, Search & Profile'],
    ];
@endphp

@section('content')
<div @class(['theme-page', 'home-growth' => !View::hasSection('home_platforms')])>
    @section('home_hero')
    <section class="theme-hero" aria-labelledby="hero-title">
        <div class="theme-hero-copy">
            <p class="theme-eyebrow">{{ __('YOUR ALL-IN-ONE BUSINESS GROWTH PLATFORM') }}</p>
            <h1 id="hero-title">{{ __('From social engagement') }} <br>{{ __('to') }} <span>{{ __('business growth.') }}</span></h1>
            <p class="theme-hero-lead">{{ __('Everything your business needs, in one platform: social media, ads, CRM, email marketing, an AI business agent and Google tools.') }}</p>
            <div class="theme-actions">
                <a href="{{ route('register') }}" class="theme-button theme-button-primary">{{ __('Start your free trial') }} <span>→</span></a>
                <a target="_blank" rel="noopener" href="https://www.youtube.com/watch?v=sZ7QQ071v8Q" class="theme-button theme-button-outline">@include('front.partials.home-icon', ['icon' => 'play']) {{ __('Watch demo') }}</a>
            </div>
            <p class="home-growth-trial">{{ __('Try Socialeaz free for 14 days.') }}</p>
        </div>
        <div class="theme-hero-art home-growth-hub" aria-label="{{ __('Socialeaz modules') }}">
            <div class="home-growth-hub-core"><img src="{{ asset('assets/images/home-theme/apple-touch-icon.png') }}" width="64" height="64" alt=""><strong>Socialeaz</strong></div>
            <ul class="home-growth-hub-grid">
                @foreach($modules as [$icon, $color, $title, $hint])
                <li><span class="theme-icon theme-icon-{{ $color }}">@include('front.partials.home-icon', ['icon' => $icon])</span><div><strong>{{ __($title) }}</strong><small>{{ __($hint) }}</small></div></li>
                @endforeach
            </ul>
        </div>
    </section>
    @show

    @section('home_platforms')
    <section class="home-growth-platforms" aria-labelledby="platforms-title">
        <h2 id="platforms-title">{{ __('Connected to the platforms your business runs on') }}</h2>
        <ul>
            @foreach(['Facebook', 'Instagram', 'TikTok', 'Snapchat', 'X', 'LinkedIn', 'YouTube', 'WhatsApp'] as $platform)
            <li class="feature-platform-{{ strtolower($platform) }}" title="{{ $platform }}">@include('front.partials.social-brand-icon', ['platform' => $platform])<span>{{ $platform }}</span></li>
            @endforeach
            @foreach(['Threads', 'Pinterest', 'Telegram', 'Google Analytics', 'Search Console', 'Google Ads', 'Google Business Profile', 'ChatGPT Ads'] as $platform)
            <li><span>{{ $platform }}</span></li>
            @endforeach
        </ul>
        <a href="{{ route('product.integrations') }}" class="theme-learn">{{ __('See all integrations') }} <span>→</span></a>
    </section>

    <section class="home-growth-ecosystem" id="product" aria-labelledby="ecosystem-title">
        <div class="feature-section-heading"><p class="theme-eyebrow">{{ __('THE SOCIALEAZ ECOSYSTEM') }}</p><h2 id="ecosystem-title">{{ __('One platform. Every part of your growth.') }}</h2><p class="feature-workflow-description">{{ __('Start with the tools you need today and add the rest as your business grows, all in the same workspace.') }}</p></div>
        @foreach(['growth' => __('Grow your business'), 'social' => __('Run your social media')] as $group => $groupLabel)
        <h3 class="home-growth-group">{{ $groupLabel }}</h3>
        <div class="home-growth-modules">
            @foreach($products->where('group', $group) as $slug => $product)
            <a href="{{ route('product.'.$slug) }}" class="home-growth-module">
                <span class="theme-icon theme-icon-{{ $product['color'] }}">@include('front.partials.home-icon', ['icon' => $product['icon']])</span>
                <strong>{{ $copy($product['title']) }}</strong>
                <small>{{ $copy($product['menu']) }}</small>
            </a>
            @endforeach
        </div>
        @endforeach
    </section>

    <section class="home-growth-spotlights" aria-label="{{ __('Product highlights') }}">
        @foreach([
            ['advertising', 'ads', 'Every ad platform, one clear picture.', 'Create campaigns on Meta, Google, TikTok, Snapchat, X and LinkedIn and follow real spend, never estimates.'],
            ['crm', 'crm', 'Turn conversations into customers.', 'Capture leads from your inbox and lead forms, score them and move deals through your pipeline.'],
            ['ai-business-agent', 'agent', 'Answers your customers can trust.', 'The AI agent replies with your own published FAQs, word for word, and never invents an answer.'],
            ['email-marketing', 'email', 'Emails that bring customers back.', 'Design campaigns with AI help, send or schedule them, and see who opened and clicked.'],
            ['google-growth', 'google', 'Grow how customers find you on Google.', 'Analytics 4, Search Console, Google Ads, site speed and your Business Profile in one place.'],
        ] as [$slug, $visual, $title, $text])
        <article class="theme-product-card home-growth-spotlight">
            <div class="theme-card-heading">
                <span class="theme-icon theme-icon-{{ $products[$slug]['color'] }}">@include('front.partials.home-icon', ['icon' => $products[$slug]['icon']])</span>
                <div><h2>{{ __($title) }}</h2><p>{{ __($text) }}</p></div>
                <a href="{{ route('product.'.$slug) }}" class="theme-learn">{{ __('Learn more') }} <span class="sr-only">{{ $copy($products[$slug]['title']) }}</span> <span aria-hidden="true">→</span></a>
            </div>
            <div class="feature-preview">@include('front.pages.products.preview', ['visual' => $visual])</div>
        </article>
        @endforeach
        <article class="theme-product-card home-growth-spotlight" id="planner">
            <div class="theme-card-heading">
                <span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'calendar'])</span>
                <div><h2>{{ __('Plan. Schedule. Stay consistent.') }}</h2><p>{{ __('Publish to Facebook, Instagram, Threads, TikTok, X, LinkedIn, YouTube, Pinterest and Google Business Profile from one calendar.') }}</p></div>
                <a href="{{ route('product.scheduling-publishing') }}" class="theme-learn">{{ __('Learn more') }} <span aria-hidden="true">→</span></a>
            </div>
            <div class="feature-preview"><img src="{{ asset('assets/images/home-theme/planner.webp') }}" width="496" height="226" alt="{{ __('Content planner with a monthly calendar of Instagram, TikTok and LinkedIn posts') }}" loading="lazy"></div>
        </article>
    </section>
    @show

    <section class="theme-copilot" id="copilot" aria-labelledby="copilot-title">
        <div class="theme-copilot-copy">
            <span class="theme-label">@include('front.partials.home-icon', ['icon' => 'spark']) @yield('home_copilot_label', __('AI CONTENT'))</span>
            <h2 id="copilot-title">{{ __('Your creative partner') }}<br>{{ __('for') }} <span>{{ __('social media.') }}</span></h2>
            @section('home_copilot_copy')
            <p>{{ __('Write captions, find ideas and hashtags, and create images with AI. You review everything before it goes live.') }}</p>
            <a href="{{ route('product.ai-assistant') }}" class="theme-button theme-button-primary">{{ __('Explore AI content tools') }} <span>→</span></a>
            @show
        </div>
        <div class="theme-copilot-art">
            @yield('home_copilot_note')
            <img class="theme-composer-image" src="{{ asset('assets/images/home-theme/copilot-composer.webp') }}" width="438" height="113" alt="{{ __('AI Copilot composer with Generate, Rewrite, Social ideas and Hashtags tools') }}" loading="lazy">
            <img class="theme-post-image" src="{{ asset('assets/images/home-theme/copilot-post.webp') }}" width="509" height="131" alt="{{ __('Generated product post with a caption and social platform icons') }}" loading="lazy">
        </div>
    </section>

    @yield('home_growth_planning')

    <section class="theme-collaboration" id="solutions" aria-labelledby="collaboration-title">
        <div class="theme-collaboration-copy">
            @section('home_collaboration_copy')
            <div class="theme-card-heading">
                <span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'layers'])</span>
                <div><h2 id="collaboration-title">{{ __('Built for agencies and multi-brand teams.') }}</h2><p>{{ __('Give every brand or client its own workspace, and give every team member exactly the access they need.') }}</p></div>
            </div>
            <ul class="theme-check-list">
                <li>{{ __('A separate workspace for each brand or client') }}</li>
                <li>{{ __('Roles and modules per team member, per workspace') }}</li>
                <li>{{ __('Post approvals before anything is published') }}</li>
                <li>{{ __('Publishing API with MCP on Pro and Business') }}</li>
            </ul>
            <a href="{{ route('solutions.agencies') }}" class="theme-learn">{{ __('Socialeaz for agencies') }} <span>→</span></a>
            @show
        </div>
        <img src="{{ asset('assets/images/home-theme/approvals.webp') }}" width="516" height="155" alt="{{ __('Team workspace showing content approvals and review requests') }}" loading="lazy">
    </section>

    @include('front.pages.sections.billing-workflow-pricing')

    @section('home_faq')
    <section class="feature-faq home-growth-faq" aria-labelledby="home-faq-title">
        <div class="feature-section-heading"><p class="theme-eyebrow">{{ __('QUESTIONS') }}</p><h2 id="home-faq-title">{{ __('Your questions, answered.') }}</h2></div>
        <div>@foreach(config('marketing-faqs.home', []) as $faq)<details @if($loop->first) open @endif><summary>{{ __($faq['question']) }}<span aria-hidden="true">+</span></summary><p>{{ __($faq['answer']) }}</p></details>@endforeach</div>
    </section>
    @show

    @yield('home_testimonials')

    @section('home_final_cta')
    <section class="theme-final-cta" id="final-cta">
        <div><h2>{{ __('Ready to grow your business?') }}</h2><p>{{ __('Bring your social media, ads, customers and campaigns together in Socialeaz. Try it free for 14 days.') }}</p></div>
        <div class="theme-actions"><a href="{{ route('register') }}" class="theme-button theme-button-white">{{ __('Start your free trial') }} <span>→</span></a><a href="{{ route('pricing') }}" class="theme-button theme-button-ghost">{{ __('Compare plans') }}</a></div>
    </section>
    @show

</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/pricing.js') }}?v={{ filemtime(public_path('assets/js/pricing.js')) }}" defer></script>
@endpush
