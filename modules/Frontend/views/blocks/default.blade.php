{{-- For a type with no template of its own, made from the values the type describes. --}}
@foreach ($block->fields() as $field)
    @continue(! $block->has($field['key']) || $block->isLinkText($field['key']))
    @switch($field['type'])
        @case('rich_text')
            {!! $block->html($field['key']) !!}
            @break
        @case('textarea')
            <p class="multiline">{{ $block->text($field['key']) }}</p>
            @break
        @case('file')
            @foreach ($block->files($field['key']) as $file)
                @if ($file->isImage)
                    @include('frontend::partials.image', ['file' => $file, 'sizes' => '(min-width: 44rem) 42rem, calc(100vw - 2rem)'])
                @else
                    <p><a href="{{ $file->url }}">{{ $file->name }}</a></p>
                @endif
            @endforeach
            @break
        @case('url')
            @if ($block->href($field['key']) !== '')
                <p><a href="{{ $block->href($field['key']) }}">{{ $block->linkText($field['key']) }}</a></p>
            @else
                <p>{{ $block->text($field['key']) }}</p>
            @endif
            @break
        @case('text')
            @if ($field['key'] === 'title')
                <h2>{{ $block->text($field['key']) }}</h2>
            @else
                <p>{{ $block->text($field['key']) }}</p>
            @endif
            @break
        @case('checkbox')
            <p>{{ $field['label'] }}</p>
            @break
        @default
            <p><span class="field-label">{{ $field['label'] }}</span> {{ $block->text($field['key']) }}</p>
    @endswitch
@endforeach
