{{-- Delivery analytics ($analytics from OutreachStats). Provider figures are "—" until verified provider events arrive: never 0, never estimated. --}}
@php($pct = fn ($v) => $v === null ? null : rtrim(rtrim(number_format($v, 1), '0'), '.').'%')
<div class="pen-metrics">
    <section class="account-card pen-kpis" aria-label="{{ __('outreach.analytics.sending') }}">
        <header class="pen-kpis-head"><h2>{{ __('outreach.analytics.sending') }}</h2>@isset($period)<span class="pen-pill">{{ $period }}</span>@endisset</header>
        <div class="pen-kpis-grid">
            @foreach(['total' => null, 'sent' => 'ok', 'queued' => null, 'failed' => 'bad', 'skipped' => null] as $k => $tone)
                <div @class(['pen-kpi', 'is-'.$tone => $tone && $analytics[$k] > 0])><b>{{ number_format($analytics[$k]) }}</b><span>{{ __('outreach.analytics.'.$k) }}</span></div>
            @endforeach
        </div>
    </section>
    <section class="account-card pen-kpis" aria-label="{{ __('outreach.analytics.inbox') }}">
        <header class="pen-kpis-head"><h2>{{ __('outreach.analytics.inbox') }}</h2>
            <span @class(['pen-pill', 'ok' => $analytics['tracked']])>{{ $analytics['tracked'] ? __('outreach.analytics.tracked') : __('outreach.analytics.not_reported') }}</span></header>
        <div class="pen-kpis-grid">
            @foreach(['delivered' => 'delivered', 'bounced' => 'bounce', 'opened' => 'open', 'clicked' => 'click', 'complained' => null] as $k => $rate)
                <div class="pen-kpi" @if($analytics[$k] === null) title="{{ __('outreach.analytics.not_reported_hint') }}" @endif>
                    @if($analytics[$k] === null)<b class="pen-na">—</b>@else<b>{{ number_format($analytics[$k]) }}</b>@endif
                    <span>{{ __('outreach.analytics.'.$k) }}</span>
                    @if($rate && $pct($analytics['rates'][$rate]) !== null)<small>{{ __('outreach.analytics.rate_'.$rate, ['rate' => $pct($analytics['rates'][$rate])]) }}</small>@endif
                </div>
            @endforeach
            <div class="pen-kpi"><b>{{ number_format($analytics['unsubscribed']) }}</b><span>{{ __('outreach.analytics.unsubscribed') }}</span>
                @if($pct($analytics['rates']['unsubscribe']) !== null)<small>{{ __('outreach.analytics.rate_unsubscribe', ['rate' => $pct($analytics['rates']['unsubscribe'])]) }}</small>@endif</div>
        </div>
        <p class="pen-kpis-foot">{{ $analytics['tracked'] ? __('outreach.analytics.tracked_hint') : __('outreach.analytics.not_reported_hint') }}</p>
    </section>
</div>
