{{-- Google Tag Manager (head). Same gate as google-analytics: production host only.
     Pair with google-tag-manager-noscript right after <body>. --}}
@include('layouts.partials.consent-mode')
@php($gtmId = trim((string) config('seo.google_tag_manager_id')))
@if($gtmId && preg_match('/^GTM-[A-Z0-9]+$/', $gtmId) && app(\App\Support\Seo\MarketingSeo::class)->isProductionHost(request()->getHost()))
<!-- Google Tag Manager -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','{{ $gtmId }}');</script>
<!-- End Google Tag Manager -->
@endif
