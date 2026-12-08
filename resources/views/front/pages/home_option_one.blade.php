@extends('front.pages.home_modern')

@section('title', __('Socialeaz — Social media made eaz.') . ' | Option 1')

@php
    $homeBillingRoute = 'home.option-one';
    $homeWorkflowCopy = __('home_option_one.workflow_copy');
    $trial = $plans->firstWhere('is_free', true);
    $trialDays = data_get($trial?->meta, 'trial_days');
@endphp

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/home-option-one.css') }}?v={{ filemtime(public_path('assets/css/home-option-one.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/home-option-showcases.css') }}?v={{ filemtime(public_path('assets/css/home-option-showcases.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/home-option-growth-planning.css') }}?v={{ filemtime(public_path('assets/css/home-option-growth-planning.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/home-option-subscription.css') }}?v={{ filemtime(public_path('assets/css/home-option-subscription.css')) }}">
@endpush

@section('home_hero')
    @include('front.pages.sections.home-option-carousel')
@endsection

@push('scripts')
<script src="{{ asset('assets/js/home-option-carousel.js') }}" defer></script>
@endpush

@section('home_platforms')
    @include('front.pages.sections.home-option-platforms')

    @include('front.pages.sections.home-option-ecosystem')

    @include('front.pages.sections.home-option-showcases')
@endsection

@section('home_growth_planning')
    @include('front.pages.sections.home-option-growth-planning')
@endsection

@section('home_simple_billing')
    @include('front.pages.sections.home-option-subscription')
@endsection

@section('home_copilot_label', __('AI COPILOT'))

@section('home_copilot_note')
    <span class="theme-copilot-note" aria-hidden="true">{{ __('Create amazing') }}<br>{{ __('content in seconds') }} <span>⤵</span></span>
@endsection

@section('home_copilot_copy')
    <p>{{ __('home_option_one.copilot_description') }}</p>
    <a href="{{ route('product.ai-assistant') }}" class="theme-button theme-button-primary">{{ __('home_option_one.copilot_cta') }} <span aria-hidden="true">→</span></a>
@endsection

@section('home_collaboration_copy')
    <div class="theme-card-heading">
        <span class="theme-icon theme-icon-blue">@include('front.partials.home-icon', ['icon' => 'team'])</span>
        <div>
            <h2 id="collaboration-title">{{ __('home_option_one.agencies') }}</h2>
            <p>{{ __('home_option_one.agencies_detail') }}</p>
        </div>
    </div>
    <ul class="theme-check-list">
        @foreach (__('home_option_one.agencies_features') as $feature)
            <li>{{ $feature }}</li>
        @endforeach
    </ul>
    <a class="theme-learn" href="{{ route('solutions.agencies') }}">{{ __('home_option_one.agencies_cta') }} <span aria-hidden="true">→</span></a>
@endsection

@section('home_faq')
    @include('front.pages.sections.home-option-faq')
@endsection

@section('home_testimonials')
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
    </section>
@endsection

@section('home_final_cta')
    <section class="theme-final-cta" id="final-cta">
        <div><h2>{{ __('Ready to grow your social media?') }}</h2><p>{{ __('Join thousands of creators, teams and agencies using Socialeaz to create, plan, publish and grow — all with AI.') }}</p></div>
        <div class="theme-actions"><a href="{{ route('register') }}" class="theme-button theme-button-white">{{ __('Start for free') }} <span>→</span></a><a target="_blank" rel="noopener" href="https://www.youtube.com/watch?v=sZ7QQ071v8Q" class="theme-button theme-button-ghost">@include('front.partials.home-icon', ['icon' => 'play']) {{ __('Watch demo') }}</a></div>
    </section>
@endsection
