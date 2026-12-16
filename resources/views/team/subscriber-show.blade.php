@extends('layouts.app')
@section('title', $subscriber->name ?: __('Subscriber'))
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/css/subscribers.css') }}?v={{ filemtime(public_path('assets/css/subscribers.css')) }}">
@endpush
@php
    $state = ! $subscription ? 'none' : ($isActive ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired');
    $statusLabels = ['active' => __('Paid & active'), 'trial' => __('Free trial'), 'expired' => __('Expired'), 'none' => __('No plan')];
    $termDays = $subscription?->start_date && $subscription?->end_date ? max(1, $subscription->start_date->diffInDays($subscription->end_date)) : null;
    $used = $termDays && $daysLeft !== null ? min(100, max(0, round(($termDays - max(0, $daysLeft)) / $termDays * 100))) : null;
    $date = fn ($value, $format = 'd M Y') => $value ? \Illuminate\Support\Carbon::parse($value)->format($format) : '—';
    $platformIcon = fn ($platform) => 'bxl-'.(['x' => 'twitter', 'twitter' => 'twitter', 'google' => 'google', 'google_ads' => 'google', 'meta' => 'meta'][$platform] ?? $platform);
@endphp
@section('content')
<div class="sb-page" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="sb-header">
        <div>
            <a class="sb-back" href="{{ url()->previous() !== url()->current() && str_contains(url()->previous(), '/subscribers') ? url()->previous() : route('subscribers.index') }}"><i class="bx bx-arrow-back"></i> {{ __('All subscribers') }}</a>
            <div class="sb-profile">
                <span class="sb-avatar sb-avatar-lg">{{ mb_strtoupper(mb_substr($subscriber->name ?: $subscriber->email, 0, 1)) }}</span>
                <div>
                    <span class="sb-eyebrow">{{ __('Subscriber') }} #{{ $subscriber->id }}</span>
                    <div class="sb-title-row"><h1>{{ $subscriber->name ?: $subscriber->email }}</h1><span class="sb-pill sb-pill-lg sb-pill-{{ $state }}">{{ $statusLabels[$state] }}</span></div>
                    <div class="sb-profile-meta">
                        <span><i class="bx bx-envelope"></i>{{ $subscriber->email }} @if($subscriber->email_verified_at)<i class="bx bx-badge-check" title="{{ __('Email verified') }}"></i>@endif</span>
                        @if($subscriber->mobile)<span><i class="bx bx-phone"></i>{{ $subscriber->mobile }}</span>@endif
                        <span><i class="bx bx-calendar"></i>{{ __('Joined :date', ['date' => $date($subscriber->created_at)]) }}</span>
                        @if($devices->first()?->last_seen_at)<span><i class="bx bx-time"></i>{{ __('Last seen :time', ['time' => \Illuminate\Support\Carbon::parse($devices->first()->last_seen_at)->diffForHumans()]) }}</span>@endif
                        @if(! $subscriber->is_active)<span class="sb-pill sb-pill-expired">{{ __('Account disabled') }}</span>@endif
                    </div>
                </div>
            </div>
        </div>
        <a class="sb-btn" href="mailto:{{ $subscriber->email }}"><i class="bx bx-envelope"></i> {{ __('Email subscriber') }}</a>
    </header>

    <div class="sb-layout">
        <div>
            <section class="sb-card sb-plan-hero">
                <span class="sb-eyebrow">{{ __('Current plan') }}</span>
                @if($subscription)
                    <div class="sb-plan-name">{{ $subscription->bundle?->name ?? $subscription->bundle_name }}</div>
                    <span class="sb-muted">{{ $subscription->billing_period_label }} · {{ $daysLeft === null ? __('No end date') : ($daysLeft < 0 ? __('Ended :count days ago', ['count' => abs($daysLeft)]) : __(':count days left', ['count' => $daysLeft])) }}</span>
                    @if($used !== null)<div class="sb-progress" title="{{ $used }}%"><span style="width: {{ $used }}%"></span></div>@endif
                    <div class="sb-plan-grid">
                        <div class="sb-kv"><span>{{ __('Started') }}</span><strong>{{ $date($subscription->start_date) }}</strong></div>
                        <div class="sb-kv"><span>{{ $daysLeft !== null && $daysLeft < 0 ? __('Ended') : __('Renews / expires') }}</span><strong>{{ $date($subscription->end_date) }}</strong></div>
                        <div class="sb-kv"><span>{{ __('Auto-renew') }}</span><strong>{{ $subscription->renewsAutomatically() ? __('On') : __('Off') }}</strong></div>
                        <div class="sb-kv"><span>{{ __('Plan price') }}</span><strong>@if($subscription->bundle?->is_free){{ __('Free') }}@elseif($subscription->bundle)SAR {{ number_format((float) $subscription->bundle->price, 2) }}@else — @endif</strong></div>
                    </div>
                    @if($subscription->cancelled_at || $subscription->renewal_failed_at)
                        <p class="sb-muted" style="margin:14px 0 0">@if($subscription->cancelled_at){{ __('Cancelled on :date.', ['date' => $date($subscription->cancelled_at)]) }}@endif @if($subscription->renewal_failed_at){{ __('Last renewal failed on :date.', ['date' => $date($subscription->renewal_failed_at)]) }}@endif</p>
                    @endif
                @else
                    <div class="sb-plan-name">{{ __('No plan') }}</div><span class="sb-muted">{{ __('This seller has never subscribed.') }}</span>
                @endif
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Platform usage') }}</h2><span class="sb-chip">{{ __('Includes their workspaces') }}</span></div>
                <div class="sb-metrics">
                    @foreach([
                        ['posts', __('Posts'), __(':published published · :scheduled scheduled', ['published' => number_format($usage['published']), 'scheduled' => number_format($usage['scheduled'])])],
                        ['comments', __('Comments managed'), null],
                        ['media', __('Media files'), null],
                        ['accounts', __('Connected accounts'), null],
                        ['ad_campaigns', __('Ad campaigns'), __(':count ads', ['count' => number_format($usage['ads'])])],
                        ['email_campaigns', __('Email campaigns'), __(':count email contacts', ['count' => number_format($usage['email_subscribers'])])],
                        ['crm_contacts', __('CRM contacts'), null],
                        ['failed_posts', __('Failed posts'), null],
                    ] as [$key, $label, $note])
                        <div class="sb-metric"><span>{{ $label }}</span><strong>{{ number_format($key === 'accounts' ? count($accounts) : $usage[$key]) }}</strong>@if($note)<small>{{ $note }}</small>@endif</div>
                    @endforeach
                </div>
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Payments') }}</h2><span class="sb-chip">{{ __(':count completed', ['count' => number_format($billing['payments'])]) }}@if($billing['failed']) · {{ __(':count failed', ['count' => number_format($billing['failed'])]) }}@endif</span></div>
                <div class="sb-metrics" style="margin-bottom:16px">
                    <div class="sb-metric"><span>{{ __('Total paid (excl. VAT)') }}</span><strong>SAR {{ number_format($billing['total_paid'], 2) }}</strong></div>
                    <div class="sb-metric"><span>{{ __('VAT paid') }}</span><strong>SAR {{ number_format($billing['vat'], 2) }}</strong></div>
                    <div class="sb-metric"><span>{{ __('Completed payments') }}</span><strong>{{ number_format($billing['payments']) }}</strong></div>
                    <div class="sb-metric"><span>{{ __('Last payment') }}</span><strong style="font-size:15px">{{ $billing['last_payment_at']?->format('d M Y') ?? '—' }}</strong></div>
                </div>
                <div class="sb-table-wrap">
                    <table class="sb-table">
                        <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Reference') }}</th><th>{{ __('For') }}</th><th>{{ __('Method') }}</th><th>{{ __('Amount') }}</th><th>{{ __('Status') }}</th></tr></thead>
                        <tbody>
                        @forelse($payments as $payment)
                            <tr>
                                <td class="sb-term">{{ $payment->created_at->format('d M Y') }}<small>{{ $payment->created_at->format('H:i') }}</small></td>
                                <td>{{ $payment->number }}</td>
                                <td class="sb-term">{{ $payment->plan ?? ucfirst($payment->category) }}@if($payment->cycle)<small>{{ ucfirst($payment->cycle) }}</small>@endif</td>
                                <td class="sb-term">{{ ucfirst($payment->gateway ?? '—') }}<small>{{ $payment->method }}</small></td>
                                <td class="sb-num sb-term">SAR {{ number_format($payment->amount, 2) }}@if($payment->discount > 0)<small>{{ __('Discount') }} SAR {{ number_format($payment->discount, 2) }}</small>@endif</td>
                                <td><span class="sb-pill sb-pill-{{ $payment->status }}" @if($payment->remarks) title="{{ $payment->remarks }}" @endif>{{ ucfirst($payment->status) }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6"><div class="sb-empty"><i class="bx bx-receipt"></i>{{ __('No payments yet.') }}</div></td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Connected accounts') }}</h2><span class="sb-chip">{{ count($accounts) }}</span></div>
                @if(count($accounts))
                    <ul class="sb-list">
                        @foreach($accounts as $account)
                            <li>
                                <span class="sb-icon">@if($account->avatar_url)<img src="{{ $account->avatar_url }}" alt="" loading="lazy" referrerpolicy="no-referrer">@else<i class="bx {{ $platformIcon($account->platform) }}"></i>@endif</span>
                                <div class="sb-list-main"><strong>{{ $account->name ?: $account->username }}</strong><small>{{ ucfirst(str_replace('_', ' ', $account->platform)) }}@if($account->username) · {{ '@'.ltrim($account->username, '@') }}@endif · {{ __('Connected :date', ['date' => $date($account->created_at)]) }}</small></div>
                                <div class="sb-tags">
                                    <span class="sb-tag {{ $account->has_posting_permission ? 'is-on' : '' }}">{{ __('Posting') }}</span>
                                    <span class="sb-tag {{ $account->has_messaging_permission ? 'is-on' : '' }}">{{ __('Inbox') }}</span>
                                    <span class="sb-tag {{ $account->has_ads_permission ? 'is-on' : '' }}">{{ __('Ads') }}</span>
                                </div>
                                <span class="sb-pill {{ $account->is_token_valid ? 'sb-pill-active' : 'sb-pill-expired' }}">{{ $account->is_token_valid ? __('Connected') : __('Needs reconnect') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <div class="sb-empty"><i class="bx bx-link"></i>{{ __('No social accounts connected.') }}</div>
                @endif
            </section>
        </div>

        <aside class="sb-side">
            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Subscription history') }}</h2></div>
                @if($cycles->count())
                    <ul class="sb-timeline">
                        @foreach($cycles as $cycle)
                            <li><strong>{{ __(ucfirst($cycle->type)) }} · {{ $cycle->bundle?->name ?? '—' }}</strong><small>{{ $date($cycle->start_date) }} → {{ $date($cycle->end_date) }}</small></li>
                        @endforeach
                    </ul>
                @else
                    <p class="sb-muted">{{ __('No subscription history.') }}</p>
                @endif
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Business') }}</h2></div>
                <dl class="sb-dl">
                    <dt>{{ __('Business name') }}</dt><dd>{{ $business?->business_name ?: '—' }}</dd>
                    <dt>{{ __('Phone') }}</dt><dd>{{ $business?->phone ?: ($subscriber->mobile ?: '—') }}</dd>
                    <dt>{{ __('Language') }}</dt><dd>{{ strtoupper($subscriber->ui_locale ?: ($subscriber->locale ?: '—')) }}</dd>
                    <dt>{{ __('Time zone') }}</dt><dd>{{ $subscriber->timezone ?: '—' }}</dd>
                    <dt>{{ __('Marketing emails') }}</dt><dd>{{ $subscriber->marketing_opt_in_at ? __('Opted in') : __('Not opted in') }}</dd>
                </dl>
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Their workspaces') }}</h2><span class="sb-chip">{{ count($workspaces) }}</span></div>
                @forelse($workspaces as $workspace)
                    @if($loop->first)<ul class="sb-list">@endif
                    <li><span class="sb-icon"><i class="bx bx-briefcase"></i></span><div class="sb-list-main"><strong>{{ $workspace->name }}</strong><small>{{ collect([$workspace->industry, $workspace->country])->filter()->implode(' · ') ?: __('Created :date', ['date' => $date($workspace->created_at)]) }}</small></div></li>
                    @if($loop->last)</ul>@endif
                @empty
                    <p class="sb-muted">{{ __('No workspaces yet.') }}</p>
                @endforelse
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Team members') }}</h2><span class="sb-chip">{{ count($team) }}</span></div>
                @forelse($team as $member)
                    @if($loop->first)<ul class="sb-list">@endif
                    <li><span class="sb-icon"><i class="bx bx-user"></i></span><div class="sb-list-main"><strong>{{ $member->name ?: $member->email }}</strong><small>{{ $member->email }} · {{ ucfirst($member->role ?? '') }}</small></div><span class="sb-pill {{ $member->accepted_at ? 'sb-pill-active' : 'sb-pill-trial' }}">{{ $member->accepted_at ? __('Joined') : __('Invited') }}</span></li>
                    @if($loop->last)</ul>@endif
                @empty
                    <p class="sb-muted">{{ __('No team members.') }}</p>
                @endforelse
            </section>

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Support tickets') }}</h2><span class="sb-chip">{{ count($tickets) }}</span></div>
                @forelse($tickets as $ticket)
                    @if($loop->first)<ul class="sb-list">@endif
                    <li><span class="sb-icon"><i class="bx bx-support"></i></span><div class="sb-list-main"><strong><a href="{{ route('admin.tickets.show', $ticket->id) }}">{{ $ticket->subject }}</a></strong><small>{{ $ticket->ticket_number }} · {{ \Illuminate\Support\Carbon::parse($ticket->updated_at)->diffForHumans() }}</small></div><span class="sb-chip">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</span></li>
                    @if($loop->last)</ul>@endif
                @empty
                    <p class="sb-muted">{{ __('No support tickets.') }}</p>
                @endforelse
            </section>

            @if(count($coupons))
                <section class="sb-card">
                    <div class="sb-card-head"><h2>{{ __('Coupons used') }}</h2></div>
                    <ul class="sb-list">
                        @foreach($coupons as $coupon)
                            <li><span class="sb-icon"><i class="bx bx-purchase-tag"></i></span><div class="sb-list-main"><strong>{{ $coupon->code }}</strong><small>{{ __('Saved :currency :amount', ['currency' => $coupon->currency ?? 'SAR', 'amount' => number_format((float) $coupon->discount, 2)]) }} · {{ $date($coupon->created_at) }}</small></div><span class="sb-chip">{{ ucfirst($coupon->status) }}</span></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="sb-card">
                <div class="sb-card-head"><h2>{{ __('Sign-in devices') }}</h2></div>
                @forelse($devices as $device)
                    @if($loop->first)<ul class="sb-list">@endif
                    <li><span class="sb-icon"><i class="bx bx-devices"></i></span><div class="sb-list-main"><strong>{{ $device->label ?: __('Unknown device') }}</strong><small>{{ __('Last seen :time', ['time' => $device->last_seen_at ? \Illuminate\Support\Carbon::parse($device->last_seen_at)->diffForHumans() : '—']) }}</small></div></li>
                    @if($loop->last)</ul>@endif
                @empty
                    <p class="sb-muted">{{ __('No sign-ins recorded.') }}</p>
                @endforelse
            </section>
        </aside>
    </div>
</div>
@endsection
