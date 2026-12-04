@extends('layouts.app')
@section('title', __('engagement.nav.templates').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.templates'), 'intro' => __('engagement.templates.intro')])

    <section class="account-card account-section">
        <h2 class="pee-h2">{{ __('engagement.templates.new') }}</h2>
        <form method="POST" action="{{ route('admin.platform-engagement.templates.store') }}" class="pen-inline">@csrf
            <input class="form-control" name="name" required maxlength="150" placeholder="{{ __('engagement.templates.name') }}">
            <input class="form-control" name="description" maxlength="255" placeholder="{{ __('engagement.form.description') }}">
            <button class="btn btn-primary" type="submit">{{ __('engagement.templates.create') }}</button>
        </form>
    </section>

    <section class="account-card">
        <form class="pe-filters" method="GET"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('engagement.filters.search') }}">
            <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('platform_emails.filters.apply') }}</button></form>
        @if($templates->isEmpty())<div class="pe-empty">{{ __('engagement.templates.empty') }}</div>@else
        <div class="table-responsive"><table class="pe-table">
            <thead><tr><th>{{ __('engagement.columns.name') }}</th><th>{{ __('engagement.columns.languages') }}</th><th>{{ __('engagement.columns.used_by') }}</th><th>{{ __('platform_emails.columns.updated') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($templates as $t)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.platform-engagement.templates.edit', ['template' => $t, 'locale' => 'en']) }}">{{ $t->name }}</a><small>{{ $t->description }}</small></td>
                    <td>
                        @foreach(config('engagement.locales') as $l)
                            @php($row = $t->content($l))
                            <a href="{{ route('admin.platform-engagement.templates.edit', ['template' => $t, 'locale' => $l]) }}" class="pe-badge {{ $row?->content ? 'on' : 'off' }}">{{ strtoupper($l) }} {{ $row?->content ? 'v'.$row->version : __('engagement.templates.not_published') }}</a>
                            @if($row?->draft)<span class="pe-badge draft">{{ __('platform_emails.badges.draft') }}</span>@endif
                        @endforeach
                    </td>
                    <td>{{ trans_choice('engagement.templates.campaigns_count', (int) ($usage[$t->id] ?? 0), ['n' => (int) ($usage[$t->id] ?? 0)]) }}</td>
                    <td>{{ $t->updated_at?->diffForHumans() }}<small>{{ $t->editor?->name }}</small></td>
                    <td class="pen-actions">
                        <form method="POST" action="{{ route('admin.platform-engagement.templates.copy', $t) }}">@csrf<button class="btn btn-sm btn-light">{{ __('engagement.actions.duplicate') }}</button></form>
                        @unless($usage[$t->id] ?? 0)
                            <form method="POST" action="{{ route('admin.platform-engagement.templates.destroy', $t) }}" data-confirm="{{ __('engagement.confirm.delete') }}" data-confirm-danger>@csrf @method('DELETE')<button class="btn btn-sm btn-light text-danger">{{ __('engagement.actions.delete') }}</button></form>
                        @endunless
                    </td>
                </tr>
            @endforeach
            </tbody></table></div>
        <div class="pe-pages">{{ $templates->links() }}</div>
        @endif
    </section>

    {{-- Variable registry: every {{ variable }} a template may use, where it comes from and who may see it. --}}
    <section class="account-card account-section">
        <details>
            <summary class="pee-h2 pen-summary">{{ __('engagement.registry.title') }}</summary>
            <p class="pee-hint">{{ __('engagement.registry.intro') }}</p>
            <div class="table-responsive"><table class="pe-table">
                <thead><tr><th>{{ __('engagement.registry.variable') }}</th><th>{{ __('engagement.registry.description') }}</th><th>{{ __('engagement.registry.example') }}</th><th>{{ __('engagement.registry.source') }}</th><th>{{ __('engagement.registry.availability') }}</th><th>{{ __('engagement.registry.permission') }}</th></tr></thead>
                <tbody>
                @foreach($registry as $v)
                    <tr>
                        <td><code dir="ltr">{{ $v['token'] }}</code><small>{{ $v['label'] }}</small></td>
                        <td>{{ $v['description'] }}</td>
                        <td dir="auto">{{ $v['example'] }}</td>
                        <td><small dir="ltr">{{ $v['source'] }}</small></td>
                        <td>{{ __('engagement.registry.availabilities.'.$v['availability']) }}</td>
                        <td>{{ __('engagement.registry.permissions.'.$v['permission']) }}</td>
                    </tr>
                @endforeach
                </tbody></table></div>
        </details>
    </section>
</div>
@endsection
