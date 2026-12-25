{{-- One row for each entry in $items. The words come first, so a row with a picture and one without start alike. --}}
<ul class="entry-list">
    @foreach ($items as $item)
        @php($picture = $item->picture())
        <li @class(['has-picture' => $picture])>
            <div>
                <a href="{{ $item->url }}">{{ $item->title }}</a>
                @if ($item->listedDate() !== '')
                    <time datetime="{{ $item->listedDate('Y-m-d') }}">{{ $item->listedDate() }}</time>
                @endif
                @if ($item->ownDescription() !== '')
                    <p>{{ $item->ownDescription() }}</p>
                @endif
            </div>
            @if ($picture)
                @include('frontend::partials.image', ['file' => $picture, 'sizes' => '(min-width: 40rem) 14rem, 7rem'])
            @endif
        </li>
    @endforeach
</ul>
