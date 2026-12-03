@extends('layouts.app')
@section('title', __('engagement.executions.run').' #'.$execution->id.' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.executions.run').' · '.($execution->campaign?->name ?? '—')])

    @include('admin.platform-engagement._analytics')

    <section class="account-card account-section">
        <dl class="pen-kv">
            <dt>{{ __('engagement.columns.status') }}</dt><dd>@include('admin.platform-engagement._status', ['status' => $execution->status])@if($execution->error) <small class="text-danger">{{ $execution->error }}</small>@endif</dd>
            <dt>{{ __('engagement.columns.campaign') }}</dt><dd>@if($execution->campaign)<a href="{{ route('admin.platform-engagement.campaigns.show', $execution->campaign) }}">{{ $execution->campaign->name }}</a>@else — @endif</dd>
            <dt>{{ __('engagement.executions.trigger') }}</dt><dd>{{ __('engagement.triggers.'.$execution->trigger) }}@if($execution->starter) · {{ $execution->starter->name }}@endif</dd>
            <dt>{{ __('engagement.executions.for') }}</dt><dd>{{ $execution->scheduled_for?->setTimezone($execution->campaign?->timezone ?? config('app.timezone'))->format('Y-m-d H:i') }} ({{ $execution->campaign?->timezone }})</dd>
            <dt>{{ __('engagement.dry_run.run_key') }}</dt><dd><code>{{ $execution->run_key }}</code></dd>
            <dt>{{ __('engagement.executions.finished') }}</dt><dd>{{ $execution->finished_at?->diffForHumans() ?? '—' }}</dd>
        </dl>
        <p class="pee-hint">{{ __('engagement.executions.sent_meaning') }}</p>
    </section>

    @if($reasons->isNotEmpty())
        <section class="account-card account-section">
            <h2 class="pee-h2">{{ __('engagement.executions.reasons') }}</h2>
            <div class="pen-actions">
                @foreach($reasons as $reason => $n)<a class="pe-badge default" href="?reason={{ $reason }}">{{ __('engagement.reasons.'.$reason) }}: {{ number_format($n) }}</a>@endforeach
            </div>
        </section>
    @endif

    <section class="account-card">
        <form class="pe-filters" method="GET">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('engagement.filters.email') }}" dir="ltr">
            <select name="status"><option value="">{{ __('engagement.filters.all_status') }}</option>
                @foreach(['queued', 'sending', 'sent', 'failed', 'skipped'] as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('engagement.statuses.'.$s) }}</option>@endforeach</select>
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
            @if(array_filter($filters))<a class="btn btn-light btn-sm" href="{{ route('admin.platform-engagement.executions.show', $execution) }}">{{ __('platform_emails.filters.clear') }}</a>@endif
        </form>
        @if($deliveries->isEmpty())<div class="pe-empty">{{ __('engagement.executions.no_deliveries') }}</div>@else
        <div class="table-responsive"><table class="pe-table">
            <thead><tr><th>{{ __('engagement.columns.recipient') }}</th><th>{{ __('engagement.columns.language') }}</th><th>{{ __('engagement.columns.status') }}</th><th>{{ __('engagement.columns.events') }}</th><th>{{ __('engagement.columns.reason') }}</th><th>{{ __('engagement.columns.when') }}</th></tr></thead>
            <tbody>
            @foreach($deliveries as $d)
                <tr><td dir="ltr">{{ $d->email }}</td><td>{{ strtoupper($d->locale ?? '') }}</td>
                    <td>@include('admin.platform-engagement._status', ['status' => $d->status])</td>
                    <td><span class="pen-tags">@foreach(['delivered_at' => 'ok', 'opened_at' => 'ok', 'clicked_at' => 'ok', 'bounced_at' => 'bad', 'complained_at' => 'bad', 'unsubscribed_at' => ''] as $col => $tone)@if($d->{$col})<span class="pen-tag {{ $tone }}" title="{{ $d->{$col}->toDayDateTimeString() }}">{{ __('engagement.analytics.'.str_replace('_at', '', $col)) }}</span>@endif @endforeach</span></td>
                    <td>{{ $d->reason ? __('engagement.reasons.'.$d->reason) : '' }}@if($d->error)<small title="{{ $d->error }}">{{ \Illuminate\Support\Str::limit($d->error, 80) }}</small>@endif</td>
                    <td>{{ ($d->sent_at ?? $d->failed_at ?? $d->scheduled_for)?->diffForHumans() }}<small>{{ __('engagement.executions.attempts', ['n' => $d->attempts]) }}</small></td></tr>
            @endforeach
            </tbody></table></div>
        <div class="pe-pages">{{ $deliveries->links() }}</div>
        @endif
    </section>
</div>
@endsection
