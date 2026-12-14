@extends('layouts.app')
@section('title', $campaign->name.' · '.__('outreach.title'))
@include('admin.outreach._head')

@php
    $canRun = auth()->user()->can('outreach.campaigns');
    $filters = (array) ($campaign->audience['filters'] ?? []);
    $sendAt = $campaign->scheduled_at && $campaign->scheduled_at->isFuture() ? $campaign->scheduled_at->setTimezone($campaign->timezone)->format('Y-m-d H:i') : null;
@endphp

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => $campaign->name, 'intro' => $campaign->description])

    @if($campaign->status === 'draft')
        @if($readiness)
            <div class="pen-warn"><b>{{ __('outreach.campaigns.readiness') }}</b>@foreach($readiness as $problem)<div>• {{ $problem }}</div>@endforeach</div>
        @else
            <div class="pen-note out-ready"><i class="bx bx-check-circle" aria-hidden="true"></i> {{ __('outreach.campaigns.ready') }}</div>
        @endif
    @endif
    @if(\App\Models\Outreach\OutreachCampaign::isLive($campaign))
        <div hidden data-out-live="{{ route('admin.outreach.campaigns.status', $campaign) }}" data-due="{{ $campaign->status !== 'scheduled' || ! $campaign->scheduled_at?->isFuture() ? 1 : 0 }}" data-fingerprint="{{ \App\Models\Outreach\OutreachCampaign::fingerprint($campaign) }}"></div>
    @endif
    @if($campaign->status === 'failed' && $campaign->error)<div class="pen-warn">{{ $campaign->error }}</div>@endif
    @if(in_array($campaign->status, ['sending', 'processing']) && ! config('outreach.sending_enabled'))<div class="pen-warn">{{ __('outreach.campaigns.sending_disabled') }}</div>@endif

    <section class="account-card account-section">
        <div class="pee-section-head">
            <h2>@include('admin.outreach._badge', ['kind' => 'campaign_statuses', 'status' => $campaign->status])</h2>
            @if($canRun)
            <div class="pen-actions">
                @if($campaign->isEditable())<a class="btn btn-light btn-sm" href="{{ route('admin.outreach.campaigns.edit', $campaign) }}">{{ __('outreach.campaigns.edit_action') }}</a>@endif
                <form method="POST" action="{{ route('admin.outreach.campaigns.duplicate', $campaign) }}">@csrf<button class="btn btn-light btn-sm">{{ __('outreach.campaigns.duplicate') }}</button></form>
                @if($campaign->status === 'draft')
                    <form method="POST" action="{{ route('admin.outreach.campaigns.launch', $campaign) }}" data-confirm="{{ __('outreach.campaigns.confirm_launch', ['n' => number_format($estimate['eligible'] ?? 0)]) }}">@csrf
                        <button class="btn btn-primary btn-sm" @disabled($readiness)><i class="bx {{ $sendAt ? 'bx-calendar-check' : 'bx-rocket' }}" aria-hidden="true"></i>
                            {{ $sendAt ? __('outreach.campaigns.schedule_launch', ['date' => $sendAt]) : __('outreach.campaigns.launch') }}</button></form>
                    <form method="POST" action="{{ route('admin.outreach.campaigns.destroy', $campaign) }}" data-confirm="{{ __('outreach.campaigns.confirm_delete') }}" data-confirm-danger>@csrf @method('DELETE')
                        <button class="btn btn-light btn-sm text-danger">{{ __('outreach.campaigns.delete') }}</button></form>
                @endif
                @if($campaign->status === 'scheduled')
                    <form method="POST" action="{{ route('admin.outreach.campaigns.unschedule', $campaign) }}">@csrf<button class="btn btn-light btn-sm">{{ __('outreach.campaigns.unschedule') }}</button></form>
                @endif
                @if(in_array($campaign->status, ['scheduled', 'processing', 'sending']))
                    <form method="POST" action="{{ route('admin.outreach.campaigns.pause', $campaign) }}">@csrf<button class="btn btn-outline-primary btn-sm"><i class="bx bx-pause" aria-hidden="true"></i> {{ __('outreach.campaigns.pause') }}</button></form>
                @endif
                @if($campaign->status === 'paused')
                    <form method="POST" action="{{ route('admin.outreach.campaigns.resume', $campaign) }}">@csrf<button class="btn btn-primary btn-sm"><i class="bx bx-play" aria-hidden="true"></i> {{ __('outreach.campaigns.resume') }}</button></form>
                @endif
                @if(in_array($campaign->status, ['scheduled', 'processing', 'sending', 'paused']))
                    <form method="POST" action="{{ route('admin.outreach.campaigns.cancel', $campaign) }}" data-confirm="{{ __('outreach.campaigns.confirm_cancel') }}" data-confirm-danger>@csrf
                        <button class="btn btn-light btn-sm text-danger">{{ __('outreach.campaigns.cancel_campaign') }}</button></form>
                @endif
            </div>
            @endif
        </div>

        <dl class="pen-kv">
            <dt>{{ __('outreach.campaigns.audience') }}</dt><dd>
                {{ $lists->isNotEmpty() ? $lists->implode(', ') : __('outreach.campaigns.all_contacts') }}
                @if($filters)<small class="d-block out-muted">{{ __('outreach.campaigns.filters_applied') }}:
                    {{ collect($filters)->map(fn ($v, $k) => match ($k) { 'location' => __('outreach.campaigns.filter_location').' "'.$v.'"', 'has_website' => __('outreach.campaigns.filter_website'),
                        'has_phone' => __('outreach.campaigns.filter_phone'), 'import_id' => __('outreach.campaigns.filter_import').' #'.$v, 'created_from' => __('outreach.campaigns.created_from').' '.$v,
                        'created_to' => __('outreach.campaigns.created_to').' '.$v, default => $k })->implode(' · ') }}</small>@endif
                @if($estimate)<small class="d-block"><b>{{ __('outreach.campaigns.estimate', ['eligible' => number_format($estimate['eligible']), 'total' => number_format($estimate['total'])]) }}</b></small>
                @elseif($campaign->audience_total)<small class="d-block">{{ __('outreach.campaigns.audience_result', ['queued' => number_format($analytics['total']), 'total' => number_format($campaign->audience_total), 'excluded' => number_format($campaign->audience_excluded)]) }}</small>@endif
            </dd>
            <dt>{{ __('outreach.campaigns.template') }}</dt><dd>
                @if($campaign->template)<a href="{{ route('admin.platform-engagement.templates.edit', ['template' => $campaign->template, 'locale' => $campaign->locale]) }}">{{ $campaign->template->name }}</a> · {{ __('platform_emails.languages.'.$campaign->locale) }}
                    @if($unsupported)<div class="pen-warn-text">{{ __('outreach.campaigns.unsupported', ['vars' => implode(', ', $unsupported)]) }}</div>@endif
                @else — @endif</dd>
            <dt>{{ __('outreach.campaigns.subject') }}</dt><dd>{{ $campaign->subject ?: __('outreach.campaigns.subject_hint') }}</dd>
            @if($campaign->preheader)<dt>{{ __('outreach.campaigns.preheader') }}</dt><dd>{{ $campaign->preheader }}</dd>@endif
            <dt>{{ __('outreach.campaigns.sender_email') }}</dt><dd dir="ltr" class="out-start">{{ $sender['name'] }} &lt;{{ $sender['email'] }}&gt;@if($sender['reply_to']) · reply-to {{ $sender['reply_to'] }}@endif</dd>
            <dt>{{ __('outreach.campaigns.send_at') }}</dt><dd>{{ $campaign->scheduled_at ? $campaign->scheduled_at->setTimezone($campaign->timezone)->format('Y-m-d H:i').' ('.$campaign->timezone.')' : __('outreach.campaigns.send_at_hint') }}
                @if($campaign->started_at)<small class="d-block out-muted">▶ {{ $campaign->started_at->setTimezone($campaign->timezone)->format('Y-m-d H:i') }}@if($campaign->completed_at) → {{ $campaign->completed_at->setTimezone($campaign->timezone)->format('Y-m-d H:i') }}@endif</small>@endif</dd>
            @if($campaign->creator)<dt>{{ __('outreach.columns.created') }}</dt><dd>{{ $campaign->created_at->format('Y-m-d H:i') }} · {{ __('outreach.campaigns.created_by', ['name' => $campaign->creator->name]) }}</dd>@endif
        </dl>
    </section>

    <div class="pen-two out-two-wide">
        <section class="account-card account-section">
            <h2 class="pee-h2"><i class="bx bx-show" aria-hidden="true"></i>{{ __('outreach.campaigns.preview') }}</h2>
            @if($campaign->template && $campaign->template->contents->isNotEmpty())
                <p class="pee-hint">{{ __('outreach.campaigns.preview_hint') }}</p>
                <iframe class="out-preview" src="{{ route('admin.outreach.campaigns.preview', $campaign) }}" title="{{ __('outreach.campaigns.preview') }}" sandbox loading="lazy"></iframe>
            @else
                <div class="pe-empty">{{ __('outreach.campaigns.no_preview') }}</div>
            @endif
        </section>
        <div class="out-stack">
            @if($canRun && $campaign->template)
            <section class="account-card account-section">
                <h2 class="pee-h2"><i class="bx bx-envelope" aria-hidden="true"></i>{{ __('outreach.campaigns.test') }}</h2>
                <form method="POST" action="{{ route('admin.outreach.campaigns.test', $campaign) }}" class="out-inline-form">
                    @csrf
                    <input class="form-control" type="email" dir="ltr" name="to" required maxlength="191" value="{{ old('to', auth()->user()->email) }}" aria-label="{{ __('outreach.campaigns.test_to') }}">
                    <button class="btn btn-outline-primary" type="submit">{{ __('outreach.campaigns.test_send') }}</button>
                </form>
                <small class="pee-hint">{{ __('outreach.campaigns.test_hint') }}</small>
            </section>
            @endif

            @if($analytics['total'])
            {{-- Funnel: counted from delivery rows and verified provider events only. --}}
            <section class="account-card account-section">
                <h2 class="pee-h2"><i class="bx bx-filter" aria-hidden="true"></i>{{ __('outreach.campaigns.funnel') }}</h2>
                @php($max = max(1, $analytics['total']))
                <div class="out-funnel">
                    @foreach(['total', 'sent', 'delivered', 'opened', 'clicked'] as $k)
                        <div class="out-funnel-row"><span>{{ __('outreach.analytics.'.$k) }}</span>
                            <div class="out-funnel-bar"><i style="width: {{ $analytics[$k] === null ? 0 : max(1, round($analytics[$k] * 100 / $max)) }}%"></i></div>
                            <b>{{ $analytics[$k] === null ? '—' : number_format($analytics[$k]) }}</b></div>
                    @endforeach
                </div>
            </section>
            @endif
        </div>
    </div>

    @if($campaign->started_at)
        @include('admin.outreach._analytics')
        @if($daily)
        <section class="account-card account-section">
            <h2 class="pee-h2"><i class="bx bx-bar-chart-alt-2" aria-hidden="true"></i>{{ __('outreach.campaigns.activity') }} <span class="pen-pill">{{ __('outreach.campaigns.chart') }}</span></h2>
            @php($peak = max(1, collect($daily)->flatten()->max()))
            <div class="out-chart" role="img" aria-label="{{ __('outreach.campaigns.activity') }}">
                @foreach($daily as $day => $v)
                    <div class="out-chart-col" title="{{ $day }} · {{ __('outreach.analytics.sent') }} {{ $v['sent'] }} · {{ __('outreach.analytics.opened') }} {{ $v['opened'] }} · {{ __('outreach.analytics.clicked') }} {{ $v['clicked'] }}">
                        <div class="out-chart-bars">
                            <i class="s" style="height: {{ round($v['sent'] * 100 / $peak) }}%"></i>
                            <i class="o" style="height: {{ round($v['opened'] * 100 / $peak) }}%"></i>
                            <i class="c" style="height: {{ round($v['clicked'] * 100 / $peak) }}%"></i>
                        </div>
                        <small>{{ \Carbon\Carbon::parse($day)->format('d/m') }}</small>
                    </div>
                @endforeach
            </div>
            <div class="out-legend"><span class="s">{{ __('outreach.analytics.sent') }}</span><span class="o">{{ __('outreach.analytics.opened') }}</span><span class="c">{{ __('outreach.analytics.clicked') }}</span></div>
        </section>
        @endif
    @endif

    <section class="account-card">
        <div class="out-card-head">
            <h2 class="pee-h2"><i class="bx bx-group" aria-hidden="true"></i>{{ __('outreach.campaigns.recipients') }}</h2>
            @can('outreach.analytics')@if($analytics['total'])<a class="btn btn-light btn-sm" href="{{ route('admin.outreach.campaigns.recipients', $campaign) }}"><i class="bx bx-download" aria-hidden="true"></i> {{ __('outreach.campaigns.export_recipients') }}</a>@endif @endcan
        </div>
        @if($analytics['total'])
        <form class="pe-filters" method="GET">
            <input type="search" name="email" value="{{ request('email') }}" placeholder="{{ __('outreach.columns.email') }}" aria-label="{{ __('outreach.columns.email') }}">
            <select name="status" aria-label="{{ __('outreach.columns.status') }}"><option value="">{{ __('outreach.campaigns.all_recipients') }}</option>
                @foreach(['queued', 'sending', 'sent', 'failed', 'skipped'] as $s)<option value="{{ $s }}" @selected(request('status') === $s)>{{ __('outreach.delivery_statuses.'.$s) }}</option>@endforeach</select>
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
        </form>
        @endif
        @if($recipients->isEmpty())
            <div class="pe-empty">{{ __('outreach.campaigns.no_recipients') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table">
            <thead><tr><th>{{ __('outreach.columns.email') }}</th><th>{{ __('outreach.columns.status') }}</th><th>{{ __('outreach.columns.reason') }}</th><th>{{ __('outreach.columns.sent_at') }}</th><th>{{ __('outreach.columns.engagement') }}</th></tr></thead>
            <tbody>
            @foreach($recipients as $d)
                <tr>
                    <td dir="ltr" class="out-start">@if($d->external_contact_id)<a href="{{ route('admin.outreach.contacts.show', $d->external_contact_id) }}">{{ $d->email }}</a>@else{{ $d->email }}@endif</td>
                    <td>@include('admin.outreach._badge', ['kind' => 'delivery_statuses', 'status' => $d->status])@if($d->attempts > 1)<small>× {{ $d->attempts }}</small>@endif</td>
                    <td>{{ $d->reason ? __('outreach.reasons.'.$d->reason) : ($d->error ? '' : '—') }}
                        @if($d->error && in_array($d->status, ['queued', 'failed'], true))<small class="d-block out-muted" style="word-break: break-word">@if($d->status === 'queued'){{ __('outreach.campaigns.retrying', ['time' => $d->scheduled_for?->timezone($campaign->timezone ?: config('app.timezone'))->format('H:i')]) }} @endif{{ \Illuminate\Support\Str::limit($d->error, 300) }}</small>@endif</td>
                    <td class="out-nowrap">{{ $d->sent_at?->setTimezone($campaign->timezone)->format('Y-m-d H:i') ?? '—' }}</td>
                    <td>{{ collect(['delivered_at' => 'delivered', 'opened_at' => 'opened', 'clicked_at' => 'clicked', 'bounced_at' => 'bounced', 'complained_at' => 'complained', 'unsubscribed_at' => 'unsubscribed'])->filter(fn ($l, $col) => $d->{$col})->map(fn ($l) => __('outreach.analytics.'.$l))->implode(' · ') ?: '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="pe-pages">{{ $recipients->links() }}</div>
        @endif
    </section>
</div>
@endsection

@if(\App\Models\Outreach\OutreachCampaign::isLive($campaign))
@push('scripts')
<script>
// While the campaign is scheduled or sending, follow it: poll its status and reload when it changes
// (started, emails sent, finished). Polls also move the work forward on the server.
(function () {
    if (window.__outLive) return; window.__outLive = true;
    var el = document.querySelector('[data-out-live]');
    if (!el) return;
    var url = el.getAttribute('data-out-live'), due = el.getAttribute('data-due') === '1', first = el.getAttribute('data-fingerprint');
    var tick = function () {
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (s) {
                if (s.fingerprint !== first || !s.live) { location.reload(); return; }
                setTimeout(tick, due ? 3000 : 30000);
            }).catch(function () { setTimeout(tick, 10000); });
    };
    setTimeout(tick, 1000);
})();
</script>
@endpush
@endif
