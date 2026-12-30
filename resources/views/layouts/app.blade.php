<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"
      class="layout-menu-fixed layout-compact">

<head>
    @include('layouts.partials.google-tag-manager')
    @include('layouts.partials.google-analytics')
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=no, minimum-scale=1.0, maximum-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>
        @yield('title', config('app.name', 'Laravel'))
    </title>

    <meta name="description" content="@yield('meta_description', '')" />

    <!-- Favicon -->
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/images/home-theme/favicon-32.png') }}" />
    <link rel="apple-touch-icon" href="{{ asset('assets/images/home-theme/apple-touch-icon.png') }}" />

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />

    <link
            href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap"
            rel="stylesheet"
    />

    @php
        // rtlcss-generated mirrors of the theme's own layout CSS - only for
        // core.css/admin.css, which have zero built-in RTL support (hardcoded
        // left/right values that dir="rtl" alone doesn't flip). socialeaz-
        // admin.css is deliberately EXCLUDED from this swap: it already ships
        // its own hand-written `[dir="rtl"] .admin-sidebar {...}` overrides
        // (search that file for "RTL") that activate correctly the moment
        // <html dir="rtl"> is set below - running rtlcss over the whole file
        // double-flipped those already-correct overrides back to their wrong
        // LTR values (that selector has higher specificity than the base
        // rule, so the double-flipped version always won), which is what
        // pinned the sidebar to the left and broke the layout width in RTL.
        // Regenerate the two that ARE swapped with
        // `npm run build:rtl` if the LTR originals ever change. demo.css
        // isn't included here - it's generic widget/demo-page styling, not
        // layout chrome.
        $isRtl = LaravelLocalization::getCurrentLocaleDirection() === 'rtl';
    @endphp
    <!-- Iconify Icons -->
    <link rel="stylesheet" href="{{ asset('assets/vendor/fonts/iconify-icons.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/select2.css') }}" />
    <!-- Core CSS -->
    <link rel="stylesheet" href="{{ asset($isRtl ? 'assets/vendor/css/core-rtl.css' : 'assets/vendor/css/core.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/demo.css') }}" />
    <link rel="stylesheet" href="{{ asset($isRtl ? 'assets/css/admin-rtl.css' : 'assets/css/admin.css') }}" />
    <link
            rel="stylesheet"
            href="{{ asset('assets/css/socialeaz-admin.css') }}?v={{ @filemtime(public_path('assets/css/socialeaz-admin.css')) }}"
    />
    <!-- Vendor CSS -->
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.css') }}" />
    <link rel="stylesheet" href="{{ asset('assets/vendor/libs/apex-charts/apex-charts.css') }}" />
    <link  rel="stylesheet"  href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" >
    <!-- Helpers -->
    <script src="{{ asset('assets/vendor/js/helpers.js') }}"></script>

    <!-- Config -->
    <script src="{{ asset('assets/js/config.js') }}"></script>

    @stack('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/dashboard-theme.css') }}?v={{ filemtime(public_path('assets/css/dashboard-theme.css')) }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/overview-sidebar.css') }}?v={{ filemtime(public_path('assets/css/overview-sidebar.css')) }}" />
    <link rel="stylesheet" href="{{ asset('assets/css/brand-theme.css') }}?v={{ filemtime(public_path('assets/css/brand-theme.css')) }}" />
    @include('layouts.partials.app-dialog')
</head>

<body class="socialeaz-app">
    @include('layouts.partials.google-tag-manager-noscript')

<div class="layout-wrapper layout-content-navbar">
    <div class="layout-container">

        <!-- SIDEBAR -->
        @include('layouts.partials.overview-sidebar')

        <!-- MAIN CONTENT -->
        <div class="layout-page">

            <!-- Navbar placeholder (optional) -->
            @include('layouts.partials.navbar')

            <!-- Content -->
            <div class="content-wrapper">
                <div id="app"class="container-xxl flex-grow-1 container-p-y">

                    @include('team.feedback')
                    @if($workspaceMember = request()->attributes->get('workspace_member'))
                        <div class="alert alert-info d-flex align-items-center justify-content-between gap-3">
                            <span>{{ __('seller_team.working_in', ['name' => $workspaceMember->workspace_name]) }}</span>
                            <a class="btn btn-sm btn-outline-primary" href="{{ route('seller-workspaces.index') }}">{{ __('seller_team.workspaces') }}</a>
                        </div>
                    @endif
                    @php
                        $verifyPerson = request()->attributes->get('workspace_actor') ?? auth()->user();
                    @endphp
                    @if($verifyPerson && method_exists($verifyPerson, 'shouldVerifyEmail') && $verifyPerson->shouldVerifyEmail())
                        {{-- SEC-01: soft prompt; nothing is blocked while unverified. --}}
                        <div class="alert alert-warning d-flex align-items-center justify-content-between gap-3 flex-wrap" role="status">
                            <span>{{ __('notifications.ui.verify_banner') }}</span>
                            <form method="POST" action="{{ route('admin.notifications.verification') }}" class="m-0">@csrf
                                <button type="submit" class="btn btn-sm btn-warning">{{ __('notifications.ui.verify_resend') }}</button>
                            </form>
                        </div>
                    @endif
                    @yield('content')

                </div>
                @include('layouts.partials.footer')

            </div>

        </div>
    </div>
</div>
<!-- Core JS -->
<div class="layout-overlay layout-menu-toggle"></div>
<script src="{{ asset('assets/vendor/libs/jquery/jquery.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/popper/popper.js') }}"></script>
<script src="{{ asset('assets/vendor/js/bootstrap.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js') }}"></script>
<script src="{{ asset('assets/vendor/js/menu.js') }}"></script>
<script src="{{ asset('assets/js/plugins/sweet-alert.js') }}"></script>
<script src="{{ asset('assets/js/plugins/select2.js') }}"></script>
<script src="{{ asset('assets/js/plugins/select2.min.js') }}"></script>
<!-- Vendors JS -->
<script src="{{ asset('assets/vendor/libs/apex-charts/apexcharts.js') }}"></script>


<script>
    document.addEventListener('DOMContentLoaded', function () {

        const navbar = document.getElementById('layout-navbar');

        if (!navbar) {
            return;
        }

        function handleNavbarScroll() {
            if (window.scrollY > 5) {
                navbar.classList.add('is-scrolled');
            } else {
                navbar.classList.remove('is-scrolled');
            }
        }

        handleNavbarScroll();

        window.addEventListener('scroll', handleNavbarScroll, {
            passive: true
        });

    });
</script>
<!-- Main JS -->
<script src="{{ asset('assets/js/dashboard-sidebar.js') }}?v={{ filemtime(public_path('assets/js/dashboard-sidebar.js')) }}"></script>
<script src="{{ asset('assets/js/main.js') }}?v={{ filemtime(public_path('assets/js/main.js')) }}"></script>
{{-- Reverb (WebSocket) client settings, read at runtime by
     resources/js/bootstrap.js from THIS server's .env - not baked into
     the committed public/build at build time (which pointed every
     environment's browsers at the building machine's localhost:8080).
     The app key is public by design; the secret never leaves the server. --}}
@php
    $reverbClientConfig = [
        'key'    => config('broadcasting.connections.reverb.key'),
        'host'   => config('broadcasting.connections.reverb.options.host'),
        'port'   => (int) config('broadcasting.connections.reverb.options.port'),
        'scheme' => config('broadcasting.connections.reverb.options.scheme'),
    ];
@endphp
<script>window.reverbConfig = @json($reverbClientConfig);</script>
@vite(['resources/css/app.css', 'resources/js/app.js'])

{{-- Snap Creative Kit Web - "Share to Snapchat" button used by the Quick
     Post composer (see PostsDashboard.vue / dashboard.blade.php's calendar
     quick-post modal). Snapchat has no public API for automated organic
     posting (only Ads, and a read-only Public Profile API - verified
     against developers.snap.com), so this is the legitimate mechanism:
     a user-triggered client-side share, not a server-side auto-publish
     like the other platforms. Loaded globally, async, so it's a no-op on
     every page that doesn't use it. Official integration doc:
     https://developers.snap.com/snap-kit/creative-kit/web --}}
<script>
    (function (d, s, id) {
        var js, sjs = d.getElementsByTagName(s)[0];
        if (d.getElementById(id)) return;
        js = d.createElement(s);
        js.id = id;
        js.src = 'https://sdk.snapkit.com/js/v1/create.js';
        sjs.parentNode.insertBefore(js, sjs);
    })(document, 'script', 'snapkit-creative-kit-sdk');
</script>

@stack('scripts')
@include('layouts.partials.connect-toast')
@include('layouts.partials.welcome-modal')

@include('layouts.partials.cookie-consent')
</body>
</html>
