@if ($entries !== [])
    @if ($block->has('title'))
        <h2>{{ $block->text('title') }}</h2>
    @endif
    @include('theme::partials.rows', ['items' => $entries])
@endif
