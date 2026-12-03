@extends('layouts.app')
@section('title', __('engagement.nav.campaigns').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.campaigns'), 'action' => [route('admin.platform-engagement.campaigns.create'), __('engagement.campaigns.new')]])


    <section class="account-card">
        <form class="pe-filters" method="GET">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('engagement.filters.search') }}" aria-label="{{ __('engagement.filters.search') }}">
            <select name="status" aria-label="{{ __('engagement.columns.status') }}">
                <option value="">{{ __('engagement.filters.all_status') }}</option>
                @foreach(\App\Models\PlatformEngagement\EngagementCampaign::STATUSES as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('engagement.statuses.'.$s) }}</option>@endforeach
            </select>
            <select name="category" aria-label="{{ __('engagement.columns.category') }}">
                <option value="">{{ __('engagement.filters.all_categories') }}</option>
                @foreach($categories as $c)<option value="{{ $c->id }}" @selected((int) ($filters['category'] ?? 0) === $c->id)>{{ $c->name() }}</option>@endforeach
            </select>
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
            @if(array_filter($filters))<a class="btn btn-light btn-sm" href="{{ route('admin.platform-engagement.campaigns.index') }}">{{ __('platform_emails.filters.clear') }}</a>@endif
        </form>

        @if($campaigns->isEmpty())
            <div class="pe-empty">{{ __('engagement.campaigns.empty') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table">
            <thead><tr>
                <th>{{ __('engagement.columns.name') }}</th><th>{{ __('engagement.columns.category') }}</th><th>{{ __('engagement.columns.audience') }}</th>
                <th>{{ __('engagement.columns.schedule') }}</th><th>{{ __('engagement.columns.last_run') }}</th><th>{{ __('engagement.columns.next_run') }}</th><th>{{ __('engagement.columns.status') }}</th><th></th>
            </tr></thead>
            <tbody>
            @foreach($campaigns as $c)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.platform-engagement.campaigns.show', $c) }}">{{ $c->name }}</a>
                        @if(\App\Services\PlatformEngagement\LifecycleTriggers::isTriggered($c) || $c->ai_recommendation)<span class="pen-chips">
                            @if(\App\Services\PlatformEngagement\LifecycleTriggers::isTriggered($c))<span class="pen-chip"><i class="bx bx-revision" aria-hidden="true"></i>{{ __('engagement.lifecycle_triggers.chip_'.$c->trigger['type'], $c->trigger) }}</span>@endif
                            @if($c->ai_recommendation)<span class="pen-chip ai"><i class="bx bx-bot" aria-hidden="true"></i>AI</span>@endif
                        </span>@endif</td>
                    <td>{{ $c->category?->name() }}</td>
                    <td>{{ __('engagement.audience.plans.'.($c->audience['plan'] ?? 'all')) }}<small>{{ __('engagement.recipient_modes.'.$c->recipient_mode) }}</small></td>
                    <td>{{ $schedule->describe($c->schedule ?? [], app()->getLocale()) }}<small>{{ $c->timezone }}</small></td>
                    <td>
                        @if($run = $last[$c->id] ?? null)
                            {{ $run->created_at->diffForHumans() }}<small>{{ __('engagement.statuses.'.$run->status) }} · {{ __('engagement.executions.sent_of', ['sent' => $run->sent, 'total' => $run->recipients]) }}</small>
                        @else<small>{{ __('engagement.never') }}</small>@endif
                    </td>
                    <td>{{ $c->status === 'active' && $c->next_run_at ? $schedule->occurrenceFor($c, $c->next_run_at)->locale(app()->getLocale())->translatedFormat('D j M, H:i') : '—' }}</td>
                    <td>@include('admin.platform-engagement._status', ['status' => $c->status])</td>
                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.platform-engagement.campaigns.show', $c) }}">{{ __('engagement.actions.open') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="pe-pages">{{ $campaigns->links() }}</div>
        @endif
    </section>
</div>
@endsection
