@php($pictures = array_filter($block->files('pictures'), fn ($file) => $file->isImage))
@if ($pictures !== [])
    <figure>
        <div class="gallery">
            @foreach ($pictures as $picture)
                {{-- The pictures are small here, so each leads to its whole file. The picture's text names the link. --}}
                <a href="{{ $picture->url }}"@if ($picture->alt === '') aria-label="{{ $picture->name }}"@endif>
                    @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 70rem) 17rem, (min-width: 40rem) 33vw, 50vw'])
                </a>
            @endforeach
        </div>
        @if ($block->has('caption'))
            <figcaption>{{ $block->text('caption') }}</figcaption>
        @endif
    </figure>
@endif
