@extends('layouts.app')
@section('title', __('Subscribers'))
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/subscribers.css') }}?v={{ filemtime(public_path('assets/css/subscribers.css')) }}">
@endpush
@php
    $status = $filters['status'] ?? null;
    $statusOf = function ($subscription) {
        if (! $subscription) return 'none';
        $inTerm = $subscription->is_active && in_array($subscription->status, ['active', 'trial'], true) && (! $subscription->end_date || $subscription->end_date->gte(today()));
        return $inTerm ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired';
    };
    $statusLabels = ['active' => __('Paid & active'), 'trial' => __('Free trial'), 'expired' => __('Expired'), 'none' => __('No plan')];
    $tiles = [
        [null, __('All subscribers'), $summary['total'], 'bx-group', 'violet', __(':count new this month', ['count' => number_format($summary['new_this_month'])])],
        ['active', __('Paid & active'), $summary['paid'], 'bx-crown', 'teal', __(':count expire within 7 days', ['count' => number_format($summary['expiring_soon'])])],
        ['trial', __('Free trial'), $summary['trial'], 'bx-gift', 'amber', __('On the free plan')],
        ['expired', __('Expired'), $summary['expired'], 'bx-time-five', 'rose', __('Plan ended or cancelled')],
        ['none', __('No plan'), $summary['none'], 'bx-user-x', 'slate', __('Never subscribed')],
    ];
    $query = fn (array $change) => route('subscribers.index', array_filter(array_merge(request()->only(['search', 'plan', 'status', 'sort']), $change), fn ($v) => $v !== null && $v !== ''));
@endphp
@section('content')
<div class="sb-page" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="sb-header">
        <div><span class="sb-eyebrow">SOCIALEAZ / {{ __('Customers') }}</span><h1>{{ __('Subscribers') }}</h1><p>{{ __('Every seller on the platform, their plan and how they use Socialeaz. Select a subscriber to see everything about them.') }}</p></div>
        <div class="sb-chip"><i class="bx bx-wallet"></i> {{ __('Lifetime subscription revenue') }}: <strong>SAR {{ number_format($summary['revenue'], 2) }}</strong> <span class="sb-muted">({{ __('excl. VAT') }})</span></div>
    </header>

    <div class="sb-stats">
        @foreach($tiles as [$key, $label, $value, $icon, $tone, $note])
            <a href="{{ $query(['status' => $key, 'page' => null]) }}" class="sb-stat sb-tone-{{ $tone }} {{ $status === $key ? 'is-current' : '' }}">
                <div class="sb-stat-top"><span class="sb-stat-icon"><i class="bx {{ $icon }}"></i></span>@if($summary['total'] && $key)<small>{{ round($value / $summary['total'] * 100) }}%</small>@endif</div>
                <span class="sb-stat-label">{{ $label }}</span><strong>{{ number_format($value) }}</strong><small>{{ $note }}</small>
            </a>
        @endforeach
    </div>

    <section class="sb-card">
        <form class="sb-filters" method="GET" action="{{ route('subscribers.index') }}">
            <label class="sb-field"><span>{{ __('Search') }}</span><input type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="{{ __('Name, email or mobile') }}"></label>
            <label class="sb-field"><span>{{ __('Plan') }}</span><select name="plan"><option value="">{{ __('All plans') }}</option>@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected(($filters['plan'] ?? '') == $plan->id)>{{ $plan->name }}</option>@endforeach<option value="none" @selected(($filters['plan'] ?? '') === 'none')>{{ __('No plan') }}</option></select></label>
            <label class="sb-field"><span>{{ __('Status') }}</span><select name="status"><option value="">{{ __('All statuses') }}</option>@foreach($statusLabels as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select></label>
            <label class="sb-field"><span>{{ __('Sort by') }}</span><select name="sort">@foreach(['newest' => __('Newest first'), 'oldest' => __('Oldest first'), 'expiring' => __('Expiring soonest'), 'top_paying' => __('Top paying'), 'name' => __('Name')] as $key => $label)<option value="{{ $key }}" @selected(($filters['sort'] ?? 'newest') === $key)>{{ $label }}</option>@endforeach</select></label>
            <div class="sb-filter-actions"><button class="sb-btn sb-btn-primary" type="submit"><i class="bx bx-filter-alt"></i> {{ __('Apply') }}</button>@if(array_filter($filters))<a class="sb-btn" href="{{ route('subscribers.index') }}">{{ __('Clear') }}</a>@endif</div>
        </form>

        <div class="sb-card-head"><h2>{{ __(':count subscribers', ['count' => number_format($subscribers->total())]) }}</h2>@if($subscribers->total())<span class="sb-muted">{{ __('Showing :from–:to', ['from' => $subscribers->firstItem(), 'to' => $subscribers->lastItem()]) }}</span>@endif</div>
        <div class="sb-table-wrap">
            <table class="sb-table">
                <thead><tr><th>{{ __('Subscriber') }}</th><th>{{ __('Plan') }}</th><th>{{ __('Status') }}</th><th>{{ __('Renews / expires') }}</th><th>{{ __('Total paid') }}</th><th>{{ __('Accounts') }}</th><th>{{ __('Posts') }}</th><th>{{ __('Joined') }}</th><th><span class="visually-hidden">{{ __('Open') }}</span></th></tr></thead>
                <tbody>
                @forelse($subscribers as $subscriber)
                    @php
                        $subscription = $subscriber->subscription;
                        $state = $statusOf($subscription);
                        $days = $subscription?->end_date ? (int) today()->diffInDays($subscription->end_date, false) : null;
                        $url = route('subscribers.show', $subscriber);
                    @endphp
                    <tr class="sb-row" onclick="if (!event.target.closest('a')) window.location='{{ $url }}'">
                        <td><div class="sb-person"><span class="sb-avatar">{{ mb_strtoupper(mb_substr($subscriber->name ?: $subscriber->email, 0, 1)) }}</span><div><a href="{{ $url }}">{{ $subscriber->name ?: '—' }}</a><small>{{ $subscriber->email }}@if($subscriber->mobile) · {{ $subscriber->mobile }}@endif</small></div></div></td>
                        <td>@if($subscription)<span class="sb-plan">{{ $subscription->bundle?->name ?? $subscription->bundle_name }} @if($state !== 'trial')<small>· {{ $subscription->billing_period == 12 ? __('Yearly') : __('Monthly') }}</small>@endif</span>@else<span class="sb-muted">—</span>@endif</td>
                        <td><span class="sb-pill sb-pill-{{ $state }}">{{ $statusLabels[$state] }}</span></td>
                        <td class="sb-term">@if($subscription?->end_date){{ $subscription->end_date->format('d M Y') }}<small class="{{ $days < 0 ? 'is-over' : ($days <= 7 ? 'is-soon' : '') }}">{{ $days < 0 ? __(':count days ago', ['count' => abs($days)]) : ($days === 0 ? __('Today') : __('in :count days', ['count' => $days])) }}</small>@else<span class="sb-muted">—</span>@endif</td>
                        <td class="sb-num">SAR {{ number_format((float) $subscriber->total_paid, 2) }}</td>
                        <td class="sb-num">{{ number_format($subscriber->accounts_count) }}</td>
                        <td class="sb-num">{{ number_format($subscriber->posts_count) }}</td>
                        <td class="sb-term">{{ $subscriber->created_at?->format('d M Y') }}<small>@if($subscriber->last_seen_at){{ __('Seen :time', ['time' => \Illuminate\Support\Carbon::parse($subscriber->last_seen_at)->diffForHumans()]) }}@else{{ $subscriber->created_at?->diffForHumans() }}@endif</small></td>
                        <td><span class="sb-open" aria-hidden="true"><i class="bx bx-chevron-{{ app()->getLocale() === 'ar' ? 'left' : 'right' }}"></i></span></td>
                    </tr>
                @empty
                    <tr><td colspan="9"><div class="sb-empty"><i class="bx bx-search-alt"></i>{{ __('No subscribers match these filters.') }}</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="sb-pagination">{{ $subscribers->links() }}</div>
    </section>
</div>
@endsection
