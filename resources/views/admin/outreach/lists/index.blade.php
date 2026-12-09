@extends('layouts.app')
@section('title', __('outreach.nav.lists').' · '.__('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => __('outreach.lists.title')])

    @can('outreach.manage')
    <section class="account-card account-section">
        <h2 class="pee-h2"><i class="bx bx-list-plus" aria-hidden="true"></i>{{ __('outreach.lists.new') }}</h2>
        <form method="POST" action="{{ route('admin.outreach.lists.store') }}" class="out-inline-form">
            @csrf
            <input class="form-control" name="name" maxlength="150" required placeholder="{{ __('outreach.lists.name') }}" aria-label="{{ __('outreach.lists.name') }}">
            <input class="form-control" name="description" maxlength="255" placeholder="{{ __('outreach.lists.description') }}" aria-label="{{ __('outreach.lists.description') }}">
            <button class="btn btn-primary" type="submit">{{ __('outreach.lists.create') }}</button>
        </form>
    </section>
    @endcan

    <section class="account-card">
        @if($lists->isEmpty())
            <div class="pe-empty">{{ __('outreach.lists.empty') }}</div>
        @else
        <div class="table-responsive">
        <table class="pe-table">
            <thead><tr><th>{{ __('outreach.columns.name') }}</th><th>{{ __('outreach.columns.contacts') }}</th><th>{{ __('outreach.columns.created') }}</th><th></th></tr></thead>
            <tbody>
            @foreach($lists as $l)
                <tr>
                    <td><a class="pe-name" href="{{ route('admin.outreach.contacts.index', ['list' => $l->id]) }}">{{ $l->name }}</a>@if($l->description)<small>{{ $l->description }}</small>@endif</td>
                    <td>{{ number_format($l->contacts_count) }}</td>
                    <td class="out-nowrap">{{ $l->created_at->format('Y-m-d') }}@if($l->creator)<small>{{ $l->creator->name }}</small>@endif</td>
                    <td class="pen-actions">
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.outreach.contacts.index', ['list' => $l->id]) }}">{{ __('outreach.lists.view') }}</a>
                        @can('outreach.manage')
                        <details class="out-rename"><summary class="btn btn-sm btn-light">{{ __('outreach.lists.rename') }}</summary>
                            <form method="POST" action="{{ route('admin.outreach.lists.update', $l) }}" class="out-inline-form">@csrf @method('PUT')
                                <input class="form-control form-control-sm" name="name" maxlength="150" required value="{{ $l->name }}" aria-label="{{ __('outreach.lists.name') }}">
                                <input class="form-control form-control-sm" name="description" maxlength="255" value="{{ $l->description }}" aria-label="{{ __('outreach.lists.description') }}">
                                <button class="btn btn-sm btn-primary">{{ __('outreach.lists.save') }}</button></form></details>
                        <form method="POST" action="{{ route('admin.outreach.lists.destroy', $l) }}" data-confirm="{{ __('outreach.lists.confirm_delete') }}" data-confirm-danger>@csrf @method('DELETE')
                            <button class="btn btn-sm btn-light text-danger">{{ __('outreach.campaigns.delete') }}</button></form>
                        @endcan
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
    </section>
</div>
@endsection
