@extends('theme::layout')

@section('content')
    <h1>{{ __('Page not found', [], $site['locale']) }}</h1>
    <p>{{ __('There is nothing at this address.', [], $site['locale']) }}</p>
    <p><a href="{{ $site['url'] }}">{{ __('Go to the home page', [], $site['locale']) }}</a></p>
@endsection
