{{-- One-time welcome after registration (App\Services\Onboarding\WelcomeExperience). Nothing is loaded for anyone else.
     Preview on a local machine only: add ?welcome=preview to any app page. --}}
@php
    // The real person, not the workspace account the page may be running as.
    $welcome = app(\App\Services\Onboarding\WelcomeExperience::class)->pending(
        request()->attributes->get('workspace_actor') ?? auth()->user(),
        app()->isLocal() && request()->query('welcome') === 'preview',
    );
@endphp
@if ($welcome)
    <link rel="stylesheet" href="{{ asset('assets/css/welcome-modal.css') }}?v={{ filemtime(public_path('assets/css/welcome-modal.css')) }}" />
    <div id="welcome-modal" data-props="{{ json_encode($welcome) }}"></div>
    @vite(['resources/js/welcome.js'])
@endif
