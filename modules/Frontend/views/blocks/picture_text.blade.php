{{-- The picture comes first whichever side it is on, so a phone shows it above the text. --}}
<div @class(['picture-text', 'picture-text--right' => $block->raw('side') === 'right'])>
    @if (($picture = $block->file('picture'))?->isImage)
        <div class="picture-text-picture">
            @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 40rem) 20rem, calc(100vw - 2rem)'])
        </div>
    @endif
    <div class="picture-text-words">
        @if ($block->has('title'))
            <h2>{{ $block->text('title') }}</h2>
        @endif
        {!! $block->html('text') !!}
    </div>
</div>
