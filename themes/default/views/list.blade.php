@extends('theme::layout')

@section('content')
    <h1>{{ $route['label'] }}</h1>

    @if (count($entries) > 0)
        <ul class="entry-list">
            @foreach ($entries as $item)
                <li>
                    <a href="{{ $item->url }}">{{ $item->title }}</a>
                    <time datetime="{{ $item->created('Y-m-d') }}">{{ $item->created() }}</time>
                    @if ($item->ownDescription() !== '')
                        <p>{{ $item->ownDescription() }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <p>{{ __('Nothing has been published here yet.', [], $site['locale']) }}</p>
    @endif

    @if ($next)
        <p class="pager"><a href="{{ $next }}" rel="next">{{ __('Older', [], $site['locale']) }}</a></p>
    @endif
@endsection
