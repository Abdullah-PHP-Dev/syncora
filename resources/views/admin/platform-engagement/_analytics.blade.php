{{-- Delivery analytics ($analytics from CampaignStats). Provider figures show "not reported" until the
     provider's verified events arrive - never 0, never an estimate. Optional $lead: extra [label key => count]
     tiles in front (overview campaign counts), $period: a caption for the sending card. --}}
@php($pct = fn ($v) => $v === null ? null : rtrim(rtrim(number_format($v, 1), '0'), '.').'%')
<div class="pen-metrics">
    <section class="account-card pen-kpis" aria-label="{{ __('engagement.analytics.sending_title') }}">
        <header class="pen-kpis-head"><h2>{{ __('engagement.analytics.sending_title') }}</h2>@isset($period)<span class="pen-pill">{{ $period }}</span>@endisset</header>
        <div class="pen-kpis-grid">
            @foreach($lead ?? [] as $label => $value)
                <div class="pen-kpi lead"><b>{{ number_format($value) }}</b><span>{{ __($label) }}</span></div>
            @endforeach
            @foreach(['sent' => 'ok', 'waiting' => null, 'failed' => 'bad', 'skipped' => null] as $k => $tone)
                <div @class(['pen-kpi', 'is-'.$tone => $tone && $analytics[$k] > 0])><b>{{ number_format($analytics[$k]) }}</b><span>{{ __('engagement.analytics.'.$k) }}</span></div>
            @endforeach
        </div>
        @isset($sendingNote)<p class="pen-kpis-foot">{{ $sendingNote }}</p>@endisset
    </section>
    <section class="account-card pen-kpis" aria-label="{{ __('engagement.analytics.inbox_title') }}">
        <header class="pen-kpis-head"><h2>{{ __('engagement.analytics.inbox_title') }}</h2>
            <span @class(['pen-pill', 'ok' => $analytics['tracked']])>{{ $analytics['tracked'] ? __('engagement.analytics.tracked') : __('engagement.analytics.not_reported') }}</span></header>
        <div class="pen-kpis-grid">
            @foreach(['delivered' => 'delivered', 'bounced' => 'bounce', 'opened' => 'open', 'clicked' => 'click', 'complained' => null] as $k => $rate)
                <div class="pen-kpi" @if($analytics[$k] === null) title="{{ __('engagement.analytics.not_reported_hint') }}" @endif>
                    @if($analytics[$k] === null)<b class="pen-na">—</b>@else<b>{{ number_format($analytics[$k]) }}</b>@endif
                    <span>{{ __('engagement.analytics.'.$k) }}</span>
                    @if($rate && $pct($analytics['rates'][$rate]) !== null)<small>{{ __('engagement.analytics.rate_'.$rate, ['rate' => $pct($analytics['rates'][$rate])]) }}</small>@endif
                </div>
            @endforeach
            <div class="pen-kpi"><b>{{ number_format($analytics['unsubscribed']) }}</b><span>{{ __('engagement.analytics.unsubscribed') }}</span>
                @if($pct($analytics['rates']['unsubscribe']) !== null)<small>{{ __('engagement.analytics.rate_unsubscribe', ['rate' => $pct($analytics['rates']['unsubscribe'])]) }}</small>@endif</div>
        </div>
        <p class="pen-kpis-foot">
            @if($analytics['tracked'])
                {{ __('engagement.analytics.tracked_hint') }}@if($analytics['machine_opens']) {{ __('engagement.analytics.machine_opens', ['n' => number_format($analytics['machine_opens'])]) }}@endif
            @else
                {{ config('engagement.provider') ? __('engagement.analytics.waiting_hint') : __('engagement.analytics.not_reported_hint') }}
            @endif
        </p>
    </section>
</div>
