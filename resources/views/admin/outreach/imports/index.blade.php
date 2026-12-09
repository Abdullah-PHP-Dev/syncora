@extends('layouts.app')
@section('title', __('outreach.nav.imports').' · '.__('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => __('outreach.imports.title')])

    @can('outreach.import')
    <section class="account-card account-section out-upload">
        <h2 class="pee-h2"><i class="bx bx-cloud-upload" aria-hidden="true"></i>{{ __('outreach.imports.upload_title') }}</h2>
        <p class="pee-hint">{{ __('outreach.imports.upload_hint', ['size' => round(config('outreach.import.max_file_kb') / 1024), 'rows' => number_format(config('outreach.import.max_rows'))]) }}</p>
        <form method="POST" action="{{ route('admin.outreach.imports.store') }}" enctype="multipart/form-data" class="out-drop">
            @csrf
            <label class="out-dropzone" for="imp-file">
                <i class="bx bx-spreadsheet" aria-hidden="true"></i>
                <span data-out-filename>{{ __('outreach.imports.choose_file') }}</span>
                <small>.xlsx · .csv</small>
                <input id="imp-file" type="file" name="file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required data-out-file>
            </label>
            <div class="pen-actions">
                <button class="btn btn-primary" type="submit"><i class="bx bx-upload" aria-hidden="true"></i> {{ __('outreach.imports.upload') }}</button>
                <a class="btn btn-light" download="contacts-sample.csv" href="data:text/csv;charset=utf-8,{{ rawurlencode("email,name,website,phone,location\nsara@example.com,Sara Ahmed,https://example.com,+966500000000,\"Riyadh, Saudi Arabia\"\n") }}">
                    <i class="bx bx-download" aria-hidden="true"></i> {{ __('outreach.imports.template') }}</a>
            </div>
        </form>
    </section>
    @endcan

    <section class="account-card">
        <h2 class="pee-h2 out-card-title"><i class="bx bx-history" aria-hidden="true"></i>{{ __('outreach.imports.history') }}</h2>
        @if($imports->isEmpty())
            <div class="pe-empty">{{ __('outreach.imports.empty') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table">
            <thead><tr>
                <th>{{ __('outreach.columns.file') }}</th><th>{{ __('outreach.columns.uploaded_by') }}</th><th>{{ __('outreach.columns.date') }}</th>
                <th>{{ __('outreach.columns.rows') }}</th><th>{{ __('outreach.columns.imported') }}</th><th>{{ __('outreach.columns.updated') }}</th><th>{{ __('outreach.columns.skipped') }}</th>
                <th>{{ __('outreach.columns.list') }}</th><th>{{ __('outreach.columns.status') }}</th><th></th>
            </tr></thead>
            <tbody>
            @foreach($imports as $i)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.outreach.imports.show', $i) }}"><bdi>{{ $i->file_name }}</bdi></a><small>#{{ $i->id }} · {{ strtoupper($i->file_type) }} · {{ number_format($i->file_size / 1024, 0) }} KB</small></td>
                    <td>{{ $i->creator?->name ?? '—' }}</td>
                    <td class="out-nowrap">{{ $i->created_at->format('Y-m-d H:i') }}</td>
                    <td>{{ number_format($i->total_rows) }}</td>
                    <td>{{ number_format($i->imported_rows) }}</td>
                    <td>{{ number_format($i->updated_rows) }}</td>
                    <td>{{ $i->status === 'completed' ? number_format($i->skipped_rows) : '—' }}</td>
                    <td>{{ $i->list?->name ?? '—' }}</td>
                    <td>@include('admin.outreach._badge', ['kind' => 'import_statuses', 'status' => $i->status])</td>
                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.outreach.imports.show', $i) }}">{{ __('outreach.actions.open') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="pe-pages">{{ $imports->links() }}</div>
        @endif
    </section>
</div>
@push('scripts')
<script>
document.addEventListener('change', function (e) {
    if (!e.target.matches || !e.target.matches('[data-out-file]')) return;
    var label = document.querySelector('[data-out-filename]');
    if (label && e.target.files[0]) label.textContent = e.target.files[0].name;
});
</script>
@endpush
@endsection
