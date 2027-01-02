@extends('layouts.app')

@section('title', __('growth.ui.title'))

@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/growth-report.css') }}?v={{ filemtime(public_path('assets/css/growth-report.css')) }}">
@endpush

@section('content')
    {{-- v-pre: the page's own Vue root leaves this alone; growth.js mounts here afterwards. --}}
    <div v-pre><div id="growth-report" data-props="{{ json_encode($props, JSON_INVALID_UTF8_SUBSTITUTE) }}"></div></div>
    <noscript><p>{{ __('growth.ui.title') }} - <a href="{{ route('admin.connections.index') }}">{{ __('growth.ui.cta.connect') }}</a></p></noscript>
@endsection

@push('scripts')
    @vite(['resources/js/growth.js'])
@endpush
