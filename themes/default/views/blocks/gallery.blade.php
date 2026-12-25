@php
    $pictures = array_filter($block->files('pictures'), fn ($file) => $file->isImage);
    // One or two are shown larger than a grid of them, so a larger file is fetched.
    $sizes = match (count($pictures)) {
        1 => '(min-width: 62rem) 60rem, calc(100vw - 2rem)',
        2 => '(min-width: 62rem) 30rem, (min-width: 40rem) 50vw, calc(100vw - 2rem)',
        default => '(min-width: 70rem) 17rem, (min-width: 40rem) 33vw, 50vw',
    };
@endphp
@if ($pictures !== [])
    <figure>
        <div class="gallery">
            @foreach ($pictures as $picture)
                {{-- The pictures are small here, so each leads to its whole file. The picture's text names the link. --}}
                <a href="{{ $picture->url }}"@if ($picture->alt === '') aria-label="{{ $picture->name }}"@endif>
                    @include('frontend::partials.image', ['file' => $picture, 'sizes' => $sizes])
                </a>
            @endforeach
        </div>
        @if ($block->has('caption'))
            <figcaption>{{ $block->text('caption') }}</figcaption>
        @endif
    </figure>
@endif
