@extends('layouts.app')
@section('title', __('outreach.nav.contacts').' · '.__('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => __('outreach.contacts.title'), 'action' => [route('admin.outreach.imports.index'), __('outreach.overview.import_cta'), 'bx-import']])

    <section class="account-card">
        <form class="pe-filters out-filters" method="GET">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('outreach.contacts.search') }}" aria-label="{{ __('outreach.contacts.search') }}">
            <select name="status" aria-label="{{ __('outreach.columns.status') }}">
                <option value="">{{ __('outreach.contacts.all_statuses') }}</option>
                @foreach(\App\Models\Outreach\ExternalContact::STATUSES as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('outreach.statuses.'.$s) }}</option>@endforeach
            </select>
            <select name="basis" aria-label="{{ __('outreach.contacts.legal_basis') }}">
                <option value="">{{ __('outreach.contacts.all_bases') }}</option>
                @foreach(config('outreach.legal_bases') as $b)<option value="{{ $b }}" @selected(($filters['basis'] ?? '') === $b)>{{ __('outreach.bases.'.$b) }}</option>@endforeach
            </select>
            <select name="eligibility" aria-label="{{ __('outreach.contacts.eligibility') }}">
                <option value="">{{ __('outreach.contacts.any_eligibility') }}</option>
                <option value="eligible" @selected(($filters['eligibility'] ?? '') === 'eligible')>{{ __('outreach.contacts.eligible') }}</option>
                <option value="excluded" @selected(($filters['eligibility'] ?? '') === 'excluded')>{{ __('outreach.contacts.excluded') }}</option>
            </select>
            <select name="list" aria-label="{{ __('outreach.columns.list') }}">
                <option value="">{{ __('outreach.contacts.all_lists') }}</option>
                @foreach($lists as $l)<option value="{{ $l->id }}" @selected((int) ($filters['list'] ?? 0) === $l->id)>{{ $l->name }}</option>@endforeach
            </select>
            <select name="import" aria-label="{{ __('outreach.columns.source') }}">
                <option value="">{{ __('outreach.contacts.all_imports') }}</option>
                @foreach($imports as $i)<option value="{{ $i->id }}" @selected((int) ($filters['import'] ?? 0) === $i->id)>#{{ $i->id }} · {{ \Illuminate\Support\Str::limit($i->file_name, 40) }}</option>@endforeach
            </select>
            <input type="text" name="location" value="{{ $filters['location'] ?? '' }}" placeholder="{{ __('outreach.contacts.location') }}" aria-label="{{ __('outreach.contacts.location') }}">
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button>
            @if($filters)<a class="btn btn-light btn-sm" href="{{ route('admin.outreach.contacts.index') }}">{{ __('platform_emails.filters.clear') }}</a>@endif
            @can('outreach.export')<a class="btn btn-light btn-sm out-push" href="{{ route('admin.outreach.contacts.export', $filters) }}"><i class="bx bx-download" aria-hidden="true"></i> {{ __('outreach.contacts.export_filtered') }}</a>@endcan
        </form>

        @can('outreach.manage')
        <form id="out-bulk" class="out-bulk" method="POST" action="{{ route('admin.outreach.contacts.bulk') }}" data-delete-confirm="{{ __('outreach.contacts.confirm_bulk_delete') }}">
            @csrf
            <span class="out-bulk-count" data-out-count data-template="{{ __('outreach.contacts.selected', ['n' => '__N__']) }}">{{ __('outreach.contacts.selected', ['n' => 0]) }}</span>
            <select name="action" aria-label="{{ __('outreach.contacts.bulk') }}" required data-out-action>
                <option value="">{{ __('outreach.contacts.bulk') }}</option>
                @foreach(__('outreach.contacts.bulk_actions') as $k => $label)
                    @if($k !== 'export' || auth()->user()->can('outreach.export'))<option value="{{ $k }}">{{ $label }}</option>@endif
                @endforeach
            </select>
            <select name="list_id" aria-label="{{ __('outreach.contacts.bulk_list') }}" data-out-list hidden>
                <option value="">{{ __('outreach.contacts.bulk_list') }}</option>
                @foreach($lists as $l)<option value="{{ $l->id }}">{{ $l->name }}</option>@endforeach
            </select>
            <button class="btn btn-primary btn-sm" type="submit" data-out-apply disabled>{{ __('outreach.contacts.apply') }}</button>
        </form>
        @endcan

        @if($contacts->isEmpty())
            <div class="pe-empty">{{ __('outreach.contacts.empty') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table out-table">
            <thead><tr>
                @can('outreach.manage')<th class="out-check"><input type="checkbox" data-out-all aria-label="{{ __('outreach.contacts.select_all') }}"></th>@endcan
                <th>{{ __('outreach.columns.contact') }}</th><th>{{ __('outreach.columns.website') }}</th><th>{{ __('outreach.columns.phone') }}</th>
                <th>{{ __('outreach.columns.location') }}</th><th>{{ __('outreach.columns.source') }}</th><th>{{ __('outreach.columns.status') }}</th>
                <th>{{ __('outreach.columns.consent') }}</th><th>{{ __('outreach.columns.created') }}</th><th><span class="visually-hidden">{{ __('outreach.columns.actions') }}</span></th>
            </tr></thead>
            <tbody>
            @foreach($contacts as $c)
                <tr>
                    @can('outreach.manage')<td class="out-check"><input type="checkbox" name="ids[]" value="{{ $c->id }}" form="out-bulk" data-out-row aria-label="{{ $c->email }}"></td>@endcan
                    <td><a class="pe-name" href="{{ route('admin.outreach.contacts.show', $c) }}"><bdi>{{ $c->name ?: '—' }}</bdi></a><small dir="ltr" class="out-email">{{ $c->email }}</small>
                        @if($c->lists->isNotEmpty())<span class="pen-chips">@foreach($c->lists->take(3) as $l)<span class="pen-chip">{{ $l->name }}</span>@endforeach</span>@endif</td>
                    <td>@if($c->website)<a href="{{ $c->website }}" target="_blank" rel="noopener noreferrer nofollow" dir="ltr" class="out-link">{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://(www\.)?#', '', $c->website), 28) }}</a>@else<span class="out-muted">—</span>@endif</td>
                    <td dir="ltr" class="out-nowrap">{{ $c->phone ?: '—' }}</td>
                    <td>{{ $c->location ?: '—' }}</td>
                    <td>@if($c->external_contact_import_id)<a href="{{ route('admin.outreach.imports.show', $c->external_contact_import_id) }}">#{{ $c->external_contact_import_id }}</a>@else{{ __('outreach.source.'.$c->source) }}@endif</td>
                    <td>@include('admin.outreach._badge', ['kind' => 'statuses', 'status' => $c->status])
                        @if($c->excluded_at)<small>{{ __('outreach.contacts.excluded_badge') }}</small>@endif
                        @if(isset($suppressed[$c->email]) && $c->status === 'active')<small>{{ __('outreach.suppression_reasons.'.$suppressed[$c->email]) }}</small>@endif</td>
                    <td>{{ __('outreach.bases.'.$c->legal_basis) }}
                        <small @class(['out-ok' => isset($eligibleIds[$c->id])])>{{ isset($eligibleIds[$c->id]) ? __('outreach.contacts.eligible_badge') : __('outreach.contacts.not_eligible') }}</small></td>
                    <td class="out-nowrap">{{ $c->created_at->format('Y-m-d') }}</td>
                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.outreach.contacts.show', $c) }}">{{ __('outreach.actions.view') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="pe-pages">{{ $contacts->links() }}</div>
        @endif
    </section>

    @can('outreach.manage')
    <details class="account-card account-section" @if($errors->any() && old('email')) open @endif>
        <summary class="pee-h2 pen-summary"><span><i class="bx bx-user-plus" aria-hidden="true"></i> {{ __('outreach.contacts.add_title') }}</span></summary>
        <form method="POST" action="{{ route('admin.outreach.contacts.store') }}" class="pen-grid out-grid">
            @csrf
            @foreach(['email' => 'email', 'name' => 'text', 'website' => 'text', 'phone' => 'tel', 'location' => 'text'] as $f => $type)
                <div class="account-field"><label for="nc-{{ $f }}">{{ __('outreach.fields.'.$f) }}@if($f === 'email') <span class="out-req">*</span>@endif</label>
                    <input id="nc-{{ $f }}" class="form-control" type="{{ $type }}" name="{{ $f }}" value="{{ old($f) }}" @if($f === 'email') required dir="ltr" @endif maxlength="{{ $f === 'website' ? 255 : 191 }}"></div>
            @endforeach
            <div class="account-field"><label for="nc-list">{{ __('outreach.contacts.list_optional') }}</label>
                <select id="nc-list" class="form-select" name="list_id"><option value="">{{ __('outreach.contacts.no_list') }}</option>
                    @foreach($lists as $l)<option value="{{ $l->id }}" @selected((int) old('list_id') === $l->id)>{{ $l->name }}</option>@endforeach</select></div>
            @include('admin.outreach.contacts._consent_fields', ['c' => null, 'id' => 'new'])
            <div class="account-field full"><button class="btn btn-primary" type="submit">{{ __('outreach.contacts.add') }}</button></div>
        </form>
    </details>
    @endcan
</div>

@push('scripts')
<script>
// Bulk selection. Delegated from document: the page sits inside the Vue #app, whose remount drops element listeners.
(function () {
    if (window.__outBulk) return; window.__outBulk = true;
    var sync = function () {
        var rows = document.querySelectorAll('[data-out-row]'), checked = document.querySelectorAll('[data-out-row]:checked');
        var count = document.querySelector('[data-out-count]'), apply = document.querySelector('[data-out-apply]'), action = document.querySelector('[data-out-action]');
        var list = document.querySelector('[data-out-list]'), all = document.querySelector('[data-out-all]');
        if (count) count.textContent = count.getAttribute('data-template').replace('__N__', checked.length);
        if (all) { all.checked = rows.length > 0 && checked.length === rows.length; all.indeterminate = checked.length > 0 && checked.length < rows.length; }
        var needsList = action && (action.value === 'add_to_list' || action.value === 'remove_from_list');
        if (list) { list.hidden = !needsList; list.required = needsList; }
        if (apply) apply.disabled = checked.length === 0 || !action || !action.value;
    };
    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-out-all]')) document.querySelectorAll('[data-out-row]').forEach(function (b) { b.checked = e.target.checked; });
        if (e.target.matches('[data-out-all], [data-out-row], [data-out-action]')) sync();
    });
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches || !form.matches('#out-bulk') || form.dataset.confirmed) return;
        var action = form.querySelector('[data-out-action]').value;
        if (action !== 'delete' && action !== 'suppress') return;
        e.preventDefault();
        var ask = window.AppDialog ? window.AppDialog.confirm({ message: form.getAttribute('data-delete-confirm'), danger: true }) : Promise.resolve(false);
        ask.then(function (ok) { if (ok) { form.dataset.confirmed = '1'; form.submit(); } });
    }, true);
    document.addEventListener('DOMContentLoaded', sync);
    sync();
})();
</script>
@endpush
@endsection
