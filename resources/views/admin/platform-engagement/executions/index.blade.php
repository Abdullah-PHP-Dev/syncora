@extends('layouts.app')
@section('title', __('engagement.nav.executions').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.executions'), 'intro' => __('engagement.executions.intro')])
    <section class="account-card">
        <form class="pe-filters" method="GET">
            <select name="status" aria-label="{{ __('engagement.columns.status') }}">
                <option value="">{{ __('engagement.filters.all_status') }}</option>
                @foreach(['pending', 'resolving', 'sending', 'completed', 'failed', 'missed'] as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('engagement.statuses.'.$s) }}</option>@endforeach
            </select>
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
        </form>
        @include('admin.platform-engagement.executions._table', ['executions' => $executions, 'showCampaign' => true])
    </section>
</div>
@endsection
