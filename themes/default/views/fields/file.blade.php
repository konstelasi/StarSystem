@if ($files = $entry->files($field['key']))
    <div class="field field--file">
        @if ($field['part'] !== 'picture')
            <p class="field-label">{{ $field['label'] }}</p>
        @endif
        @foreach ($files as $file)
            @if ($file->isImage)
                {{-- The sizes follow the column in theme.css, which is 42rem wide with 1rem beside it. --}}
                <img src="{{ $file->url }}"
                    @if ($file->srcset !== '')
                        srcset="{{ $file->srcset }}" sizes="(min-width: 44rem) 42rem, calc(100vw - 2rem)"
                    @endif
                    @if ($file->width && $file->height)
                        width="{{ $file->width }}" height="{{ $file->height }}"
                    @endif
                    alt="{{ $file->alt }}" loading="lazy">
            @else
                <p><a href="{{ $file->url }}">{{ $file->name }}</a></p>
            @endif
        @endforeach
    </div>
@endif
