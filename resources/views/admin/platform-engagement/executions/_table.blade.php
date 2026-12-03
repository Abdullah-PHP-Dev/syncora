@if($executions->isEmpty())
    <div class="pe-empty">{{ __('engagement.overview.no_runs') }}</div>
@else
<div class="table-responsive">
<table class="pe-table">
    <thead><tr>
        <th>{{ __('engagement.columns.run') }}</th>@if($showCampaign)<th>{{ __('engagement.columns.campaign') }}</th>@endif
        <th>{{ __('engagement.columns.status') }}</th><th>{{ __('engagement.columns.recipients') }}</th><th>{{ __('engagement.columns.sent') }}</th>
        <th>{{ __('engagement.columns.failed') }}</th><th>{{ __('engagement.columns.skipped') }}</th><th></th>
    </tr></thead>
    <tbody>
    @foreach($executions as $e)
        <tr>
            <td>{{ $e->created_at->locale(app()->getLocale())->translatedFormat('D j M Y, H:i') }}<small>{{ __('engagement.triggers.'.$e->trigger) }}@if($e->starter) · {{ $e->starter->name }}@endif · <code>{{ $e->run_key }}</code></small></td>
            @if($showCampaign)<td>{{ $e->campaign?->name ?? '—' }}</td>@endif
            <td>@include('admin.platform-engagement._status', ['status' => $e->status])</td>
            <td>{{ number_format($e->recipients) }}</td><td>{{ number_format($e->sent) }}</td><td>{{ number_format($e->failed) }}</td><td>{{ number_format($e->skipped) }}</td>
            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.platform-engagement.executions.show', $e) }}">{{ __('engagement.actions.open') }}</a></td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
<div class="pe-pages">{{ $executions->links() }}</div>
@endif
