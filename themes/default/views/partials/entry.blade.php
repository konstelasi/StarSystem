<article class="entry">
    {{-- A page that starts with a hero has its main heading there. --}}
    @if (! $entry->leads())
        <h1>{{ $entry->title }}</h1>
    @endif

    @foreach ($entry->fields() as $field)
        @continue(! $entry->has($field['key']))

        @include($theme->has('fields.'.$field['type']) ? 'theme::fields.'.$field['type'] : 'theme::fields.default')
    @endforeach
</article>
