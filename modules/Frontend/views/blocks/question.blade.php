@if ($block->has('question'))
    <details>
        <summary>{{ $block->text('question') }}</summary>
        {!! $block->html('answer') !!}
    </details>
@endif
