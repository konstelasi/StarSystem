{{--
    The site's color for links and buttons. The two backgrounds are the ones
    theme.css sets for light and for dark, and on() picks a shade that can be
    read on each. The text of a button is the background, so it can be too.
--}}
@if ($site['color'] ?? null)
    <style>
        :root { --link: {{ $site['color']->on('#fbfaf7') }}; }
        @media (prefers-color-scheme: dark) {
            :root { --link: {{ $site['color']->on('#161615') }}; }
        }
        button, input[type='submit'] {
            padding: 0.5rem 1rem;
            border: 0;
            border-radius: 0.25rem;
            background: var(--link);
            color: var(--bg);
            font: inherit;
            cursor: pointer;
        }
    </style>
@endif
