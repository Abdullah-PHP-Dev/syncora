@extends('layouts.app')
@section('title', __('engagement.nav.audience').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page pen-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.audience'), 'intro' => __('engagement.audience.intro')])

    <section class="account-card">
        <div class="account-section pb-0"><h2 class="pee-h2">{{ __('engagement.audience.categories') }}</h2><p class="pee-hint">{{ __('engagement.audience.consent_hint') }}</p></div>
        <div class="table-responsive"><table class="pe-table">
            <thead><tr><th>{{ __('engagement.columns.category') }}</th><th>{{ __('engagement.columns.consent') }}</th><th>{{ __('engagement.columns.choices') }}</th><th>{{ __('engagement.columns.status') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($categories as $c)
                @php($rows = $choices->get($c->id, collect()))
                <tr>
                    <td><b>{{ $c->name() }}</b><small class="pe-mono">{{ $c->key }}</small></td>
                    <td>{{ __('engagement.consent.'.$c->consent_basis) }}</td>
                    <td>{{ __('engagement.audience.choice_counts', ['yes' => (int) $rows->where('subscribed', true)->sum('n'), 'no' => (int) $rows->where('subscribed', false)->sum('n')]) }}</td>
                    <td><span class="pe-badge {{ $c->is_active ? 'on' : 'off' }}">{{ __($c->is_active ? 'engagement.statuses.active' : 'engagement.statuses.inactive') }}</span></td>
                    <td>
                        <details><summary class="btn btn-sm btn-light">{{ __('engagement.actions.edit') }}</summary>
                            <form method="POST" action="{{ route('admin.platform-engagement.categories.update', $c) }}" class="pen-grid mt-2">@csrf @method('PUT')
                                <input class="form-control" name="name_en" value="{{ $c->name_en }}" required maxlength="120" placeholder="English name">
                                <input class="form-control" name="name_ar" value="{{ $c->name_ar }}" required maxlength="120" placeholder="الاسم بالعربية" dir="rtl">
                                <input class="form-control" name="description_en" value="{{ $c->description_en }}" maxlength="255" placeholder="English description">
                                <input class="form-control" name="description_ar" value="{{ $c->description_ar }}" maxlength="255" placeholder="الوصف" dir="rtl">
                                <select class="form-select" name="consent_basis">@foreach(['opt_out', 'opt_in'] as $b)<option value="{{ $b }}" @selected($c->consent_basis === $b)>{{ __('engagement.consent.'.$b) }}</option>@endforeach</select>
                                <input class="form-control" type="number" name="sort_order" value="{{ $c->sort_order }}" min="0" max="999">
                                <label class="pen-inline"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($c->is_active)> {{ __('engagement.statuses.active') }}</label>
                                <button class="btn btn-primary btn-sm">{{ __('engagement.actions.save') }}</button>
                            </form>
                        </details>
                    </td>
                </tr>
            @endforeach
            </tbody></table></div>
        <div class="account-section">
            <details><summary class="btn btn-outline-primary btn-sm">+ {{ __('engagement.audience.new_category') }}</summary>
                <form method="POST" action="{{ route('admin.platform-engagement.categories.store') }}" class="pen-grid mt-2">@csrf
                    <input class="form-control" name="key" required maxlength="60" pattern="[a-z][a-z0-9_]*" placeholder="key (e.g. webinars)" dir="ltr">
                    <select class="form-select" name="consent_basis">@foreach(['opt_in', 'opt_out'] as $b)<option value="{{ $b }}">{{ __('engagement.consent.'.$b) }}</option>@endforeach</select>
                    <input class="form-control" name="name_en" required maxlength="120" placeholder="English name">
                    <input class="form-control" name="name_ar" required maxlength="120" placeholder="الاسم بالعربية" dir="rtl">
                    <input class="form-control" name="description_en" maxlength="255" placeholder="English description">
                    <input class="form-control" name="description_ar" maxlength="255" placeholder="الوصف" dir="rtl">
                    <input type="hidden" name="is_active" value="1">
                    <button class="btn btn-primary btn-sm">{{ __('engagement.actions.save') }}</button>
                </form>
            </details>
        </div>
    </section>

    <section class="account-card">
        <div class="account-section pb-0"><h2 class="pee-h2">{{ __('engagement.audience.suppressions') }}</h2><p class="pee-hint">{{ __('engagement.audience.suppressions_hint') }}</p>
            <form method="POST" action="{{ route('admin.platform-engagement.suppressions.store') }}" class="pen-inline">@csrf
                <input class="form-control" type="email" name="email" required placeholder="name@example.com" dir="ltr">
                <button class="btn btn-outline-primary btn-sm">{{ __('engagement.audience.suppress') }}</button>
            </form>
        </div>
        <form class="pe-filters" method="GET"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('engagement.filters.email') }}" dir="ltr">
            <button class="btn btn-outline-primary btn-sm">{{ __('platform_emails.filters.apply') }}</button></form>
        @if($suppressions->isEmpty())<div class="pe-empty">{{ __('engagement.audience.no_suppressions') }}</div>@else
        <div class="table-responsive"><table class="pe-table">
            <thead><tr><th>{{ __('engagement.columns.recipient') }}</th><th>{{ __('engagement.columns.reason') }}</th><th>{{ __('engagement.columns.when') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($suppressions as $s)
                <tr><td dir="ltr">{{ $s->email }}</td><td>{{ $s->reason }}<small>{{ $s->source }}</small></td><td>{{ $s->updated_at?->diffForHumans() }}</td>
                    <td><form method="POST" action="{{ route('admin.platform-engagement.suppressions.destroy') }}" onsubmit="return confirm(@js(__('engagement.confirm.unsuppress')))">@csrf @method('DELETE')
                        <input type="hidden" name="email" value="{{ $s->email }}"><button class="btn btn-sm btn-light">{{ __('engagement.audience.unsuppress') }}</button></form></td></tr>
            @endforeach
            </tbody></table></div>
        <div class="pe-pages">{{ $suppressions->links() }}</div>
        @endif
    </section>
</div>
@endsection
