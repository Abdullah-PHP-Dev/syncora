@extends('layouts.app')
@section('title', $subscriber->name ?: __('Subscriber'))
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/subscribers.css') }}?v={{ filemtime(public_path('assets/css/subscribers.css')) }}">
@endpush
@section('content')
<div class="sb-page" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    @include('team.partials.subscriber-detail')
</div>
@endsection
