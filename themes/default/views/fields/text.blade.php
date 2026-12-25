<div @class(['field', 'field--text', 'lead' => $field['part'] === 'description'])>
    @if ($field['part'] !== 'description')
        <p class="field-label">{{ $field['label'] }}</p>
    @endif
    <p>{{ $entry->text($field['key']) }}</p>
</div>
