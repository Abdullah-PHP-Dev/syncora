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

@section('home_copilot_copy')
    <p>{{ __('home_option_one.copilot_description') }}</p>
    <a href="{{ route('product.ai-assistant') }}" class="theme-button theme-button-primary">{{ __('home_option_one.copilot_cta') }} <span aria-hidden="true">→</span></a>
@endsection

@section('home_feature_strip', '')
@section('home_product_grid', '')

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
