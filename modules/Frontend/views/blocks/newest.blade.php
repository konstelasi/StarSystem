@if ($entries !== [])
    @if ($block->has('title'))
        <h2>{{ $block->text('title') }}</h2>
    @endif
    <ul class="entry-list">
        @foreach ($entries as $item)
            <li>
                <a href="{{ $item->url }}">{{ $item->title }}</a>
                <time datetime="{{ $item->created('Y-m-d') }}">{{ $item->created() }}</time>
                @if ($item->ownDescription() !== '')
                    <p>{{ $item->ownDescription() }}</p>
                @endif
            </li>
        @endforeach
    </ul>
@endif
