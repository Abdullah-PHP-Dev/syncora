<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() == 'ar' ? 'rtl' : 'ltr' }}">
<head>
    @include('layouts.partials.google-tag-manager')
    @include('layouts.partials.google-analytics')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ config('app.name') }}</title>
    <link rel="icon" type="image/x-icon" href="{{ asset('assets/img/favicon/favicon.ico') }}">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('assets/img/favicon/favicon.ico') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/img/logo/logo.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('assets/img/logo/socialeaz-logo-128.png') }}">
    <meta name="description" content="Socialeaz is an all-in-one SaaS marketplace platform for managing ads, CRM, services, and marketplace operations in one powerful system.">
    <meta property="og:title" content="{{ config('app.name') }}">
    <meta property="og:description" content="Socialeaz is an all-in-one SaaS marketplace platform for managing ads, CRM, services, and marketplace operations in one powerful system.">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('assets/img/logo/socialeaz-logo-512.png') }}">

    <!-- Bootstrap 5.3 CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.5/gsap.min.js"></script>
    {{--@vite(['resources/js/app.js'])--}}

    <style>

        .py-6 {
            padding-top: 5rem;
            padding-bottom: 5rem;
        }

        .text-white-75 {
            color: rgba(255,255,255,0.75);
        }

        .hover-lift {
            transition: 0.2s ease;
        }

        .hover-lift:hover {
            transform: translateY(-5px);
        }

        .shape {
            position: absolute;
            border-radius: 50%;
            opacity: 0.15;
            filter: blur(40px);
        }

        .shape-1 {
            width: 300px;
            height: 300px;
            background: white;
            top: -80px;
            left: -80px;
            animation: float1 6s ease-in-out infinite;
        }

        .shape-2 {
            width: 250px;
            height: 250px;
            background: #ffffff;
            bottom: -80px;
            right: -80px;
            animation: float2 8s ease-in-out infinite;
        }

        @keyframes float1 {
            0%,100% { transform: translateY(0); }
            50% { transform: translateY(30px); }
        }

        @keyframes float2 {
            0%,100% { transform: translateY(0); }
            50% { transform: translateY(-25px); }
        }
    </style>
    @include('layouts.partials.app-dialog')
</head>

<body>
    @include('layouts.partials.google-tag-manager-noscript')

@include('partials.navbar')

<main>
    @yield('content')
</main>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>

<script>
    AOS.init({
        duration: 800,
        once: true
    });
</script>


@include('layouts.partials.cookie-consent')
<script src="{{ asset('assets/js/marketing-tracking.js') }}?v={{ filemtime(public_path('assets/js/marketing-tracking.js')) }}" defer></script>
</body>
</html>