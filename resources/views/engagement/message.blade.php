@extends('engagement._page', ['title' => $title])
@section('body')
    <h1>{{ $title }}</h1>
    <p>{{ $body }}</p>
    @if($link)<p class="muted"><a href="{{ $link }}">{{ __('engagement.public.manage_all') }}</a></p>@endif
@endsection
