@extends('layouts.app')
@section('title', ($contact->name ?: $contact->email).' · '.__('outreach.title'))
@include('admin.outreach._head')

@section('content')
<div class="account-page pen-page out-page" v-pre>
    @include('admin.outreach._nav', ['title' => $contact->name ?: $contact->email, 'intro' => $contact->email])

    <div @class(['pen-note', 'out-eligibility', 'is-bad' => $reason])>
        <b>{{ __('outreach.contacts.eligibility') }}:</b>
        {{ $reason ? __('outreach.contacts.not_eligible_because', ['reason' => __('outreach.reasons.'.$reason)]) : __('outreach.contacts.is_eligible') }}
    </div>

    <div class="pen-two out-two-wide">
        <section class="account-card account-section">
            <h2 class="pee-h2"><i class="bx bx-id-card" aria-hidden="true"></i>{{ __('outreach.contacts.details') }}</h2>
            @can('outreach.manage')
            <form method="POST" action="{{ route('admin.outreach.contacts.update', $contact) }}" class="pen-grid out-grid">
                @csrf @method('PUT')
                @foreach(['email' => 'email', 'name' => 'text', 'website' => 'text', 'phone' => 'tel', 'location' => 'text'] as $f => $type)
                    <div class="account-field"><label for="ec-{{ $f }}">{{ __('outreach.fields.'.$f) }}</label>
                        <input id="ec-{{ $f }}" class="form-control" type="{{ $type }}" name="{{ $f }}" value="{{ old($f, $contact->{$f}) }}" @if($f === 'email') required dir="ltr" @endif></div>
                @endforeach
                <fieldset class="account-field full"><legend class="pen-legend">{{ __('outreach.contacts.lists') }}</legend>
                    <div class="pen-checks">@forelse($lists as $l)<label class="pen-inline"><input type="checkbox" name="lists[]" value="{{ $l->id }}" @checked($contact->lists->contains('id', $l->id))> {{ $l->name }}</label>@empty<span class="out-muted">—</span>@endforelse</div>
                </fieldset>
                <h3 class="out-h3 full">{{ __('outreach.contacts.consent_title') }}</h3>
                @include('admin.outreach.contacts._consent_fields', ['c' => $contact, 'id' => 'edit'])
                <div class="account-field full"><button class="btn btn-primary" type="submit">{{ __('outreach.contacts.save') }}</button></div>
            </form>
            @else
            <dl class="pen-kv">
                @foreach(['email', 'name', 'website', 'phone', 'location'] as $f)<dt>{{ __('outreach.fields.'.$f) }}</dt><dd>{{ $contact->{$f} ?: '—' }}</dd>@endforeach
                <dt>{{ __('outreach.contacts.legal_basis') }}</dt><dd>{{ __('outreach.bases.'.$contact->legal_basis) }}</dd>
                <dt>{{ __('outreach.contacts.consent_source') }}</dt><dd>{{ $contact->consent_source ?: '—' }}</dd>
            </dl>
            @endcan
        </section>

        <div class="out-stack">
            <section class="account-card account-section">
                <h2 class="pee-h2"><i class="bx bx-shield-quarter" aria-hidden="true"></i>{{ __('outreach.contacts.consent_title') }}</h2>
                <dl class="pen-kv out-kv">
                    <dt>{{ __('outreach.columns.status') }}</dt><dd>@include('admin.outreach._badge', ['kind' => 'statuses', 'status' => $contact->status])</dd>
                    <dt>{{ __('outreach.contacts.legal_basis') }}</dt><dd>{{ __('outreach.bases.'.$contact->legal_basis) }}</dd>
                    <dt>{{ __('outreach.contacts.consent_at') }}</dt><dd>{{ $contact->consent_at?->format('Y-m-d') ?? '—' }}</dd>
                    <dt>{{ __('outreach.columns.source') }}</dt><dd>{{ __('outreach.source.'.$contact->source) }}@if($contact->import) · <a href="{{ route('admin.outreach.imports.show', $contact->import) }}">{{ $contact->import->file_name }}</a>@endif</dd>
                    <dt>{{ __('outreach.contacts.suppression') }}</dt><dd>{{ $suppression ? __('outreach.contacts.suppressed_since', ['reason' => __('outreach.suppression_reasons.'.$suppression->reason), 'date' => $suppression->created_at?->format('Y-m-d')]) : '—' }}</dd>
                    <dt>{{ __('outreach.contacts.excluded') }}</dt><dd>{{ $contact->excluded_at ? $contact->excluded_at->format('Y-m-d') : __('outreach.no') }}</dd>
                    <dt>{{ __('outreach.contacts.last_emailed') }}</dt><dd>{{ $contact->last_emailed_at?->format('Y-m-d H:i') ?? __('outreach.contacts.never') }}</dd>
                    <dt>{{ __('outreach.columns.created') }}</dt><dd>{{ $contact->created_at->format('Y-m-d H:i') }}@if($contact->creator) · {{ $contact->creator->name }}@endif</dd>
                </dl>
                @can('outreach.manage')
                <div class="pen-actions out-actions">
                    @if(! $suppression)
                        <form method="POST" action="{{ route('admin.outreach.contacts.suppression', $contact) }}" data-confirm="{{ __('outreach.contacts.suppress') }}?">@csrf<input type="hidden" name="action" value="suppress"><button class="btn btn-light btn-sm">{{ __('outreach.contacts.suppress') }}</button></form>
                    @elseif($suppression->reason === 'manual')
                        <form method="POST" action="{{ route('admin.outreach.contacts.suppression', $contact) }}">@csrf<input type="hidden" name="action" value="unsuppress"><button class="btn btn-light btn-sm">{{ __('outreach.contacts.unsuppress') }}</button></form>
                    @endif
                    <form method="POST" action="{{ route('admin.outreach.contacts.bulk') }}">@csrf<input type="hidden" name="ids[]" value="{{ $contact->id }}">
                        <input type="hidden" name="action" value="{{ $contact->excluded_at ? 'include' : 'exclude' }}"><button class="btn btn-light btn-sm">{{ __('outreach.contacts.bulk_actions.'.($contact->excluded_at ? 'include' : 'exclude')) }}</button></form>
                    <form method="POST" action="{{ route('admin.outreach.contacts.destroy', $contact) }}" data-confirm="{{ __('outreach.contacts.confirm_delete') }}" data-confirm-danger>@csrf @method('DELETE')<button class="btn btn-light btn-sm text-danger">{{ __('outreach.contacts.delete') }}</button></form>
                </div>
                @endcan
            </section>

            <section class="account-card account-section">
                <h2 class="pee-h2"><i class="bx bx-history" aria-hidden="true"></i>{{ __('outreach.contacts.history') }}</h2>
                @forelse($deliveries as $d)
                    <div class="pen-row">
                        <span><b>@if($d->campaign)<a href="{{ route('admin.outreach.campaigns.show', $d->campaign) }}">{{ $d->campaign->name }}</a>@else — @endif</b>
                            <small>{{ ($d->sent_at ?? $d->created_at)->format('Y-m-d H:i') }}@if($d->reason) · {{ __('outreach.reasons.'.$d->reason) }}@endif</small></span>
                        <span>@include('admin.outreach._badge', ['kind' => 'delivery_statuses', 'status' => $d->status])
                            <small>{{ collect(['opened_at' => 'opened', 'clicked_at' => 'clicked', 'bounced_at' => 'bounced', 'unsubscribed_at' => 'unsubscribed'])->filter(fn ($l, $col) => $d->{$col})->map(fn ($l) => __('outreach.analytics.'.$l))->implode(' · ') }}</small></span>
                    </div>
                @empty
                    <div class="pe-empty">{{ __('outreach.contacts.no_history') }}</div>
                @endforelse
            </section>
        </div>
    </div>
    <p><a href="{{ route('admin.outreach.contacts.index') }}"><i class="bx bx-arrow-back out-flip" aria-hidden="true"></i> {{ __('outreach.contacts.back') }}</a></p>
</div>
@endsection
