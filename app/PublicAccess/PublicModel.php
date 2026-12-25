<?php

namespace App\PublicAccess;

/**
 * A model whose entries anyone may read, and what makes one of them public.
 *
 * It names the model and the field by id, so renaming either changes nothing
 * here.
 */
final class PublicModel
{
    /**
     * @param  int  $modelId  The ss_models id.
     * @param  string|null  $publishedField  The uuid of a checkbox field that must be ticked, or null when every entry that isn't in the trash is public.
     */
    public function __construct(
        public readonly int $modelId,
        public readonly ?string $publishedField,
    ) {}

    /**
     * Reads a row as it is stored or submitted. Anything missing or of the
     * wrong kind becomes empty, which PublicAccess::problems() then reports.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $model = $row['model_id'] ?? null;
        $field = is_string($row['published_field'] ?? null) ? trim($row['published_field']) : '';

        return new self(
            modelId: is_int($model) || (is_string($model) && ctype_digit($model)) ? (int) $model : 0,
            publishedField: $field === '' ? null : $field,
        );
    }

    /**
     * @return array{model_id: int, published_field: string|null}
     */
    public function toArray(): array
    {
        return ['model_id' => $this->modelId, 'published_field' => $this->publishedField];
    }
}
