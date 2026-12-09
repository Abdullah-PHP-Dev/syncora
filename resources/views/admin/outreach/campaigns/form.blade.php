@extends('layouts.app')
@section('title', ($campaign->exists ? $campaign->name : __('outreach.campaigns.new')).' · '.__('outreach.title'))
@include('admin.outreach._head')

@php
    $a = old('audience', $campaign->audience ?? ['lists' => [], 'filters' => []]);
    $f = (array) ($a['filters'] ?? []);
    $tz = old('timezone', $campaign->timezone);
@endphp

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => $campaign->exists ? __('outreach.campaigns.edit', ['name' => $campaign->name]) : __('outreach.campaigns.new')])

    <form method="POST" action="{{ $campaign->exists ? route('admin.outreach.campaigns.update', $campaign) : route('admin.outreach.campaigns.store') }}" class="pen-form" id="out-campaign">
        @csrf
        @if($campaign->exists) @method('PUT') @endif

        <nav class="pen-steps" aria-label="{{ __('outreach.campaigns.title') }}">
            @foreach(['details', 'audience', 'content', 'sender', 'schedule'] as $i => $step)
                <a href="#step-{{ $step }}">{{ $i + 1 }}. {{ __('outreach.campaigns.steps.'.$step) }}</a>
            @endforeach
        </nav>

        <div>
            <section class="account-card account-section" id="step-details">
                <h2 class="pee-h2">1. {{ __('outreach.campaigns.steps.details') }}</h2>
                <div class="pen-grid">
                    <div class="account-field full"><label for="f-name">{{ __('outreach.campaigns.name') }}</label>
                        <input id="f-name" class="form-control" name="name" maxlength="150" required value="{{ old('name', $campaign->name) }}"></div>
                    <div class="account-field full"><label for="f-desc">{{ __('outreach.campaigns.description') }}</label>
                        <textarea id="f-desc" class="form-control" name="description" rows="2" maxlength="500">{{ old('description', $campaign->description) }}</textarea></div>
                </div>
            </section>

            <section class="account-card account-section" id="step-audience">
                <h2 class="pee-h2">2. {{ __('outreach.campaigns.steps.audience') }}</h2>
                <fieldset class="account-field full"><legend class="pen-legend">{{ __('outreach.campaigns.lists') }}</legend>
                    <div class="pen-checks">
                        @forelse($lists as $l)
                            <label class="pen-inline"><input type="checkbox" name="audience[lists][]" value="{{ $l->id }}" data-out-aud @checked(in_array($l->id, (array) ($a['lists'] ?? [])))> {{ $l->name }} <small class="out-muted">({{ number_format($l->contacts_count) }})</small></label>
                        @empty
                            <span class="out-muted">—</span>
                        @endforelse
                    </div>
                    <small class="pee-hint">{{ __('outreach.campaigns.lists_hint') }}</small></fieldset>
                <fieldset class="account-field full"><legend class="pen-legend">{{ __('outreach.campaigns.filters') }}</legend>
                    <div class="pen-grid">
                        <div class="account-field"><label for="a-loc">{{ __('outreach.campaigns.filter_location') }}</label>
                            <input id="a-loc" class="form-control" name="audience[filters][location]" maxlength="100" value="{{ $f['location'] ?? '' }}" data-out-aud></div>
                        <div class="account-field"><label for="a-imp">{{ __('outreach.campaigns.filter_import') }}</label>
                            <select id="a-imp" class="form-select" name="audience[filters][import_id]" data-out-aud><option value="">{{ __('outreach.campaigns.any_import') }}</option>
                                @foreach($imports as $i)<option value="{{ $i->id }}" @selected((int) ($f['import_id'] ?? 0) === $i->id)>#{{ $i->id }} · {{ \Illuminate\Support\Str::limit($i->file_name, 40) }}</option>@endforeach</select></div>
                        <div class="account-field"><label for="a-from">{{ __('outreach.campaigns.created_from') }}</label>
                            <input id="a-from" class="form-control" type="date" name="audience[filters][created_from]" value="{{ $f['created_from'] ?? '' }}" data-out-aud></div>
                        <div class="account-field"><label for="a-to">{{ __('outreach.campaigns.created_to') }}</label>
                            <input id="a-to" class="form-control" type="date" name="audience[filters][created_to]" value="{{ $f['created_to'] ?? '' }}" data-out-aud></div>
                        <div class="account-field full">
                            <label class="pen-inline"><input type="checkbox" name="audience[filters][has_website]" value="1" data-out-aud @checked(! empty($f['has_website']))> {{ __('outreach.campaigns.filter_website') }}</label>
                            <label class="pen-inline"><input type="checkbox" name="audience[filters][has_phone]" value="1" data-out-aud @checked(! empty($f['has_phone']))> {{ __('outreach.campaigns.filter_phone') }}</label>
                        </div>
                    </div>
                </fieldset>
                <div class="pen-estimate out-estimate" data-out-estimate="{{ route('admin.outreach.campaigns.estimate') }}" data-template="{{ __('outreach.campaigns.estimate', ['eligible' => '__E__', 'total' => '__T__']) }}">
                    <b data-out-estimate-text>{{ __('outreach.campaigns.estimate', ['eligible' => number_format($estimate['eligible']), 'total' => number_format($estimate['total'])]) }}</b>
                    <small class="pee-hint d-block">{{ __('outreach.campaigns.estimate_hint') }}</small>
                </div>
            </section>

            <section class="account-card account-section" id="step-content">
                <h2 class="pee-h2">3. {{ __('outreach.campaigns.steps.content') }}</h2>
                <div class="pen-grid">
                    <div class="account-field"><label for="f-tpl">{{ __('outreach.campaigns.template') }}</label>
                        <select id="f-tpl" class="form-select" name="engagement_template_id">
                            <option value="">{{ __('outreach.campaigns.no_template') }}</option>
                            @foreach($templates as $t)
                                @php($langs = $t->contents->whereNotNull('content')->pluck('locale')->map(fn ($l) => strtoupper($l))->implode(' · '))
                                <option value="{{ $t->id }}" @selected((int) old('engagement_template_id', $campaign->engagement_template_id) === $t->id)>{{ $t->name }} ({{ $langs ?: __('outreach.campaigns.not_published') }})</option>
                            @endforeach
                        </select>
                        <small class="pee-hint">{{ __('outreach.campaigns.template_hint') }} <a href="{{ route('admin.platform-engagement.templates.index') }}">{{ __('outreach.campaigns.manage_templates') }}</a></small></div>
                    <div class="account-field"><label for="f-locale">{{ __('outreach.campaigns.language') }}</label>
                        <select id="f-locale" class="form-select" name="locale">
                            @foreach(config('outreach.locales') as $l)<option value="{{ $l }}" @selected(old('locale', $campaign->locale) === $l)>{{ __('platform_emails.languages.'.$l) }}</option>@endforeach
                        </select></div>
                    <div class="account-field full"><label for="f-subject">{{ __('outreach.campaigns.subject') }}</label>
                        <input id="f-subject" class="form-control" name="subject" maxlength="200" value="{{ old('subject', $campaign->subject) }}">
                        <small class="pee-hint">{{ __('outreach.campaigns.subject_hint') }}</small></div>
                    <div class="account-field full"><label for="f-pre">{{ __('outreach.campaigns.preheader') }}</label>
                        <input id="f-pre" class="form-control" name="preheader" maxlength="200" value="{{ old('preheader', $campaign->preheader) }}">
                        <small class="pee-hint">{{ __('outreach.campaigns.preheader_hint') }}</small></div>
                </div>
            </section>

            <section class="account-card account-section" id="step-sender">
                <h2 class="pee-h2">4. {{ __('outreach.campaigns.steps.sender') }}</h2>
                @if(! $senders)<div class="pen-warn">{{ __('outreach.campaigns.no_senders') }}</div>@endif
                <div class="pen-grid">
                    <div class="account-field"><label for="f-sname">{{ __('outreach.campaigns.sender_name') }}</label>
                        <input id="f-sname" class="form-control" name="sender_name" maxlength="120" value="{{ old('sender_name', $campaign->sender_name) }}"></div>
                    <div class="account-field"><label for="f-semail">{{ __('outreach.campaigns.sender_email') }}</label>
                        <select id="f-semail" class="form-select" name="sender_email" dir="ltr">
                            @foreach($senders as $s)<option value="{{ $s }}" @selected(mb_strtolower((string) old('sender_email', $campaign->sender_email)) === $s)>{{ $s }}</option>@endforeach
                            @if(! $senders)<option value="">—</option>@endif
                        </select>
                        <small class="pee-hint">{{ __('outreach.campaigns.sender_hint') }}</small></div>
                    <div class="account-field"><label for="f-reply">{{ __('outreach.campaigns.reply_to') }}</label>
                        <input id="f-reply" class="form-control" type="email" dir="ltr" name="reply_to" maxlength="191" value="{{ old('reply_to', $campaign->reply_to) }}">
                        <small class="pee-hint">{{ __('outreach.campaigns.reply_to_hint') }}</small></div>
                </div>
            </section>

            <section class="account-card account-section" id="step-schedule">
                <h2 class="pee-h2">5. {{ __('outreach.campaigns.steps.schedule') }}</h2>
                <div class="pen-grid">
                    <div class="account-field"><label for="f-at">{{ __('outreach.campaigns.send_at') }}</label>
                        <input id="f-at" class="form-control" type="datetime-local" name="send_at" value="{{ old('send_at', $campaign->scheduled_at?->setTimezone($campaign->timezone)->format('Y-m-d\TH:i')) }}">
                        <small class="pee-hint">{{ __('outreach.campaigns.send_at_hint') }}</small></div>
                    <div class="account-field"><label for="f-tz">{{ __('outreach.campaigns.timezone') }}</label>
                        <select id="f-tz" class="form-select" name="timezone">
                            @foreach(\DateTimeZone::listIdentifiers() as $zone)<option value="{{ $zone }}" @selected($tz === $zone)>{{ $zone }}</option>@endforeach
                        </select></div>
                </div>
            </section>

            <div class="pen-actions out-form-actions">
                <button class="btn btn-primary" type="submit"><i class="bx bx-save" aria-hidden="true"></i> {{ __('outreach.campaigns.save') }}</button>
                <a class="btn btn-light" href="{{ $campaign->exists ? route('admin.outreach.campaigns.show', $campaign) : route('admin.outreach.campaigns.index') }}">{{ __('outreach.campaigns.cancel') }}</a>
            </div>
        </div>
    </form>
</div>

@push('scripts')
<script>
// Live audience count. Delegated from document (the page sits inside the Vue #app).
(function () {
    if (window.__outEstimate) return; window.__outEstimate = true;
    var timer = null;
    var refresh = function () {
        var box = document.querySelector('[data-out-estimate]'), form = document.getElementById('out-campaign');
        if (!box || !form) return;
        var data = new FormData(form);
        data.delete('_method');
        fetch(box.getAttribute('data-out-estimate'), { method: 'POST', body: data, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (e) {
                if (!e) return;
                var fmt = new Intl.NumberFormat(document.documentElement.lang || 'en');
                box.querySelector('[data-out-estimate-text]').textContent = box.getAttribute('data-template').replace('__E__', fmt.format(e.eligible)).replace('__T__', fmt.format(e.total));
            }).catch(function () {});
    };
    var schedule = function (e) { if (e.target.matches && e.target.matches('[data-out-aud]')) { clearTimeout(timer); timer = setTimeout(refresh, 400); } };
    document.addEventListener('change', schedule);
    document.addEventListener('input', schedule);
})();
</script>
@endpush
@endsection
