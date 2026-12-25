<div @class(['field', 'field--textarea', 'lead' => $field['part'] === 'description'])>
    @if ($field['part'] !== 'description')
        <p class="field-label">{{ $field['label'] }}</p>
    @endif
    <p class="multiline">{{ $entry->text($field['key']) }}</p>
</div>
