<!DOCTYPE html>
{{-- In the language of the text below, whatever the site's own content is written in. --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $name }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; padding: 18vh 1.5rem 3rem; font: 1rem/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1c1c1a; background: #fff; }
        main { max-width: 34rem; margin: 0 auto; }
        h1 { margin: 0 0 .5rem; font-size: 1.75rem; line-height: 1.25; overflow-wrap: anywhere; }
        p { margin: 0 0 1.5rem; }
        a { color: inherit; text-underline-offset: .2em; }
        @media (prefers-color-scheme: dark) { body { color: #ececea; background: #161615; } }
    </style>
</head>
<body>
    <main>
        <h1>{{ $name }}</h1>
        <p>This site has no public pages.</p>
        <p><a href="{{ route('login') }}">Sign in</a></p>
    </main>
</body>
</html>
