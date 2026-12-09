@extends('engagement._page', ['title' => __('outreach.public.unsubscribe_title')])
@section('body')
    <h1>{{ __('outreach.public.unsubscribe_title') }}</h1>
    <p>{{ __('outreach.public.unsubscribe_body', ['email' => $email]) }}</p>
    <form method="POST" action="{{ $action }}"><input type="hidden" name="confirm" value="1"><button type="submit">{{ __('outreach.public.unsubscribe_confirm') }}</button></form>
@endsection
