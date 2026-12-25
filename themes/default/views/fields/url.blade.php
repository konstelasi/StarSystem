@php($address = $entry->text($field['key']))
<div class="field field--url">
    <p class="field-label">{{ $field['label'] }}</p>
    {{-- Only an address that a page may link to becomes a link, so a stored javascript: address never does. --}}
    @if ($entry->href($field['key']) !== '')
        <p><a href="{{ $address }}" rel="noopener">{{ $address }}</a></p>
    @else
        <p>{{ $address }}</p>
    @endif
</div>
