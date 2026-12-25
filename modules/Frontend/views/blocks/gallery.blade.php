@php($pictures = array_filter($block->files('pictures'), fn ($file) => $file->isImage))
@if ($pictures !== [])
    <figure>
        <div class="gallery">
            @foreach ($pictures as $picture)
                @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 44rem) 14rem, 50vw'])
            @endforeach
        </div>
        @if ($block->has('caption'))
            <figcaption>{{ $block->text('caption') }}</figcaption>
        @endif
    </figure>
@endif
