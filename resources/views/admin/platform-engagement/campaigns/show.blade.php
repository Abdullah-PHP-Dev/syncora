@extends('layouts.app')
@section('title', $campaign->name.' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => $campaign->name, 'intro' => $campaign->description])

    @if($readiness && in_array($campaign->status, ['draft', 'paused', 'active']))
        <div class="pen-warn"><b>{{ __('engagement.campaigns.not_ready') }}</b>@foreach($readiness as $problem)<div>• {{ $problem }}</div>@endforeach</div>
    @endif

    <section class="account-card account-section">
        <div class="pee-section-head">
            <h2>@include('admin.platform-engagement._status', ['status' => $campaign->status]) {{ $campaign->category?->name() }}</h2>
            <div class="pen-actions">
                @if($campaign->isEditable())<a class="btn btn-light btn-sm" href="{{ route('admin.platform-engagement.campaigns.edit', $campaign) }}">{{ __('engagement.actions.edit') }}</a>@endif
                <a class="btn btn-light btn-sm" href="{{ route('admin.platform-engagement.campaigns.dry-run', $campaign) }}">{{ __('engagement.actions.dry_run') }}</a>
                <form method="POST" action="{{ route('admin.platform-engagement.campaigns.duplicate', $campaign) }}">@csrf<button class="btn btn-light btn-sm">{{ __('engagement.actions.duplicate') }}</button></form>
                @if(in_array($campaign->status, ['draft', 'paused']))
                    <form method="POST" action="{{ route('admin.platform-engagement.campaigns.activate', $campaign) }}" data-confirm="{{ __('engagement.confirm.activate') }}">@csrf
                        <button class="btn btn-primary btn-sm" @disabled($readiness)>{{ $campaign->status === 'paused' ? __('engagement.actions.resume') : __('engagement.actions.activate') }}</button></form>
                @endif
                @if($campaign->status === 'active')
                    <form method="POST" action="{{ route('admin.platform-engagement.campaigns.pause', $campaign) }}">@csrf<button class="btn btn-outline-primary btn-sm">{{ __('engagement.actions.pause') }}</button></form>
                    <a class="btn btn-primary btn-sm" href="{{ route('admin.platform-engagement.campaigns.dry-run', $campaign) }}#run-now">{{ __('engagement.actions.run_now') }}</a>
                @endif
                @if(in_array($campaign->status, ['active', 'paused', 'completed']))
                    <form method="POST" action="{{ route('admin.platform-engagement.campaigns.archive', $campaign) }}" data-confirm="{{ __('engagement.confirm.archive') }}" data-confirm-danger>@csrf<button class="btn btn-light btn-sm">{{ __('engagement.actions.archive') }}</button></form>
                @endif
                @if($campaign->status === 'draft')
                    <form method="POST" action="{{ route('admin.platform-engagement.campaigns.destroy', $campaign) }}" data-confirm="{{ __('engagement.confirm.delete') }}" data-confirm-danger>@csrf @method('DELETE')<button class="btn btn-light btn-sm text-danger">{{ __('engagement.actions.delete') }}</button></form>
                @endif
            </div>
        </div>

        <dl class="pen-kv">
            <dt>{{ __('engagement.columns.schedule') }}</dt><dd>{{ $schedule->describe($campaign->schedule ?? [], app()->getLocale()) }} · {{ $campaign->timezone }} · {{ __('engagement.send_modes.'.$campaign->send_mode) }}</dd>
            <dt>{{ __('engagement.form.report_period') }}</dt><dd>{{ __('engagement.report_periods.'.\App\Services\PlatformEngagement\Reports\ReportPeriod::resolveType($campaign)) }}@if($campaign->skip_without_data) · {{ __('engagement.form.skips_when', ['figures' => collect($campaign->skip_without_data)->map(fn ($f) => __('engagement.variables.'.$f))->implode(', ')]) }}@endif</dd>
            <dt>{{ __('engagement.form.steps.audience') }}</dt><dd>{{ __('engagement.recipient_modes.'.$campaign->recipient_mode) }} · {{ __('engagement.audience.plans.'.($campaign->audience['plan'] ?? 'all')) }}
                @if(!empty($campaign->audience['active_within_days'])) · {{ __('engagement.audience.active_within', ['days' => $campaign->audience['active_within_days']]) }}@endif
                @if(!empty($campaign->audience['inactive_for_days'])) · {{ __('engagement.audience.inactive_for', ['days' => $campaign->audience['inactive_for_days']]) }}@endif
                @if(!empty($campaign->audience['segment_id'])) · {{ __('engagement.form.segment') }}: {{ \App\Models\PlatformEngagement\EngagementSegment::find($campaign->audience['segment_id'])?->name ?? __('engagement.segments.deleted') }}@endif</dd>
            <dt>{{ __('engagement.form.template') }}</dt><dd>
                @if($campaign->template)<a href="{{ route('admin.platform-engagement.templates.edit', ['template' => $campaign->template, 'locale' => $campaign->default_locale]) }}">{{ $campaign->template->name }}</a>
                    · @foreach(config('engagement.locales') as $l)<span class="pe-badge {{ $campaign->template->content($l)?->content ? 'on' : 'off' }}">{{ strtoupper($l) }}</span> @endforeach
                @else — @endif</dd>
            <dt>{{ __('engagement.form.default_locale') }}</dt><dd>{{ __('platform_emails.languages.'.$campaign->default_locale) }}</dd>
            <dt>{{ __('engagement.form.catch_up') }}</dt><dd>{{ trans_choice('engagement.hours', $campaign->catch_up_hours, ['n' => $campaign->catch_up_hours]) }}</dd>
            <dt>{{ __('engagement.form.sender_email') }}</dt><dd>{{ $campaign->sender_name ?: '—' }} &lt;{{ $campaign->sender_email ?: __('engagement.form.default_sender') }}&gt;</dd>
            @if($campaign->starts_at || $campaign->ends_at)
                <dt>{{ __('engagement.form.dates') }}</dt><dd>{{ $campaign->starts_at?->setTimezone($campaign->timezone)->format('Y-m-d H:i') ?? '…' }} → {{ $campaign->ends_at?->setTimezone($campaign->timezone)->format('Y-m-d H:i') ?? '…' }}</dd>
            @endif
            <dt>{{ __('engagement.form.next_runs') }}</dt><dd>
                @forelse($upcoming as $o)<div>{{ $o->locale(app()->getLocale())->translatedFormat('D j M Y, H:i') }}</div>@empty — @endforelse
                @if($campaign->status !== 'active' && $upcoming)<small class="pee-hint">{{ __('engagement.campaigns.not_active_hint') }}</small>@endif</dd>
        </dl>
    </section>

    @include('admin.platform-engagement._analytics')

    <section class="account-card account-section">
        <h2 class="pee-h2"><i class="bx bx-send" aria-hidden="true"></i>{{ __('engagement.actions.send_test') }}</h2>
        <form method="POST" action="{{ route('admin.platform-engagement.campaigns.test', $campaign) }}" class="pen-inline">@csrf
            <input class="form-control" type="email" name="email" required value="{{ auth()->user()->email }}" dir="ltr">
            <select class="form-select" name="locale">@foreach(config('engagement.locales') as $l)<option value="{{ $l }}">{{ __('platform_emails.languages.'.$l) }}</option>@endforeach</select>
            <button class="btn btn-outline-primary" type="submit">{{ __('engagement.actions.send_test') }}</button>
        </form>
        <p class="pee-hint">{{ __('engagement.campaigns.test_hint') }}</p>
    </section>

    <section class="account-card">
        <div class="account-section pb-0"><h2 class="pee-h2"><i class="bx bx-history" aria-hidden="true"></i>{{ __('engagement.nav.executions') }}</h2></div>
        @include('admin.platform-engagement.executions._table', ['executions' => $executions, 'showCampaign' => false])
    </section>
</div>
@endsection
