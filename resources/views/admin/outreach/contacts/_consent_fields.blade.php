{{-- Legal basis + source + date, shared by "add contact" and the contact edit form. $c = contact (or null) --}}
<div class="account-field"><label for="cf-basis-{{ $id }}">{{ __('outreach.contacts.legal_basis') }}</label>
    <select id="cf-basis-{{ $id }}" class="form-select" name="legal_basis" required>
        @foreach(config('outreach.legal_bases') as $b)<option value="{{ $b }}" @selected(old('legal_basis', $c?->legal_basis ?? 'consent') === $b)>{{ __('outreach.bases.'.$b) }}</option>@endforeach
    </select>
    <small class="pee-hint">{{ __('outreach.bases_hint.'.old('legal_basis', $c?->legal_basis ?? 'consent')) }}</small></div>
<div class="account-field"><label for="cf-at-{{ $id }}">{{ __('outreach.contacts.consent_at') }}</label>
    <input id="cf-at-{{ $id }}" class="form-control" type="date" name="consent_at" max="{{ now()->toDateString() }}" value="{{ old('consent_at', $c?->consent_at?->toDateString()) }}"></div>
<div class="account-field full"><label for="cf-src-{{ $id }}">{{ __('outreach.contacts.consent_source') }}</label>
    <input id="cf-src-{{ $id }}" class="form-control" name="consent_source" maxlength="255" value="{{ old('consent_source', $c?->consent_source) }}" placeholder="{{ __('outreach.contacts.consent_source_hint') }}"></div>
