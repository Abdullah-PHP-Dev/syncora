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
<<<<<<< HEAD
<div class="theme-page home-growth">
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
=======
<div class="theme-page">
    @hasSection('home_hero')
        @yield('home_hero')
    @else
        @include('front.pages.sections.home-social-hero')
    @endif

    @yield('home_platforms')

    @section('home_feature_strip')
    <section class="theme-feature-strip" aria-label="{{ __('Everything in your workspace') }}">
        @foreach ([['spark', 'purple', 'AI Content Creation', 'Create amazing content', 'in seconds.'], ['calendar', 'blue', 'Post Scheduling', 'Plan and automate', 'across all platforms.'], ['chart', 'pink', 'Analytics & Insights', 'Track performance', 'and get insights.'], ['team', 'blue', 'Team Collaboration', 'Work together with', 'approvals and roles.']] as [$icon, $color, $title, $line1, $line2])
            <article class="theme-feature-pill">
                <span class="theme-icon theme-icon-{{ $color }}">@include('front.partials.home-icon', ['icon' => $icon])</span>
                <div><h2>{{ __($title) }}</h2><p>{{ __($line1) }}<br>{{ __($line2) }}</p></div>
            </article>
>>>>>>> homepage-option-one-redesign
        @endforeach
    </section>
    @show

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

    <section class="theme-copilot" id="copilot" aria-labelledby="copilot-title">
        <div class="theme-copilot-copy">
            <span class="theme-label">@include('front.partials.home-icon', ['icon' => 'spark']) {{ __('AI CONTENT') }}</span>
            <h2 id="copilot-title">{{ __('Your creative partner') }}<br>{{ __('for') }} <span>{{ __('social media.') }}</span></h2>
<<<<<<< HEAD
            <p>{{ __('Write captions, find ideas and hashtags, and create images with AI. You review everything before it goes live.') }}</p>
            <a href="{{ route('product.ai-assistant') }}" class="theme-button theme-button-primary">{{ __('Explore AI content tools') }} <span>→</span></a>
=======
            @section('home_copilot_copy')
            <p>{{ __('Get captions, ideas, hashtags and') }}<br class="theme-desktop-break"> {{ __('full content in seconds with AI.') }}</p>
            <a href="{{ route('register') }}" class="theme-button theme-button-primary">{{ __('Try AI Copilot') }} <span>→</span></a>
            @show
>>>>>>> homepage-option-one-redesign
        </div>
        <div class="theme-copilot-art">
            <img class="theme-composer-image" src="{{ asset('assets/images/home-theme/copilot-composer.webp') }}" width="438" height="113" alt="{{ __('AI Copilot composer with Generate, Rewrite, Social ideas and Hashtags tools') }}" loading="lazy">
            <img class="theme-post-image" src="{{ asset('assets/images/home-theme/copilot-post.webp') }}" width="509" height="131" alt="{{ __('Generated product post with a caption and social platform icons') }}" loading="lazy">
        </div>
    </section>

<<<<<<< HEAD
=======
    @yield('home_growth_planning')

    @section('home_product_grid')
    <section class="theme-product-grid" id="product" aria-label="{{ __('Planning and analytics') }}">
        <article class="theme-product-card" id="planner">
            <div class="theme-card-heading">
                <span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'calendar'])</span>
                <div><h2>{{ __('Plan. Schedule. Stay consistent.') }}</h2><p>{{ __('Organize your content, schedule across all platforms') }}<br class="theme-desktop-break"> {{ __('and never miss a post again.') }}</p></div>
                <a href="{{ route('register') }}" class="theme-learn">{{ __('Learn more') }} <span>→</span></a>
            </div>
            <img src="{{ asset('assets/images/home-theme/planner.webp') }}" width="496" height="226" alt="{{ __('Content planner with a monthly calendar of Instagram, TikTok and LinkedIn posts') }}" loading="lazy">
        </article>
        <article class="theme-product-card" id="analytics">
            <div class="theme-card-heading">
                <span class="theme-icon theme-icon-green">@include('front.partials.home-icon', ['icon' => 'chart'])</span>
                <div><h2>{{ __('Analytics that drive growth.') }}</h2><p>{{ __('Track performance, understand your audience,') }}<br class="theme-desktop-break"> {{ __('and make better decisions.') }}</p></div>
                <a href="{{ route('register') }}" class="theme-learn">{{ __('Learn more') }} <span>→</span></a>
            </div>
            <img src="{{ asset('assets/images/home-theme/analytics.webp') }}" width="420" height="226" alt="{{ __('Analytics showing 125K followers, 8.4 percent engagement and an audience growth chart') }}" loading="lazy">
        </article>
    </section>
    @show

>>>>>>> homepage-option-one-redesign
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
<<<<<<< HEAD
            <a href="{{ route('solutions.agencies') }}" class="theme-learn">{{ __('Socialeaz for agencies') }} <span>→</span></a>
=======
            <a href="{{ route('register') }}" class="theme-learn">{{ __('Learn more') }} <span>→</span></a>
            @show
>>>>>>> homepage-option-one-redesign
        </div>
        <img src="{{ asset('assets/images/home-theme/approvals.webp') }}" width="516" height="155" alt="{{ __('Team workspace showing content approvals and review requests') }}" loading="lazy">
    </section>

    @include('front.pages.sections.billing-workflow-pricing')

<<<<<<< HEAD
    <section class="feature-faq home-growth-faq" aria-labelledby="home-faq-title">
        <div class="feature-section-heading"><p class="theme-eyebrow">{{ __('QUESTIONS') }}</p><h2 id="home-faq-title">{{ __('Your questions, answered.') }}</h2></div>
        <div>@foreach(config('marketing-faqs.home', []) as $faq)<details @if($loop->first) open @endif><summary>{{ __($faq['question']) }}<span aria-hidden="true">+</span></summary><p>{{ __($faq['answer']) }}</p></details>@endforeach</div>
=======
    @yield('home_faq')

    <section class="theme-testimonials" aria-labelledby="testimonials-title">
        <div class="theme-testimonial-heading">
            <span class="theme-heading-spark">@include('front.partials.home-icon', ['icon' => 'spark'])</span>
            <div><p class="theme-eyebrow">{{ __('WHAT OUR USERS SAY') }}</p><h2 id="testimonials-title">{{ __('Trusted by creators, brands and agencies worldwide.') }}</h2></div>
            <a href="{{ route('about') }}" class="theme-learn">{{ __('View more stories') }} <span>→</span></a>
        </div>
        <div class="theme-testimonial-grid">
            @foreach ([['sarah', 'Sarah Kim', 'Content Creator', 'Socialeaz has completely changed the way we manage our social media. The AI tools save us hours every week!'], ['james', 'James Carter', 'Marketing Agency', 'The best social media tool we’ve used. Super easy to collaborate with our team and the results speak for themselves.'], ['emma', 'Emma Rodriguez', 'Small Business Owner', 'AI Copilot is a game changer! It helps me create better content and grow my audience faster than ever.']] as [$photo, $name, $role, $quote])
                <figure class="theme-testimonial">
                    <img src="{{ asset('assets/images/home-theme/'.$photo.'.png') }}" width="72" height="72" alt="{{ $name }}" loading="lazy">
                    <div><blockquote>“{{ __($quote) }}”</blockquote><figcaption><strong>{{ $name }}</strong><small>{{ __($role) }}</small></figcaption></div>
                    <span class="theme-stars" aria-label="{{ __('5 stars') }}">★★★★★</span>
                </figure>
            @endforeach
        </div>
>>>>>>> homepage-option-one-redesign
    </section>

    <section class="theme-final-cta" id="final-cta">
        <div><h2>{{ __('Ready to grow your business?') }}</h2><p>{{ __('Bring your social media, ads, customers and campaigns together in Socialeaz. Try it free for 14 days.') }}</p></div>
        <div class="theme-actions"><a href="{{ route('register') }}" class="theme-button theme-button-white">{{ __('Start your free trial') }} <span>→</span></a><a href="{{ route('pricing') }}" class="theme-button theme-button-ghost">{{ __('Compare plans') }}</a></div>
    </section>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/pricing.js') }}?v={{ filemtime(public_path('assets/js/pricing.js')) }}" defer></script>
@endpush
