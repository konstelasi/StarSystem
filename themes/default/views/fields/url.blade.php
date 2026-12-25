@php($address = $entry->text($field['key']))
<div class="field field--url">
    <p class="field-label">{{ $field['label'] }}</p>
    {{-- Only a web address or a path on this site becomes a link, so a stored javascript: address never does. --}}
    @if (preg_match('~\A(?:https?://\S+|/(?![/\\\\])[^\s\\\\]*)\z~i', $address))
        <p><a href="{{ $address }}" rel="noopener">{{ $address }}</a></p>
    @else
        <p>{{ $address }}</p>
    @endif
</div>
