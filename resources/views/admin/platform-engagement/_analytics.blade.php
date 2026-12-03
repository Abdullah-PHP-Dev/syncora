{{-- Delivery analytics ($analytics from CampaignStats). Provider figures show "not reported" until the
     provider's verified events arrive - never 0, never an estimate. --}}
@php($pct = fn ($v) => $v === null ? null : rtrim(rtrim(number_format($v, 1), '0'), '.').'%')
<div class="pe-stats pen-stats">
    @foreach(['sent' => null, 'waiting' => null, 'failed' => null, 'skipped' => null] as $k => $_)
        <div class="account-card pe-stat"><b>{{ number_format($analytics[$k]) }}</b><span>{{ __('engagement.analytics.'.$k) }}</span></div>
    @endforeach
    @foreach(['delivered' => 'delivered', 'bounced' => 'bounce', 'opened' => 'open', 'clicked' => 'click', 'complained' => null] as $k => $rate)
        <div class="account-card pe-stat pen-rate" @if($analytics[$k] === null) title="{{ __('engagement.analytics.not_reported_hint') }}" @endif>
            @if($analytics[$k] === null)<b class="pen-na">—</b>@else<b>{{ number_format($analytics[$k]) }}</b>@endif
            <span>{{ __('engagement.analytics.'.$k) }}@if($rate && $pct($analytics['rates'][$rate]) !== null)<small>{{ __('engagement.analytics.rate_'.$rate, ['rate' => $pct($analytics['rates'][$rate])]) }}</small>@endif</span>
        </div>
    @endforeach
    <div class="account-card pe-stat pen-rate"><b>{{ number_format($analytics['unsubscribed']) }}</b><span>{{ __('engagement.analytics.unsubscribed') }}@if($pct($analytics['rates']['unsubscribe']) !== null)<small>{{ __('engagement.analytics.rate_unsubscribe', ['rate' => $pct($analytics['rates']['unsubscribe'])]) }}</small>@endif</span></div>
</div>
<p class="pee-hint">
    @if($analytics['tracked'])
        {{ __('engagement.analytics.tracked_hint') }}@if($analytics['machine_opens']) {{ __('engagement.analytics.machine_opens', ['n' => number_format($analytics['machine_opens'])]) }}@endif
    @else
        {{ config('engagement.provider') ? __('engagement.analytics.waiting_hint') : __('engagement.analytics.not_reported_hint') }}
    @endif
</p>
