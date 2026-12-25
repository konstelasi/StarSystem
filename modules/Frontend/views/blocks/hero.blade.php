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
@if (($picture = $block->file('picture'))?->isImage)
    @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 44rem) 42rem, calc(100vw - 2rem)', 'lazy' => ! $block->leads])
@endif
@if ($block->href('button_link') !== '' && $block->has('button_text'))
    <p><a class="block-button" href="{{ $block->href('button_link') }}">{{ $block->linkText('button_link') }}</a></p>
@endif
