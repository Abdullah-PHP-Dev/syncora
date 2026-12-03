@extends('layouts.app')
@section('title', ($segment->exists ? $segment->name : __('engagement.segments.new')).' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => $segment->exists ? $segment->name : __('engagement.segments.new'), 'intro' => __('engagement.segments.intro')])

    @isset($count)
        <div class="pen-note" role="status">{{ __('engagement.segments.count', ['total' => number_format($count['total']), 'reachable' => number_format($count['reachable'])]) }}</div>
    @endisset

    @php
        $rules = old('conditions') !== null ? ['match' => old('match', 'all'), 'conditions' => array_values((array) old('conditions'))] : ($segment->rules ?? ['match' => 'all', 'conditions' => []]);
        $rows = array_pad($rules['conditions'] ?? [], max(1, count($rules['conditions'] ?? [])), ['field' => '', 'op' => '', 'value' => '']);
    @endphp
    <form method="POST" action="{{ $segment->exists ? route('admin.platform-engagement.segments.update', $segment) : route('admin.platform-engagement.segments.store') }}" class="account-card account-section" data-pen-segment>
        @csrf @if($segment->exists) @method('PUT') @endif
        <div class="pen-grid">
            <div class="account-field"><label for="s-name">{{ __('engagement.columns.name') }}</label>
                <input id="s-name" class="form-control" name="name" maxlength="150" required value="{{ old('name', $segment->name) }}"></div>
            <div class="account-field"><label for="s-desc">{{ __('engagement.form.description') }}</label>
                <input id="s-desc" class="form-control" name="description" maxlength="255" value="{{ old('description', $segment->description) }}"></div>
            <div class="account-field"><label for="s-match">{{ __('engagement.segments.match') }}</label>
                <select id="s-match" class="form-select" name="match">
                    @foreach(['all', 'any'] as $m)<option value="{{ $m }}" @selected(($rules['match'] ?? 'all') === $m)>{{ __('engagement.segments.match_'.$m) }}</option>@endforeach
                </select></div>
        </div>

        <h2 class="pee-h2 mt-3">{{ __('engagement.segments.rules') }}</h2>
        <div data-pen-rules>
            @foreach($rows as $i => $c)
                <div class="pen-rule" data-pen-rule>
                    <select class="form-select" name="conditions[{{ $i }}][field]" data-pen-field aria-label="{{ __('engagement.segments.field') }}">
                        <option value="">{{ __('engagement.segments.choose_field') }}</option>
                        @foreach($fields as $name => $f)<option value="{{ $name }}" @selected(($c['field'] ?? '') === $name)>{{ __('engagement.segments.fields.'.$name) }}</option>@endforeach
                    </select>
                    <select class="form-select" name="conditions[{{ $i }}][op]" data-pen-op data-current="{{ $c['op'] ?? '' }}" aria-label="{{ __('engagement.segments.operator') }}"></select>
                    <span data-pen-value data-current="{{ json_encode($c['value'] ?? '') }}"></span>
                    <button type="button" class="btn btn-sm btn-light" data-pen-remove aria-label="{{ __('engagement.segments.remove') }}">×</button>
                </div>
            @endforeach
        </div>
        <button type="button" class="btn btn-outline-primary btn-sm mt-2" data-pen-add>{{ __('engagement.segments.add_rule') }}</button>
        <p class="pee-hint mt-2">{{ __('engagement.segments.hint') }}</p>
        <div class="mt-3"><button class="btn btn-primary">{{ __('engagement.actions.save') }}</button>
            <a class="btn btn-light" href="{{ route('admin.platform-engagement.segments.index') }}">{{ __('engagement.actions.cancel') }}</a></div>
    </form>
</div>
@endsection

@push('scripts')
@php
    $labels = ['ops' => __('engagement.segments.ops'), 'choices' => __('engagement.segments.choices'), 'days' => __('engagement.segments.days'), 'count' => __('engagement.segments.count_unit')];
@endphp
<script>
// The layout mounts Vue on #app, which re-creates this markup after inline scripts run: so nothing
// is cached here - events are delegated from document and elements are looked up when used.
(() => {
    if (!document.querySelector('[data-pen-segment]')) return;
    const fields = @json($fields);
    const bundles = @json($bundles);
    const t = @json($labels);
    const box = () => document.querySelector('[data-pen-segment] [data-pen-rules]');
    const el = (tag, attrs = {}, text = '') => { const e = document.createElement(tag); Object.entries(attrs).forEach(([k, v]) => e.setAttribute(k, v)); if (text) e.textContent = text; return e; };

    function render(row, keep) {
        const i = [...box().children].indexOf(row);
        const field = row.querySelector('[data-pen-field]');
        const op = row.querySelector('[data-pen-op]');
        const holder = row.querySelector('[data-pen-value]');
        field.name = `conditions[${i}][field]`; op.name = `conditions[${i}][op]`;
        const def = fields[field.value];
        const current = keep ? JSON.parse(holder.dataset.current || '""') : '';
        op.innerHTML = ''; holder.innerHTML = '';
        if (!def) return;
        def.ops.forEach((o) => op.append(el('option', { value: o }, t.ops[o] || o)));
        if (keep && op.dataset.current) op.value = op.dataset.current;
        if (def.type === 'choice') {
            const s = el('select', { class: 'form-select', name: `conditions[${i}][value]` });
            def.choices.forEach((c) => { const o = el('option', { value: c }, t.choices[c] || c); if (c === current) o.selected = true; s.append(o); });
            holder.append(s);
        } else if (def.type === 'bundles') {
            const wrap = el('span', { class: 'pen-checks' });
            bundles.forEach((b) => { const l = el('label', { class: 'pen-inline' }); const c = el('input', { type: 'checkbox', name: `conditions[${i}][value][]`, value: b.id }); if ((current || []).map(Number).includes(b.id)) c.checked = true; l.append(c, ' ' + b.name); wrap.append(l); });
            holder.append(wrap);
        } else {
            holder.append(el('input', { class: 'form-control', type: 'number', min: 0, max: def.type === 'days' ? 3650 : 100000, required: 'required', name: `conditions[${i}][value]`, value: current === '' ? '' : current }), el('small', {}, ' ' + (def.type === 'days' ? t.days : t.count)));
        }
    }
    const renumber = () => [...box().children].forEach((row) => render(row, true));
    document.addEventListener('change', (e) => { if (e.target.matches('[data-pen-segment] [data-pen-field]')) render(e.target.closest('[data-pen-rule]'), false); });
    document.addEventListener('click', (e) => {
        if (!e.target.matches('[data-pen-segment] [data-pen-remove]')) return;
        const rows = box();
        if (rows.children.length > 1) { e.target.closest('[data-pen-rule]').remove(); } else { const f = rows.querySelector('[data-pen-field]'); f.value = ''; render(f.closest('[data-pen-rule]'), false); }
        [...rows.children].forEach((row) => { const holder = row.querySelector('[data-pen-value]'); const v = holder.querySelector('input:checked, select, input'); row.querySelector('[data-pen-op]').dataset.current = row.querySelector('[data-pen-op]').value; holder.dataset.current = JSON.stringify(v ? (v.type === 'checkbox' ? [...holder.querySelectorAll('input:checked')].map((x) => x.value) : v.value) : ''); });
        renumber();
    });
    document.addEventListener('click', (e) => {
        if (!e.target.closest('[data-pen-segment] [data-pen-add]')) return;
        const rows = box();
        if (rows.children.length >= {{ \App\Services\PlatformEngagement\SegmentRules::MAX_CONDITIONS }}) return;
        const row = rows.firstElementChild.cloneNode(true);
        row.querySelector('[data-pen-field]').value = ''; row.querySelector('[data-pen-op]').dataset.current = ''; row.querySelector('[data-pen-value]').dataset.current = '""';
        rows.append(row); render(row, false);
    });
    // After Vue has mounted (deferred module scripts run before DOMContentLoaded), so selected values stick.
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', renumber) : renumber();
})();
</script>
@endpush
