@extends('layouts.app')
@section('title', __('admin.dashboard'))
@section('content')
    <admin-subscriptions-dashboard
        endpoint="{{ route('admin.dashboard.data') }}"
        chart-endpoint="{{ route('admin.dashboard.chart') }}"
        subscribers-endpoint="{{ route('admin.dashboard.subscribers') }}"
        locale="{{ app()->getLocale() }}"></admin-subscriptions-dashboard>
@endsection
