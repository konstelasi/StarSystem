<!DOCTYPE html>
@php
    $lang = str_replace('_', '-', $site['locale'] ?: 'en');
@endphp
<html lang="{{ $lang }}"@if (in_array(explode('-', $lang)[0], ['ar', 'fa', 'he', 'ur'], true)) dir="rtl"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    {{-- The title, and all that search engines and link previews read. --}}
    {{ $page['head'] }}
    <link rel="stylesheet" href="{{ $theme->assetUrl('theme.css') }}">
    @include('theme::partials.color')
</head>
<body>
    <a class="skip" href="#main">{{ __('Skip to content', [], $site['locale']) }}</a>

    <header class="site-header">
        <a class="site-name" href="{{ $site['url'] }}">
            @if ($site['logo'] ?? null)
                <img class="site-logo" src="{{ $site['logo']->url }}" alt="{{ $site['logo']->alt }}"@if ($site['logo']->srcset !== '') srcset="{{ $site['logo']->srcset }}" sizes="12rem"@endif>
            @else
                {{ $site['name'] }}
            @endif
        </a>
        @if (count($menu) > 0)
            <nav aria-label="{{ __('Main menu', [], $site['locale']) }}">
                <ul>
                    @foreach ($menu as $item)
                        <li><a href="{{ $item['url'] }}"@if ($item['current']) aria-current="page"@endif>{{ $item['label'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </header>

    <main id="main">
        @yield('content')
    </main>

    <footer class="site-footer">
        <p>{{ $site['name'] }}</p>
        @include('theme::partials.contact')
    </footer>
</body>
</html>
