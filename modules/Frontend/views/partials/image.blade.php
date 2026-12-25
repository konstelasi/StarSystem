{{-- One picture with its smaller copies. It needs $file and $sizes, and $lazy unless it is at the top of the page. --}}
<img src="{{ $file->url }}"
    @if ($file->srcset !== '')
        srcset="{{ $file->srcset }}" sizes="{{ $sizes }}"
    @endif
    @if ($file->width && $file->height)
        width="{{ $file->width }}" height="{{ $file->height }}"
    @endif
    alt="{{ $file->alt }}"@if ($lazy ?? true) loading="lazy"@endif>
