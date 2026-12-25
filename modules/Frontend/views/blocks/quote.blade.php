@if ($block->has('text'))
    <figure>
        <blockquote class="multiline">{{ trim($block->text('text')) }}</blockquote>
        @if ($block->has('name') || $block->has('about'))
            <figcaption>{{ implode(', ', array_filter([$block->text('name'), $block->text('about')], fn ($words) => $words !== '')) }}</figcaption>
        @endif
    </figure>
@endif
