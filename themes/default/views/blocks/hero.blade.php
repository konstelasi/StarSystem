{{-- With a picture, the words stand beside it. Without one they stand on the site's color. --}}
@php
    $picture = $block->file('picture')?->isImage ? $block->file('picture') : null;
    $button = $block->href('button_link') !== '' && $block->has('button_text');
    $words = $block->has('title') || $block->has('text') || $button;
@endphp
@if ($words || $picture)
    <div @class(['hero', 'hero--picture' => $words && $picture, 'hero--band' => $words && ! $picture])>
        @if ($words)
            <div class="hero-words">
                @if ($block->has('title'))
                    @if ($block->leads)
                        <h1>{{ $block->text('title') }}</h1>
                    @else
                        <h2>{{ $block->text('title') }}</h2>
                    @endif
                @endif
                @if ($block->has('text'))
                    @foreach (preg_split('/\R\s*\R/u', trim($block->text('text'))) ?: [] as $paragraph)
                        <p class="multiline">{{ $paragraph }}</p>
                    @endforeach
                @endif
                @if ($button)
                    <p><a class="block-button" href="{{ $block->href('button_link') }}">{{ $block->linkText('button_link') }}</a></p>
                @endif
            </div>
        @endif
        @if ($picture)
            <div class="hero-picture">
                @include('frontend::partials.image', ['file' => $picture, 'sizes' => $words ? '(min-width: 70rem) 29rem, (min-width: 52rem) 42vw, calc(100vw - 2rem)' : '(min-width: 70rem) 68rem, calc(100vw - 2rem)', 'lazy' => ! $block->leads])
            </div>
        @endif
    </div>
@endif
