@extends('layouts.app')
@section('title', __('engagement.nav.settings').' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
<div class="account-page" v-pre>
    @include('admin.platform-engagement._nav', ['title' => __('engagement.nav.settings')])

    @unless($dedicated)<div class="pen-warn">{{ __('engagement.settings.shared_mailer', ['mailer' => $mailer]) }}</div>@endunless

    <form method="POST" action="{{ route('admin.platform-engagement.settings.update') }}" class="account-card account-section">@csrf @method('PUT')
        <div class="pen-grid">
            @foreach(['send_rate_per_minute' => [1, 1000], 'batch_size' => [50, 2000], 'cap_per_day' => [0, 20], 'cap_per_week' => [0, 50], 'catch_up_hours' => [0, 168]] as $field => [$min, $max])
                <div class="account-field"><label for="s-{{ $field }}">{{ __('engagement.settings.'.$field) }}</label>
                    <input id="s-{{ $field }}" class="form-control" type="number" name="{{ $field }}" min="{{ $min }}" max="{{ $max }}" required value="{{ old($field, $settings[$field]) }}">
                    <small class="pee-hint">{{ __('engagement.settings.'.$field.'_hint') }}</small></div>
            @endforeach
            <div class="account-field"><label for="s-fallback">{{ __('engagement.settings.fallback_locale') }}</label>
                <select id="s-fallback" class="form-select" name="fallback_locale">@foreach(config('engagement.locales') as $l)<option value="{{ $l }}" @selected($settings['fallback_locale'] === $l)>{{ __('platform_emails.languages.'.$l) }}</option>@endforeach</select>
                <small class="pee-hint">{{ __('engagement.settings.fallback_locale_hint') }}</small></div>
            <div class="account-field"><label for="s-tz">{{ __('engagement.settings.timezone') }}</label>
                <select id="s-tz" class="form-select" name="timezone">@foreach($timezones as $zone)<option value="{{ $zone }}" @selected($settings['timezone'] === $zone)>{{ $zone }}</option>@endforeach</select></div>
        </div>
        <div class="pee-buttons mt-3"><button class="btn btn-primary">{{ __('engagement.actions.save') }}</button></div>
    </form>

    <section class="account-card account-section">
        <h2 class="pee-h2">{{ __('engagement.settings.sending') }}</h2>
        <dl class="pen-kv">
            <dt>{{ __('engagement.settings.mailer') }}</dt><dd><code>{{ $mailer }}</code></dd>
            <dt>{{ __('engagement.settings.sender') }}</dt><dd dir="ltr">{{ $sender['name'] }} &lt;{{ $sender['email'] }}&gt;</dd>
            <dt>{{ __('engagement.settings.allowed_senders') }}</dt><dd dir="ltr">{{ implode(', ', $senders) ?: '—' }}</dd>
            <dt>{{ __('engagement.settings.allowed_hosts') }}</dt><dd dir="ltr">{{ implode(', ', $hosts) ?: __('engagement.settings.any_https') }}</dd>
        </dl>
        <p class="pee-hint">{{ __('engagement.settings.env_hint') }}</p>
    </section>
</div>
@endsection
