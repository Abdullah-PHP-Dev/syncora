@extends('layouts.app')
@section('title', $subscriber->name ?: __('Subscriber'))
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/workspace-overview.css') }}?v={{ filemtime(public_path('assets/css/workspace-overview.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/subscribers.css') }}?v={{ filemtime(public_path('assets/css/subscribers.css')) }}">
@endpush
@section('content')
    <subscriber-profile
        endpoint="{{ route('subscribers.profile', $subscriber) }}"
        activity-endpoint="{{ route('subscribers.activity', $subscriber) }}"
        history-endpoint="{{ route('subscribers.history', $subscriber) }}"
        changes-endpoint="{{ route('subscribers.changes', $subscriber) }}"
        code-url="{{ route('subscribers.subscription.code', $subscriber) }}"
        save-url="{{ route('subscribers.subscription.update', $subscriber) }}"
        back-url="{{ route('subscribers.index') }}"
        locale="{{ app()->getLocale() }}"></subscriber-profile>
@endsection
