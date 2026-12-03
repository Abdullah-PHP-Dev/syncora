@extends('layouts.app')
@section('title', __('engagement.nav.segments').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.segments'), 'intro' => __('engagement.segments.intro')])

    <div class="pe-create-bar">
        <a class="btn btn-primary" href="{{ route('admin.platform-engagement.segments.create') }}"><i class="bx bx-plus" aria-hidden="true"></i> {{ __('engagement.segments.new') }}</a>
    </div>

    <section class="account-card">
        @if($segments->isEmpty())<div class="pe-empty">{{ __('engagement.segments.empty') }}</div>@else
        <div class="table-responsive"><table class="pe-table">
            <thead><tr><th>{{ __('engagement.columns.name') }}</th><th>{{ __('engagement.segments.rules') }}</th><th>{{ __('engagement.columns.used_by') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($segments as $s)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.platform-engagement.segments.edit', $s) }}">{{ $s->name }}</a><small>{{ $s->description }}</small></td>
                    <td><small>{{ __('engagement.segments.match_'.($s->rules['match'] ?? 'all')) }}: {{ count($s->rules['conditions'] ?? []) }}</small></td>
                    <td>{{ trans_choice('engagement.templates.campaigns_count', $usage[$s->id] ?? 0, ['n' => $usage[$s->id] ?? 0]) }}</td>
                    <td class="text-end">
                        @unless($usage[$s->id] ?? 0)
                            <form method="POST" action="{{ route('admin.platform-engagement.segments.destroy', $s) }}" onsubmit="return confirm(@js(__('engagement.segments.confirm_delete')))">@csrf @method('DELETE')<button class="btn btn-sm btn-light text-danger">{{ __('engagement.segments.delete') }}</button></form>
                        @endunless
                    </td>
                </tr>
            @endforeach
            </tbody></table></div>
        @endif
    </section>
</div>
@endsection
