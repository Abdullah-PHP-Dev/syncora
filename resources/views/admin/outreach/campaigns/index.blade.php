@extends('layouts.app')
@section('title', __('outreach.nav.campaigns').' · '.__('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => __('outreach.campaigns.title'), 'action' => auth()->user()->can('outreach.campaigns') ? [route('admin.outreach.campaigns.create'), __('outreach.campaigns.new')] : null])

    <section class="account-card">
        <form class="pe-filters" method="GET">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('outreach.campaigns.search') }}" aria-label="{{ __('outreach.campaigns.search') }}">
            <select name="status" aria-label="{{ __('outreach.columns.status') }}">
                <option value="">{{ __('outreach.campaigns.all_statuses') }}</option>
                @foreach(\App\Models\Outreach\OutreachCampaign::STATUSES as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('outreach.campaign_statuses.'.$s) }}</option>@endforeach
            </select>
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
            @if($filters)<a class="btn btn-light btn-sm" href="{{ route('admin.outreach.campaigns.index') }}">{{ __('platform_emails.filters.clear') }}</a>@endif
        </form>

        @if($campaigns->isEmpty())
            <div class="pe-empty">{{ __('outreach.campaigns.empty') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table">
            <thead><tr>
                <th>{{ __('outreach.columns.campaign') }}</th><th>{{ __('outreach.columns.template') }}</th><th>{{ __('outreach.columns.scheduled') }}</th>
                <th>{{ __('outreach.columns.recipients') }}</th><th>{{ __('outreach.columns.sent') }}</th><th>{{ __('outreach.columns.status') }}</th><th></th>
            </tr></thead>
            <tbody>
            @foreach($campaigns as $c)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.outreach.campaigns.show', $c) }}">{{ $c->name }}</a>@if($c->description)<small>{{ \Illuminate\Support\Str::limit($c->description, 70) }}</small>@endif</td>
                    <td>{{ $c->template?->name ?? '—' }}<small>{{ strtoupper($c->locale) }}</small></td>
                    <td class="out-nowrap">{{ $c->scheduled_at ? $c->scheduled_at->setTimezone($c->timezone)->format('Y-m-d H:i') : '—' }}@if($c->scheduled_at)<small>{{ $c->timezone }}</small>@endif</td>
                    <td>{{ number_format($counts[$c->id]->total ?? 0) }}</td>
                    <td>{{ number_format($counts[$c->id]->sent ?? 0) }}</td>
                    <td>@include('admin.outreach._badge', ['kind' => 'campaign_statuses', 'status' => $c->status])</td>
                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.outreach.campaigns.show', $c) }}">{{ __('outreach.actions.open') }}</a></td>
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
