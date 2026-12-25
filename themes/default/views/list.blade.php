@extends('theme::layout')

@section('content')
    <h1>{{ $route['label'] }}</h1>

    @if (count($entries) > 0)
        @include('theme::partials.rows', ['items' => $entries])
    @else
        <p>{{ __('Nothing has been published here yet.', [], $site['locale']) }}</p>
    @endif

    @if ($next)
        <p class="pager"><a href="{{ $next }}" rel="next">{{ __($route['newest_first'] ? 'Older' : 'More', [], $site['locale']) }}</a></p>
    @endif
@endsection
