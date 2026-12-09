@extends('layouts.app')
@section('title', $import->file_name.' · '.__('outreach.title'))
@include('admin.outreach._head')

@php($counts = ['total' => $import->total_rows, 'valid' => $import->valid_rows, 'existing' => $import->existing_rows, 'invalid' => $import->invalid_rows,
    'duplicate' => $import->duplicate_rows, 'suppressed' => $import->suppressed_rows, 'registered' => $import->registered_rows])
@php($todo = $import->valid_rows + $import->existing_rows)

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => $import->file_name, 'intro' => '#'.$import->id.' · '.($import->creator?->name ?? '—').' · '.$import->created_at->format('Y-m-d H:i')])

    {{-- Workflow steps --}}
    @php($stage = match ($import->status) { 'analyzing' => 1, 'previewed', 'failed' => 2, 'queued', 'processing' => 3, default => 4 })
    <ol class="out-stepper" aria-label="{{ __('outreach.imports.title') }}">
        @foreach([__('outreach.imports.upload_title'), __('outreach.imports.summary'), __('outreach.imports.confirm_title'), __('outreach.imports.result')] as $n => $label)
            <li @class(['done' => $stage > $n + 1, 'current' => $stage === $n + 1])><span>{{ $n + 1 }}</span>{{ $label }}</li>
        @endforeach
    </ol>

    @if($import->isRunning())
        <section class="account-card account-section out-progress" data-out-poll="{{ route('admin.outreach.imports.status', $import) }}" data-status="{{ $import->status }}">
            <div class="out-progress-head"><b>{{ __('outreach.imports.'.($import->status === 'analyzing' ? 'analyzing' : ($import->status === 'queued' ? 'queued' : 'processing'))) }}</b>
                @if($import->status !== 'analyzing')<span data-out-pct>{{ __('outreach.imports.progress', ['pct' => $import->progress()]) }}</span>@endif</div>
            <div class="out-bar @if($import->status === 'analyzing') is-indeterminate @endif" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $import->progress() }}"><i style="width: {{ $import->status === 'analyzing' ? 35 : max(3, $import->progress()) }}%"></i></div>
            @if($import->status === 'analyzing' && $import->updated_at->lt(now()->subMinute()))
                <p class="pee-hint">{{ \App\Services\Outreach\Import\ContactImporter::queued() ? __('outreach.imports.no_worker', ['queue' => config('outreach.queue')]) : __('outreach.imports.no_scheduler') }}</p>
            @endif
            @if($import->status !== 'analyzing' && $import->heartbeat_at && $import->heartbeat_at->lt(now()->subMinutes(2)))
                <p class="pee-hint">{{ __('outreach.imports.stalled') }}</p>
                <form method="POST" action="{{ route('admin.outreach.imports.resume', $import) }}">@csrf<button class="btn btn-light btn-sm">{{ __('outreach.imports.resume') }}</button></form>
            @endif
        </section>
    @endif

    @if($import->status === 'failed' && $import->error)
        <div class="pen-warn">{{ __('outreach.imports.errors.'.$import->error) }}</div>
    @endif

    @if($import->total_rows || $import->status === 'completed')
    <section class="out-kpis out-kpis-sm" aria-label="{{ __('outreach.imports.summary') }}">
        @foreach($counts as $k => $v)
            <a href="{{ $k === 'total' ? request()->url() : request()->fullUrlWithQuery(['rows' => $k]) }}" @class(['out-kpi', 'is-ok' => $k === 'valid' && $v, 'is-bad' => $k === 'invalid' && $v, 'active' => ($tab ?? null) === $k])>
                <b>{{ number_format($v) }}</b><span>{{ __('outreach.imports.counts.'.$k) }}</span></a>
        @endforeach
        @if(in_array($import->status, ['completed', 'processing', 'queued']))
            @foreach(['imported' => $import->imported_rows, 'updated' => $import->updated_rows, 'skipped' => $import->skipped_rows] as $k => $v)
                <div class="out-kpi {{ $k === 'imported' ? 'is-ok' : '' }}"><b>{{ number_format($v) }}</b><span>{{ __('outreach.imports.counts.'.$k) }}</span></div>
            @endforeach
        @endif
    </section>
    @endif

    @if($import->status === 'completed')
        <div class="pen-note out-done"><b>{{ __('outreach.imports.done') }}</b>
            <a href="{{ route('admin.outreach.contacts.index', ['import' => $import->id]) }}">{{ __('outreach.imports.view_contacts') }}</a>
            @if($import->list) · {{ __('outreach.columns.list') }}: <a href="{{ route('admin.outreach.contacts.index', ['list' => $import->list->id]) }}">{{ $import->list->name }}</a>@endif
            @if($import->preSkipped() + $import->skipped_rows)
                @can('outreach.export') · <a href="{{ route('admin.outreach.imports.report', $import) }}"><i class="bx bx-download" aria-hidden="true"></i> {{ __('outreach.imports.report') }}</a>@endcan
            @endif
        </div>
    @endif

    {{-- Column mapping (re-analyze) --}}
    @if(in_array($import->status, ['previewed', 'failed']) && $import->headers)
    <details class="account-card account-section" @if(! isset($import->mapping['email'])) open @endif>
        <summary class="pee-h2 pen-summary"><span><i class="bx bx-columns" aria-hidden="true"></i> {{ __('outreach.imports.mapping_title') }}</span></summary>
        <p class="pee-hint">{{ __('outreach.imports.mapping_hint') }}</p>
        <form method="POST" action="{{ route('admin.outreach.imports.remap', $import) }}" class="out-mapping">
            @csrf
            @foreach(\App\Models\Outreach\ExternalContactImport::FIELDS as $field)
                <div class="account-field"><label for="map-{{ $field }}">{{ __('outreach.fields.'.$field) }}@if($field === 'email') <span class="out-req">*</span>@endif</label>
                    <select id="map-{{ $field }}" class="form-select" name="mapping[{{ $field }}]" @if($field === 'email') required @endif>
                        <option value="">{{ __('outreach.imports.not_mapped') }}</option>
                        @foreach($import->headers as $i => $h)<option value="{{ $i }}" @selected(isset($import->mapping[$field]) && (int) $import->mapping[$field] === $i)>{{ $h !== '' ? $h : '#'.($i + 1) }}</option>@endforeach
                    </select></div>
            @endforeach
            <div class="account-field"><button class="btn btn-outline-primary" type="submit"><i class="bx bx-refresh" aria-hidden="true"></i> {{ __('outreach.imports.reanalyze') }}</button></div>
        </form>
    </details>
    @endif

    {{-- Preview rows --}}
    @if($rows->isNotEmpty() || ($import->status === 'previewed'))
    <section class="account-card">
        <div class="out-card-head">
            <h2 class="pee-h2"><i class="bx bx-table" aria-hidden="true"></i>{{ __('outreach.imports.preview_title') }}</h2>
            <nav class="pe-tabs out-row-tabs">
                @foreach(['all' => null, 'valid' => 'valid', 'existing' => 'existing', 'invalid' => 'invalid', 'duplicate' => 'duplicate', 'suppressed' => 'suppressed', 'registered' => 'registered'] as $label => $q)
                    @if($q === null || ($counts[$q] ?? 0) > 0)
                        <a href="{{ $q ? request()->fullUrlWithQuery(['rows' => $q]) : request()->url() }}" @class(['active' => ($tab ?? null) === $q])>{{ __('outreach.imports.groups.'.$label) }}</a>
                    @endif
                @endforeach
            </nav>
        </div>
        <p class="pee-hint out-pad">{{ __('outreach.imports.preview_hint') }}</p>
        @if($rows->isEmpty())
            <div class="pe-empty">—</div>
        @else
        <div class="table-responsive">
        <table class="pe-table out-table">
            <thead><tr><th>{{ __('outreach.columns.row') }}</th>@foreach(\App\Models\Outreach\ExternalContactImport::FIELDS as $f)<th>{{ __('outreach.fields.'.$f) }}</th>@endforeach<th>{{ __('outreach.columns.status') }}</th></tr></thead>
            <tbody>
            @foreach($rows as $r)
                <tr @class(['out-row-bad' => in_array($r->status, ['invalid'])])>
                    <td>{{ $r->row_number }}</td>
                    <td dir="ltr">{{ $r->email ?? $r->raw_email ?? '—' }}</td><td>{{ $r->name ?? '—' }}</td><td dir="ltr">{{ $r->website ?? '—' }}</td>
                    <td dir="ltr">{{ $r->phone ?? '—' }}</td><td>{{ $r->location ?? '—' }}</td>
                    <td><span class="pe-badge {{ ['valid' => 'on', 'imported' => 'on', 'existing' => 'custom', 'updated' => 'custom', 'invalid' => 'off'][$r->status] ?? 'default' }}">{{ \Illuminate\Support\Facades\Lang::has('outreach.imports.groups.'.$r->status) ? __('outreach.imports.groups.'.$r->status) : __('outreach.imports.counts.'.$r->status) }}</span>
                        @if($r->error)<small>{{ __('outreach.imports.reasons.'.$r->error) }}</small>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
        @if($import->preSkipped() && $import->status === 'previewed')
            @can('outreach.export')<p class="out-pad"><a href="{{ route('admin.outreach.imports.report', $import) }}"><i class="bx bx-download" aria-hidden="true"></i> {{ __('outreach.imports.report') }}</a></p>@endcan
        @endif
    </section>
    @endif

    {{-- Confirmation: list, legal basis, source, existing-contact policy, attestation --}}
    @if($import->status === 'previewed')
    @can('outreach.import')
    <section class="account-card account-section">
        <h2 class="pee-h2"><i class="bx bx-check-shield" aria-hidden="true"></i>{{ __('outreach.imports.confirm_title') }}</h2>
        @if($todo === 0)
            <div class="pen-warn">{{ __('outreach.imports.nothing_to_import') }}</div>
        @endif
        <form method="POST" action="{{ route('admin.outreach.imports.confirm', $import) }}" class="pen-grid out-grid">
            @csrf
            <div class="account-field"><label for="ic-list">{{ __('outreach.imports.list') }}</label>
                <select id="ic-list" class="form-select" name="list_id"><option value="">{{ __('outreach.imports.no_list') }}</option>
                    @foreach($lists as $l)<option value="{{ $l->id }}" @selected((int) old('list_id') === $l->id)>{{ $l->name }}</option>@endforeach</select></div>
            <div class="account-field"><label for="ic-new">{{ __('outreach.imports.new_list') }}</label>
                <input id="ic-new" class="form-control" name="new_list" maxlength="150" value="{{ old('new_list', pathinfo($import->file_name, PATHINFO_FILENAME)) }}" placeholder="{{ __('outreach.imports.new_list_placeholder') }}"></div>
            <fieldset class="account-field full"><legend class="pen-legend">{{ __('outreach.imports.legal_basis') }}</legend>
                <div class="out-choices">
                    @foreach(config('outreach.legal_bases') as $b)
                        <label class="out-choice"><input type="radio" name="legal_basis" value="{{ $b }}" @checked(old('legal_basis', 'consent') === $b) required>
                            <span><b>{{ __('outreach.bases.'.$b) }}</b>@if(in_array($b, config('outreach.eligible_bases'), true))<em class="pen-chip">{{ __('outreach.contacts.eligible_badge') }}</em>@endif<small>{{ __('outreach.bases_hint.'.$b) }}</small></span></label>
                    @endforeach
                </div></fieldset>
            <div class="account-field full"><label for="ic-src">{{ __('outreach.imports.consent_source') }} <span class="out-req">*</span></label>
                <input id="ic-src" class="form-control" name="consent_source" maxlength="255" required value="{{ old('consent_source') }}" placeholder="{{ __('outreach.imports.consent_source_placeholder') }}"></div>
            <div class="account-field"><label for="ic-at">{{ __('outreach.imports.consent_at') }}</label>
                <input id="ic-at" class="form-control" type="date" name="consent_at" max="{{ now()->toDateString() }}" value="{{ old('consent_at') }}"></div>
            <fieldset class="account-field"><legend class="pen-legend">{{ __('outreach.imports.existing') }}</legend>
                @foreach(__('outreach.imports.existing_options') as $k => $label)
                    <label class="pen-inline d-block"><input type="radio" name="existing" value="{{ $k }}" @checked(old('existing', 'skip') === $k)> {{ $label }}</label>
                @endforeach
                <small class="pee-hint">{{ __('outreach.imports.existing_hint') }}</small></fieldset>
            <div class="account-field full"><label class="pen-inline out-attest"><input type="checkbox" name="attest" value="1" required> {{ __('outreach.imports.attest') }}</label></div>
            <div class="account-field full pen-actions">
                <button class="btn btn-primary" type="submit" @disabled($todo === 0)><i class="bx bx-import" aria-hidden="true"></i> {{ __('outreach.imports.confirm', ['n' => number_format($todo)]) }}</button>
            </div>
        </form>
        <form method="POST" action="{{ route('admin.outreach.imports.cancel', $import) }}" data-confirm="{{ __('outreach.imports.confirm_cancel') }}" data-confirm-danger class="out-cancel">@csrf
            <button class="btn btn-light btn-sm text-danger">{{ __('outreach.imports.cancel') }}</button></form>
    </section>
    @endcan
    @elseif($import->status === 'failed')
        @can('outreach.import')<form method="POST" action="{{ route('admin.outreach.imports.cancel', $import) }}">@csrf<button class="btn btn-light btn-sm">{{ __('outreach.imports.cancel') }}</button></form>@endcan
    @endif
</div>

@if($import->isRunning())
@push('scripts')
<script>
// Progress: poll the status and reload when the stage changes (analysis → preview, import → report).
(function () {
    var box = document.querySelector('[data-out-poll]');
    if (!box || window.__outPoll) return; window.__outPoll = true;
    var tick = function () {
        fetch(box.getAttribute('data-out-poll'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (s) {
                if (s.status !== box.getAttribute('data-status') || !s.running) { location.reload(); return; }
                var pct = document.querySelector('[data-out-pct]'), bar = box.querySelector('.out-bar i');
                if (pct) pct.textContent = pct.textContent.replace(/\d+%/, s.progress + '%');
                if (bar && box.getAttribute('data-status') !== 'analyzing') bar.style.width = Math.max(3, s.progress) + '%';
                setTimeout(tick, 2500);
            }).catch(function () { setTimeout(tick, 5000); });
    };
    setTimeout(tick, 1500);
})();
</script>
@endpush
@endif
@endsection
