@extends('layouts.app')
@section('title', __('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.overview'), 'intro' => __('engagement.intro')])

    <div class="pe-create-bar">
        <a class="btn btn-primary" href="{{ route('admin.platform-engagement.campaigns.create') }}"><i class="bx bx-plus" aria-hidden="true"></i> {{ __('engagement.campaigns.new') }}</a>
    </div>

    <div class="pe-stats pen-stats">
        @foreach($stats as $label => $value)
            <div class="account-card pe-stat"><b>{{ number_format($value) }}</b><span>{{ __('engagement.overview.'.$label) }}</span></div>
        @endforeach
        <div class="account-card pe-stat pen-na" title="{{ __('engagement.overview.delivered_hint') }}"><b>—</b><span>{{ __('engagement.overview.delivered') }}</span></div>
    </div>
    <p class="pee-hint">{{ __('engagement.overview.sent_hint', ['mailer' => $mailer]) }}</p>

    <div class="pen-two">
        <section class="account-card account-section">
            <h2 class="pee-h2">{{ __('engagement.overview.upcoming') }}</h2>
            @forelse($upcoming as $c)
                <a class="pen-row" href="{{ route('admin.platform-engagement.campaigns.show', $c) }}">
                    <span><b>{{ $c->name }}</b><small>{{ $c->category?->name() }} · {{ $schedule->describe($c->schedule ?? [], app()->getLocale()) }}</small></span>
                    <time>{{ $schedule->occurrenceFor($c, $c->next_run_at)->locale(app()->getLocale())->translatedFormat('D j M, H:i') }} <small>{{ $c->timezone }}</small></time>
                </a>
            @empty
                <div class="pe-empty">{{ __('engagement.overview.no_upcoming') }}</div>
            @endforelse
        </section>
        <section class="account-card account-section">
            <h2 class="pee-h2">{{ __('engagement.overview.recent') }}</h2>
            @forelse($recent as $e)
                <a class="pen-row" href="{{ route('admin.platform-engagement.executions.show', $e) }}">
                    <span><b>{{ $e->campaign?->name ?? '—' }}</b><small>{{ __('engagement.triggers.'.$e->trigger) }} · {{ $e->created_at->diffForHumans() }}</small></span>
                    <span>@include('admin.platform-engagement._status', ['status' => $e->status]) <small>{{ __('engagement.executions.sent_of', ['sent' => $e->sent, 'total' => $e->recipients]) }}</small></span>
                </a>
            @empty
                <div class="pe-empty">{{ __('engagement.overview.no_runs') }}</div>
            @endforelse
        </section>
    </div>
</div>
@endsection
