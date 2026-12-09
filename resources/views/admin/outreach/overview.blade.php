@extends('layouts.app')
@section('title', __('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => __('outreach.nav.overview'), 'intro' => __('outreach.intro'), 'action' => [route('admin.outreach.imports.index'), __('outreach.overview.import_cta'), 'bx-import']])

    <section class="out-kpis" aria-label="{{ __('outreach.nav.contacts') }}">
        @foreach(['total' => ['bx-id-card', null], 'new' => ['bx-user-plus', null], 'eligible' => ['bx-check-shield', 'ok'], 'unsubscribed' => ['bx-user-minus', null], 'invalid' => ['bx-error-circle', 'bad'], 'invalid_rows' => ['bx-x-circle', null]] as $k => [$icon, $tone])
            <a class="out-kpi {{ $tone ? 'is-'.$tone : '' }}" href="{{ route('admin.outreach.contacts.index', match ($k) { 'eligible' => ['eligibility' => 'eligible'], 'unsubscribed' => ['status' => 'unsubscribed'], 'invalid' => ['status' => 'bounced'], default => [] }) }}">
                <i class="bx {{ $icon }}" aria-hidden="true"></i><b>{{ number_format($kpis[$k]) }}</b><span>{{ __('outreach.kpis.'.$k) }}</span>
            </a>
        @endforeach
    </section>

    <div class="pen-note out-compliance"><b>{{ __('outreach.overview.compliance_title') }}.</b>
        {{ __('outreach.overview.compliance_body', ['bases' => collect(config('outreach.eligible_bases'))->map(fn ($b) => __('outreach.bases.'.$b))->implode(' / ')]) }}
        @if(config('outreach.sending_enabled')) {{ __('outreach.overview.sending_on', ['rate' => config('outreach.limits.send_rate_per_minute'), 'daily' => number_format(config('outreach.limits.daily_limit'))]) }}@endif
    </div>

    @include('admin.outreach._analytics', ['period' => __('outreach.analytics.all_campaigns')])

    <div class="pen-two">
        <section class="account-card account-section">
            <h2 class="pee-h2"><i class="bx bx-import" aria-hidden="true"></i>{{ __('outreach.overview.recent_imports') }}</h2>
            @forelse($imports as $i)
                <a class="pen-row" href="{{ route('admin.outreach.imports.show', $i) }}">
                    <span><b>{{ $i->file_name }}</b><small>{{ $i->creator?->name }} · {{ $i->created_at->diffForHumans() }}</small></span>
                    <span>@include('admin.outreach._badge', ['kind' => 'import_statuses', 'status' => $i->status]) <small>{{ number_format($i->imported_rows) }} / {{ number_format($i->total_rows) }}</small></span>
                </a>
            @empty
                <div class="pe-empty">{{ __('outreach.overview.no_imports') }}</div>
            @endforelse
        </section>
        <section class="account-card account-section">
            <h2 class="pee-h2"><i class="bx bx-paper-plane" aria-hidden="true"></i>{{ __('outreach.overview.recent_campaigns') }}
                <a class="btn btn-light btn-sm out-h2-action" href="{{ route('admin.outreach.campaigns.create') }}">{{ __('outreach.overview.new_campaign') }}</a></h2>
            @forelse($campaigns as $c)
                <a class="pen-row" href="{{ route('admin.outreach.campaigns.show', $c) }}">
                    <span><b>{{ $c->name }}</b><small>{{ $c->scheduled_at ? $c->scheduled_at->setTimezone($c->timezone)->format('Y-m-d H:i') : $c->created_at->diffForHumans() }}</small></span>
                    <span>@include('admin.outreach._badge', ['kind' => 'campaign_statuses', 'status' => $c->status])</span>
                </a>
            @empty
                <div class="pe-empty">{{ __('outreach.overview.no_campaigns') }}</div>
            @endforelse
        </section>
    </div>

    <section class="account-card account-section">
        <h2 class="pee-h2"><i class="bx bx-time-five" aria-hidden="true"></i>{{ __('outreach.overview.recent_contacts') }}</h2>
        @forelse($recent as $c)
            <a class="pen-row" href="{{ route('admin.outreach.contacts.show', $c) }}">
                <span><b><bdi>{{ $c->name ?: $c->email }}</bdi></b><small><bdi>{{ $c->email }}</bdi>@if($c->location) · {{ $c->location }}@endif</small></span>
                <span>@include('admin.outreach._badge', ['kind' => 'statuses', 'status' => $c->status]) <small>{{ $c->created_at->diffForHumans() }}</small></span>
            </a>
        @empty
            <div class="pe-empty">{{ __('outreach.overview.no_contacts') }}</div>
        @endforelse
    </section>
</div>
@endsection
