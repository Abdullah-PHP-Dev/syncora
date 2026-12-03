@extends('layouts.app')
@section('title', ($campaign->exists ? $campaign->name : __('engagement.campaigns.new')).' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@php
    $s = old('schedule', $campaign->schedule ?? []);
    $a = old('audience', $campaign->audience ?? []);
    $tz = old('timezone', $campaign->timezone);
    $local = fn ($d) => $d ? \Carbon\CarbonImmutable::instance($d)->setTimezone($campaign->timezone)->format('Y-m-d\TH:i') : '';
@endphp

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => $campaign->exists ? __('engagement.campaigns.edit', ['name' => $campaign->name]) : __('engagement.campaigns.new')])

    <form method="POST" action="{{ $campaign->exists ? route('admin.platform-engagement.campaigns.update', $campaign) : route('admin.platform-engagement.campaigns.store') }}" id="pen-campaign" class="pen-form">
        @csrf
        @if($campaign->exists) @method('PUT') @endif

        <nav class="pen-steps" aria-label="{{ __('engagement.form.sections') }}">
            @foreach(['info', 'content', 'language', 'audience', 'schedule', 'sending'] as $i => $step)
                <a href="#step-{{ $step }}">{{ $i + 1 }}. {{ __('engagement.form.steps.'.$step) }}</a>
            @endforeach
        </nav>

        <div>
            <section class="account-card account-section" id="step-info">
                <h2 class="pee-h2">{{ __('engagement.form.steps.info') }}</h2>
                <div class="pen-grid">
                    <div class="account-field full"><label for="f-name">{{ __('engagement.form.name') }}</label>
                        <input id="f-name" class="form-control" name="name" maxlength="150" required value="{{ old('name', $campaign->name) }}"></div>
                    <div class="account-field full"><label for="f-desc">{{ __('engagement.form.description') }}</label>
                        <textarea id="f-desc" class="form-control" name="description" rows="2" maxlength="500">{{ old('description', $campaign->description) }}</textarea></div>
                    <div class="account-field"><label for="f-cat">{{ __('engagement.form.category') }}</label>
                        <select id="f-cat" class="form-select" name="engagement_category_id" required>
                            @foreach($categories as $c)
                                <option value="{{ $c->id }}" @selected((int) old('engagement_category_id', $campaign->engagement_category_id) === $c->id)>{{ $c->name() }} — {{ __('engagement.consent.'.$c->consent_basis) }}</option>
                            @endforeach
                        </select>
                        <small class="pee-hint">{{ __('engagement.form.category_hint') }}</small></div>
                </div>
            </section>

            <section class="account-card account-section" id="step-content">
                <h2 class="pee-h2">{{ __('engagement.form.steps.content') }}</h2>
                <div class="account-field"><label for="f-tpl">{{ __('engagement.form.template') }}</label>
                    <select id="f-tpl" class="form-select" name="engagement_template_id">
                        <option value="">{{ __('engagement.form.no_template') }}</option>
                        @foreach($templates as $t)
                            @php($langs = $t->contents->whereNotNull('content')->pluck('locale')->map(fn ($l) => strtoupper($l))->implode(' · '))
                            <option value="{{ $t->id }}" @selected((int) old('engagement_template_id', $campaign->engagement_template_id) === $t->id)>{{ $t->name }} ({{ $langs ?: __('engagement.templates.not_published') }})</option>
                        @endforeach
                    </select>
                    <small class="pee-hint">{{ __('engagement.form.template_hint') }} <a href="{{ route('admin.platform-engagement.templates.index') }}">{{ __('engagement.nav.templates') }}</a></small></div>

                {{-- Business report: the period its figures cover, and when not to send it. --}}
                <div class="account-field"><label for="f-period">{{ __('engagement.form.report_period') }}</label>
                    <select id="f-period" class="form-select" name="report_period">
                        @foreach(\App\Services\PlatformEngagement\Reports\ReportPeriod::TYPES as $type)
                            <option value="{{ $type }}" @selected(old('report_period', $campaign->report_period ?: 'auto') === $type)>{{ __('engagement.report_periods.'.$type) }}</option>
                        @endforeach
                    </select>
                    <small class="pee-hint">{{ __('engagement.form.report_period_hint') }}</small></div>
                <fieldset class="account-field full"><legend class="pen-legend">{{ __('engagement.form.skip_without_data') }}</legend>
                    @php($skip = (array) old('skip_without_data', $campaign->skip_without_data ?? []))
                    <div class="pen-checks">
                        @foreach($reportFigures as $figure)
                            <label class="pen-inline"><input type="checkbox" name="skip_without_data[]" value="{{ $figure }}" @checked(in_array($figure, $skip, true))> {{ __('engagement.variables.'.$figure) }}</label>
                        @endforeach
                    </div>
                    <small class="pee-hint">{{ __('engagement.form.skip_without_data_hint') }}</small></fieldset>

                {{-- AI recommendation: replaces the rule-based {{ recommendation }} text (fallback when off or failing). --}}
                <div class="account-field full">
                    <input type="hidden" name="ai_recommendation" value="0">
                    <label class="pen-inline"><input type="checkbox" name="ai_recommendation" value="1" @checked(old('ai_recommendation', $campaign->ai_recommendation))> {{ __('engagement.form.ai_recommendation') }}</label>
                    <small class="pee-hint d-block">{{ __('engagement.form.ai_recommendation_hint') }}</small>
                    @unless($aiEnabled)<small class="pee-hint d-block">{{ __('engagement.form.ai_disabled_hint') }} <a href="{{ route('admin.platform-engagement.settings') }}">{{ __('engagement.nav.settings') }}</a></small>@endunless
                </div>
            </section>

            <section class="account-card account-section" id="step-language">
                <h2 class="pee-h2">{{ __('engagement.form.steps.language') }}</h2>
                <div class="account-field"><label for="f-locale">{{ __('engagement.form.default_locale') }}</label>
                    <select id="f-locale" class="form-select" name="default_locale">
                        @foreach(config('engagement.locales') as $l)<option value="{{ $l }}" @selected(old('default_locale', $campaign->default_locale) === $l)>{{ __('platform_emails.languages.'.$l) }}</option>@endforeach
                    </select>
                    <small class="pee-hint">{{ __('engagement.form.locale_hint') }}</small></div>
            </section>

            <section class="account-card account-section" id="step-audience">
                <h2 class="pee-h2">{{ __('engagement.form.steps.audience') }}</h2>
                @php($tr = (array) old('trigger', $campaign->trigger ?? []))
                <div class="pen-grid">
                    {{-- Lifecycle trigger: only people who just entered the stage, once per episode. --}}
                    <div class="account-field"><label for="f-trigger">{{ __('engagement.form.trigger') }}</label>
                        <select id="f-trigger" class="form-select" name="trigger[type]" data-pen-trigger>
                            <option value="none">{{ __('engagement.lifecycle_triggers.none') }}</option>
                            @foreach(\App\Services\PlatformEngagement\LifecycleTriggers::TYPES as $t)<option value="{{ $t }}" @selected(($tr['type'] ?? '') === $t)>{{ __('engagement.lifecycle_triggers.'.$t) }}</option>@endforeach
                        </select></div>
                    <div class="account-field" data-pen-show="trigger-inactive"><label for="f-tr-days">{{ __('engagement.form.trigger_days') }}</label>
                        <input id="f-tr-days" class="form-control" type="number" min="1" max="365" name="trigger[days]" value="{{ $tr['days'] ?? 7 }}"></div>
                    <div class="account-field" data-pen-show="trigger-inactive"><label for="f-tr-window">{{ __('engagement.form.trigger_window') }}</label>
                        <input id="f-tr-window" class="form-control" type="number" min="1" max="30" name="trigger[window]" value="{{ $tr['window'] ?? 7 }}"></div>
                    <div class="account-field" data-pen-show="trigger-upgrade"><label for="f-tr-after">{{ __('engagement.form.trigger_after_days') }}</label>
                        <input id="f-tr-after" class="form-control" type="number" min="0" max="365" name="trigger[after_days]" value="{{ $tr['after_days'] ?? 14 }}"></div>
                    <p class="pee-hint full">{{ __('engagement.form.trigger_hint') }}</p>
                    <p class="pee-hint full">{{ __('engagement.form.trigger_transactional_hint') }}</p>
                    <div class="account-field"><label for="f-mode">{{ __('engagement.form.recipients') }}</label>
                        <select id="f-mode" class="form-select" name="recipient_mode">
                            @foreach(\App\Models\PlatformEngagement\EngagementCampaign::RECIPIENT_MODES as $m)<option value="{{ $m }}" @selected(old('recipient_mode', $campaign->recipient_mode) === $m)>{{ __('engagement.recipient_modes.'.$m) }}</option>@endforeach
                        </select></div>
                    <div class="account-field"><label for="f-plan">{{ __('engagement.form.plan') }}</label>
                        <select id="f-plan" class="form-select" name="audience[plan]" data-pen-plan>
                            @foreach(\App\Services\PlatformEngagement\AudienceResolver::PLANS as $p)<option value="{{ $p }}" @selected(($a['plan'] ?? 'all') === $p)>{{ __('engagement.audience.plans.'.$p) }}</option>@endforeach
                        </select></div>
                    <div class="account-field full" data-pen-show="plans">
                        <label>{{ __('engagement.form.bundles') }}</label>
                        <div class="pen-days">
                            @foreach($bundles as $b)<label><input type="checkbox" name="audience[bundle_ids][]" value="{{ $b->id }}" @checked(in_array($b->id, $a['bundle_ids'] ?? []))> {{ app()->getLocale() === 'ar' ? ($b->name_ar ?: $b->name_en) : $b->name_en }}</label>@endforeach
                        </div></div>
                    <div class="account-field"><label for="f-active">{{ __('engagement.form.active_within') }}</label>
                        <input id="f-active" class="form-control" type="number" min="1" max="365" name="audience[active_within_days]" value="{{ $a['active_within_days'] ?? '' }}"></div>
                    <div class="account-field"><label for="f-inactive">{{ __('engagement.form.inactive_for') }}</label>
                        <input id="f-inactive" class="form-control" type="number" min="1" max="365" name="audience[inactive_for_days]" value="{{ $a['inactive_for_days'] ?? '' }}"></div>
                    <p class="pee-hint full">{{ __('engagement.form.activity_hint') }}</p>
                    <div class="account-field"><label for="f-segment">{{ __('engagement.form.segment') }}</label>
                        <select id="f-segment" class="form-select" name="audience[segment_id]">
                            <option value="">{{ __('engagement.form.no_segment') }}</option>
                            @foreach($segments as $sg)<option value="{{ $sg->id }}" @selected((int) ($a['segment_id'] ?? 0) === $sg->id)>{{ $sg->name }}</option>@endforeach
                        </select>
                        <small class="pee-hint">{{ __('engagement.form.segment_hint') }} <a href="{{ route('admin.platform-engagement.segments.index') }}">{{ __('engagement.nav.segments') }}</a></small></div>
                    <div class="full pen-estimate" data-pen-estimate>
                        <button type="button" class="btn btn-outline-primary btn-sm" data-pen-estimate-btn>{{ __('engagement.form.estimate') }}</button>
                        <div data-pen-estimate-out class="mt-2"></div>
                    </div>
                </div>
            </section>

            <section class="account-card account-section" id="step-schedule">
                <h2 class="pee-h2">{{ __('engagement.form.steps.schedule') }}</h2>
                <div class="pen-grid">
                    <div class="account-field"><label for="f-type">{{ __('engagement.form.repeat') }}</label>
                        <select id="f-type" class="form-select" name="schedule[type]" data-pen-type>
                            @foreach(\App\Services\PlatformEngagement\ScheduleCalculator::TYPES as $t)<option value="{{ $t }}" @selected(($s['type'] ?? 'weekly') === $t)>{{ __('engagement.schedule.types.'.$t) }}</option>@endforeach
                        </select></div>
                    <div class="account-field" data-pen-show="weekly monthly interval"><label for="f-time">{{ __('engagement.form.time') }}</label>
                        <input id="f-time" class="form-control" type="time" name="schedule[time]" value="{{ $s['time'] ?? '09:00' }}"></div>
                    <div class="account-field full" data-pen-show="weekly"><label>{{ __('engagement.form.days') }}</label>
                        <div class="pen-days">
                            @foreach(__('engagement.days') as $d => $label)<label><input type="checkbox" name="schedule[days][]" value="{{ $d }}" @checked(in_array($d, $s['days'] ?? [0]))> {{ $label }}</label>@endforeach
                        </div></div>
                    <div class="account-field" data-pen-show="monthly"><label for="f-day">{{ __('engagement.form.month_day') }}</label>
                        <select id="f-day" class="form-select" name="schedule[day]">
                            <option value="first" @selected(($s['day'] ?? 'first') === 'first')>{{ __('engagement.schedule.first_day') }}</option>
                            <option value="last" @selected(($s['day'] ?? '') === 'last')>{{ __('engagement.schedule.last_day') }}</option>
                            @for($d = 1; $d <= 31; $d++)<option value="{{ $d }}" @selected((string) ($s['day'] ?? '') === (string) $d)>{{ __('engagement.schedule.day_n', ['n' => $d]) }}</option>@endfor
                        </select>
                        <small class="pee-hint">{{ __('engagement.form.month_day_hint') }}</small></div>
                    <div class="account-field" data-pen-show="once"><label for="f-at">{{ __('engagement.form.at') }}</label>
                        <input id="f-at" class="form-control" name="schedule[at]" placeholder="2026-12-20 10:00" pattern="\d{4}-\d{2}-\d{2} \d{2}:\d{2}" value="{{ $s['at'] ?? '' }}" dir="ltr"></div>
                    <div class="account-field" data-pen-show="interval"><label>{{ __('engagement.form.every') }}</label>
                        <div class="pen-inline"><input class="form-control" type="number" min="1" max="365" name="schedule[every]" value="{{ $s['every'] ?? 2 }}">
                            <select class="form-select" name="schedule[unit]">@foreach(['days', 'weeks'] as $u)<option value="{{ $u }}" @selected(($s['unit'] ?? 'weeks') === $u)>{{ __('engagement.schedule.units.'.$u) }}</option>@endforeach</select></div></div>
                    <div class="account-field"><label for="f-tz">{{ __('engagement.form.timezone') }}</label>
                        <select id="f-tz" class="form-select" name="timezone">@foreach($timezones as $zone)<option value="{{ $zone }}" @selected($tz === $zone)>{{ $zone }}</option>@endforeach</select></div>
                    <div class="account-field"><label for="f-sendmode">{{ __('engagement.form.send_mode') }}</label>
                        <select id="f-sendmode" class="form-select" name="send_mode">@foreach(\App\Models\PlatformEngagement\EngagementCampaign::SEND_MODES as $m)<option value="{{ $m }}" @selected(old('send_mode', $campaign->send_mode) === $m)>{{ __('engagement.send_modes.'.$m) }}</option>@endforeach</select></div>
                    <div class="account-field"><label for="f-start">{{ __('engagement.form.starts_at') }}</label>
                        <input id="f-start" class="form-control" type="datetime-local" name="starts_at" value="{{ old('starts_at', $local($campaign->starts_at)) }}"></div>
                    <div class="account-field"><label for="f-end">{{ __('engagement.form.ends_at') }}</label>
                        <input id="f-end" class="form-control" type="datetime-local" name="ends_at" value="{{ old('ends_at', $local($campaign->ends_at)) }}"></div>
                    <div class="account-field"><label for="f-catch">{{ __('engagement.form.catch_up') }}</label>
                        <input id="f-catch" class="form-control" type="number" min="0" max="168" name="catch_up_hours" value="{{ old('catch_up_hours', $campaign->catch_up_hours) }}">
                        <small class="pee-hint">{{ __('engagement.form.catch_up_hint') }}</small></div>
                    <div class="full pen-estimate"><b class="d-block mb-1" style="font-size:13px">{{ __('engagement.form.next_runs') }}</b><div data-pen-upcoming>—</div></div>
                </div>
            </section>

            <section class="account-card account-section" id="step-sending">
                <h2 class="pee-h2">{{ __('engagement.form.steps.sending') }}</h2>
                <div class="pen-grid">
                    <div class="account-field"><label for="f-sname">{{ __('engagement.form.sender_name') }}</label>
                        <input id="f-sname" class="form-control" name="sender_name" maxlength="120" value="{{ old('sender_name', $campaign->sender_name) }}" placeholder="Socialeaz"></div>
                    <div class="account-field"><label for="f-semail">{{ __('engagement.form.sender_email') }}</label>
                        <select id="f-semail" class="form-select" name="sender_email">
                            <option value="">{{ __('engagement.form.default_sender') }}</option>
                            @foreach($senders as $email)<option value="{{ $email }}" @selected(old('sender_email', $campaign->sender_email) === $email)>{{ $email }}</option>@endforeach
                        </select></div>
                    <div class="account-field full"><label class="pen-inline"><input type="hidden" name="ignore_caps" value="0"><input type="checkbox" name="ignore_caps" value="1" @checked(old('ignore_caps', $campaign->ignore_caps))> {{ __('engagement.form.ignore_caps') }}</label>
                        <small class="pee-hint">{{ __('engagement.form.ignore_caps_hint') }}</small></div>
                </div>
            </section>

            <div class="account-card pee-actions">
                <span class="pee-state">{{ __('engagement.form.saved_as_draft') }}</span>
                <div class="pee-buttons">
                    <a class="btn btn-light" href="{{ $campaign->exists ? route('admin.platform-engagement.campaigns.show', $campaign) : route('admin.platform-engagement.campaigns.index') }}">{{ __('engagement.actions.cancel') }}</a>
                    <button class="btn btn-primary" type="submit">{{ __('engagement.actions.save') }}</button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
// The layout mounts Vue on #app, which re-creates this markup after inline scripts run: so nothing
// is cached here - events are delegated from document and elements are looked up when used.
(function () {
    function form() { return document.getElementById('pen-campaign'); }
    if (!form()) return;
    function toggle() {
        var f = form();
        var type = f.querySelector('[data-pen-type]').value, plan = f.querySelector('[data-pen-plan]').value,
            trigger = 'trigger-' + f.querySelector('[data-pen-trigger]').value;
        f.querySelectorAll('[data-pen-show]').forEach(function (el) {
            var keys = el.getAttribute('data-pen-show').split(' ');
            el.style.display = (keys.indexOf(type) !== -1 || keys.indexOf(plan) !== -1 || keys.indexOf(trigger) !== -1) ? '' : 'none';
        });
    }
    var timer;
    function estimate(withAudience) {
        var data = new FormData(form());
        data.delete('_method');
        var out = function () { return form().querySelector('[data-pen-estimate-out]'); }, upcomingEl = function () { return form().querySelector('[data-pen-upcoming]'); };
        if (withAudience) out().textContent = @json(__('engagement.form.counting'));
        fetch(@json(route('admin.platform-engagement.campaigns.estimate')), { method: 'POST', body: data, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
            .then(function (res) {
                var upcoming = upcomingEl(), box = out();
                if (!res.ok) { var msg = res.j.errors ? Object.values(res.j.errors).flat().join(' ') : (res.j.message || 'Error'); upcoming.textContent = msg; if (withAudience) box.textContent = msg; return; }
                upcoming.innerHTML = '';
                res.j.upcoming.forEach(function (u) { var d = document.createElement('div'); d.textContent = u; upcoming.appendChild(d); });
                if (!res.j.upcoming.length) upcoming.textContent = @json(__('engagement.errors.no_future_run'));
                if (withAudience) {
                    box.innerHTML = '';
                    var b = document.createElement('div'); b.innerHTML = '<b></b> ' + @json(__('engagement.form.will_receive'));
                    b.querySelector('b').textContent = res.j.eligible; box.appendChild(b);
                    Object.keys(res.j.excluded).forEach(function (k) { var d = document.createElement('div'); d.className = 'pee-hint'; d.textContent = k + ': ' + res.j.excluded[k]; box.appendChild(d); });
                }
            }).catch(function () { if (withAudience) out().textContent = 'Error'; });
    }
    document.addEventListener('change', function (e) {
        if (!e.target.closest('#pen-campaign')) return;
        toggle(); clearTimeout(timer); timer = setTimeout(function () { estimate(false); }, 400);
    });
    document.addEventListener('click', function (e) { if (e.target.closest('#pen-campaign [data-pen-estimate-btn]')) estimate(true); });
    function init() { toggle(); estimate(false); }
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', init) : init();
})();
</script>
@endpush
