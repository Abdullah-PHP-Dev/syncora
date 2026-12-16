@extends('layouts.app')
@section('title', __('Subscribers'))
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/subscribers.css') }}?v={{ filemtime(public_path('assets/css/subscribers.css')) }}">
@endpush
@section('content')
    <subscribers-app
        endpoint="{{ route('subscribers.data') }}"
        panel-endpoint="{{ route('subscribers.panel', ['subscriber' => '__ID__']) }}"
        locale="{{ app()->getLocale() }}"></subscribers-app>
@endsection
