{{-- The picture comes first whichever side it is on, so a phone shows it above the text. --}}
{{-- Without a picture there is no second column to leave empty. --}}
@php($picture = $block->file('picture'))
<div @class(['picture-text' => $picture?->isImage, 'picture-text--right' => $picture?->isImage && $block->raw('side') === 'right'])>
    @if ($picture?->isImage)
        <div class="picture-text-picture">
            @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 62rem) 29rem, (min-width: 40rem) 47vw, calc(100vw - 2rem)'])
        </div>
    @endif
    <div class="picture-text-words">
        @if ($block->has('title'))
            <h2>{{ $block->text('title') }}</h2>
        @endif
        {!! $block->html('text') !!}
    </div>
</div>
