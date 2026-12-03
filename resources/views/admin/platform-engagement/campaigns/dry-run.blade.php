@extends('layouts.app')
@section('title', __('engagement.dry_run.title').' · '.$campaign->name)
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.dry_run.title').': '.$campaign->name, 'intro' => __('engagement.dry_run.intro')])

    @if($report['readiness'])
        <div class="pen-warn"><b>{{ __('engagement.campaigns.not_ready') }}</b>@foreach($report['readiness'] as $problem)<div>• {{ $problem }}</div>@endforeach</div>
    @endif

    <section class="account-card account-section">
        <form method="GET" class="pen-inline">
            <label for="dr-at">{{ __('engagement.dry_run.simulate_at') }}</label>
            <input id="dr-at" class="form-control" name="at" placeholder="2026-12-01 09:00" value="{{ $at?->format('Y-m-d H:i') }}" dir="ltr" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}">
            <span class="pee-hint">{{ $campaign->timezone }}</span>
            <button class="btn btn-outline-primary btn-sm">{{ __('engagement.dry_run.recalculate') }}</button>
        </form>
        <p class="pee-hint">{{ __('engagement.dry_run.at_hint') }}</p>
        @if($report['run_key'])<p class="pee-hint">{{ __('engagement.dry_run.run_key') }}: <code>{{ $report['run_key'] }}</code></p>@endif
        @if($report['trigger'])<p class="pee-hint">{{ __('engagement.dry_run.trigger', ['trigger' => __('engagement.lifecycle_triggers.describe_'.$report['trigger']['type'], $report['trigger'])]) }}</p>@endif
        @if($report['ai'])
            <div class="{{ $report['ai']['enabled'] ? 'pee-hint' : 'pen-warn' }}">
                @if($report['ai']['enabled'])
                    {{ __('engagement.dry_run.ai_estimate', ['calls' => number_format($report['ai']['calls']), 'model' => $report['ai']['model']]) }}
                    {{ $report['ai']['cost_usd'] !== null ? __('engagement.dry_run.ai_cost', ['cost' => '$'.number_format($report['ai']['cost_usd'], 4)]) : __('engagement.ai.cost_not_set') }}
                    @if($report['ai']['over_limit'])<div>{{ __('engagement.dry_run.ai_over_limit', ['n' => number_format($report['ai']['over_limit'])]) }}</div>@endif
                @else
                    {{ __('engagement.dry_run.ai_off') }}
                @endif
            </div>
        @endif
    </section>

    <div class="pen-two">
        <section class="account-card account-section">
            <h2 class="pee-h2">{{ __('engagement.dry_run.recipients') }}</h2>
            <div class="pen-estimate"><b>{{ number_format($report['estimate']['eligible']) }}</b> {{ __('engagement.form.will_receive') }}</div>
            @if($report['estimate']['excluded'])
                <h3 class="pee-h3 mt-3">{{ __('engagement.dry_run.excluded', ['n' => $report['estimate']['excluded_total']]) }}</h3>
                <table class="pe-table"><tbody>
                    @foreach($report['estimate']['excluded'] as $reason => $n)<tr><td>{{ __('engagement.reasons.'.$reason) }}</td><td>{{ number_format($n) }}</td></tr>@endforeach
                </tbody></table>
            @endif
            <h3 class="pee-h3 mt-3">{{ __('engagement.dry_run.sample') }}</h3>
            <table class="pe-table"><tbody>
                @forelse($report['estimate']['samples'] as $row)
                    <tr><td dir="ltr">{{ $row['email'] }}<small>{{ $row['name'] }}</small></td><td>{{ strtoupper($row['locale'] ?: $campaign->default_locale) }}</td>
                        <td>{{ $row['reason'] ? __('engagement.reasons.'.$row['reason']) : __('engagement.dry_run.will_send') }}</td></tr>
                @empty <tr><td>{{ __('engagement.dry_run.nobody') }}</td></tr>
                @endforelse
            </tbody></table>
        </section>
        <section class="account-card account-section">
            <h2 class="pee-h2">{{ __('engagement.dry_run.rendered') }}</h2>
            @forelse($report['previews'] as $p)
                <div class="pen-row"><span><b dir="auto">{{ $p['subject'] }}</b><small dir="ltr">{{ $p['to'] }} · {{ strtoupper($p['locale']) }}</small>
                    @if($p['skip'])<small class="pen-warn-text">{{ __('engagement.dry_run.would_skip') }}</small>@endif
                    @if($p['figures'])
                        <small class="pen-figures">{{ __('engagement.dry_run.figures', ['period' => $p['period']]) }}
                            @foreach($p['figures'] as $name => $value)<span>{{ __('engagement.variables.'.$name) }}: <b dir="ltr">{{ $value }}</b></span>@endforeach</small>
                    @endif
                    @if(($p['recommendation']['text'] ?? '') !== '')
                        <small class="pen-figures">{{ __('engagement.dry_run.recommendation_source.'.\Illuminate\Support\Str::before($p['recommendation']['source'], ':')) }}: <span dir="auto">{{ $p['recommendation']['text'] }}</span></small>
                    @endif
                </span></div>
            @empty <div class="pe-empty">{{ __('engagement.dry_run.no_previews') }}</div>
            @endforelse
            <h2 class="pee-h2 mt-3">{{ __('engagement.dry_run.next_10') }}</h2>
            @forelse($report['upcoming'] as $iso)
                <div>{{ \Carbon\CarbonImmutable::parse($iso)->locale(app()->getLocale())->translatedFormat('D j M Y, H:i') }}</div>
            @empty — @endforelse
        </section>
    </div>

    @if($campaign->status === 'active')
        <section class="account-card account-section" id="run-now">
            <h2 class="pee-h2">{{ __('engagement.actions.run_now') }}</h2>
            <p>{{ __('engagement.dry_run.run_now_body', ['n' => number_format($report['estimate']['eligible'])]) }}</p>
            <form method="POST" action="{{ route('admin.platform-engagement.campaigns.run-now', $campaign) }}" onsubmit="return confirm(@js(__('engagement.confirm.run_now', ['n' => number_format($report['estimate']['eligible'])])))">@csrf
                <input type="hidden" name="confirm_count" value="{{ $report['estimate']['eligible'] }}">
                <button class="btn btn-primary" @disabled($report['readiness'] || ! $report['estimate']['eligible'])>{{ __('engagement.dry_run.send_to', ['n' => number_format($report['estimate']['eligible'])]) }}</button>
            </form>
        </section>
    @endif
</div>
@endsection
