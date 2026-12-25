@if (($picture = $block->file('picture'))?->isImage)
    <figure>
        @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 44rem) 42rem, calc(100vw - 2rem)'])
        @if ($block->has('caption'))
            <figcaption>{{ $block->text('caption') }}</figcaption>
        @endif
    </figure>
@endif
