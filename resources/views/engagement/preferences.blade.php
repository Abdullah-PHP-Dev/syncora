@extends('engagement._page', ['title' => __('engagement.public.preferences_title')])
@section('body')
    <a class="lang" href="{{ request()->fullUrlWithQuery(['lang' => app()->getLocale() === 'ar' ? 'en' : 'ar']) }}">{{ app()->getLocale() === 'ar' ? 'English' : 'العربية' }}</a>
    <h1>{{ __('engagement.public.preferences_title') }}</h1>
    <p>{{ __('engagement.public.preferences_body', ['email' => $person->email]) }}</p>
    @if($saved)<div class="ok" role="status">{{ __('engagement.public.saved') }}</div>@endif
    <form method="POST" action="{{ $action }}">
        @csrf
        @foreach($categories as $row)
            <label class="opt"><input type="checkbox" name="categories[]" value="{{ $row['category']->key }}" @checked($row['subscribed'])>
                <span>{{ $row['category']->name() }}<small>{{ $row['category']->description() }}</small></span></label>
        @endforeach
        <label class="opt"><input type="checkbox" name="unsubscribe_all" value="1"> <span>{{ __('engagement.public.unsubscribe_all') }}</span></label>
        <button type="submit">{{ __('engagement.public.save') }}</button>
    </form>
    <p class="muted" style="margin-top:18px">{{ __('engagement.public.transactional_note') }}</p>
@endsection
