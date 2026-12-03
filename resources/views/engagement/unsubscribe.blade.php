@extends('engagement._page', ['title' => __('engagement.public.unsubscribe_title')])
@section('body')
    <h1>{{ __('engagement.public.unsubscribe_title') }}</h1>
    <p>{{ __('engagement.public.unsubscribe_body', ['category' => $category]) }}</p>
    <form method="POST" action="{{ $action }}"><input type="hidden" name="confirm" value="1"><button type="submit">{{ __('engagement.public.unsubscribe_confirm') }}</button></form>
    <p class="muted" style="margin-top:18px"><a href="{{ $preferences }}">{{ __('engagement.public.manage_all') }}</a></p>
@endsection
