<?php

namespace App\Entries;

use App\Files\File;
use App\Models\SchemaModel;
use StarDust\Read\Entry;

/**
 * Whether the files a form picked can go into their fields. It runs where the
 * entry is saved, because only there is it known which files the entry held
 * already. Those are not asked about again, so a file deleted since doesn't
 * stop other edits.
 */
final class EntryFiles
{
    /**
     * @param  array<string, mixed>  $fields  Normalized values, keyed by field key.
     * @return array<string, string> Messages keyed `fields.<key>`.
     */
    public function check(SchemaModel $model, array $fields, ?Entry $stored): array
    {
        $fresh = [];
        $accept = [];

        foreach ($model->fields as $field) {
            if ($field->type !== 'file' || ! array_key_exists($field->key, $fields)) {
                continue;
            }

            $uuids = array_diff($this->uuids($fields[$field->key]), $this->uuids($stored?->fields[$field->key] ?? null));

            if ($uuids !== []) {
                $fresh[$field->key] = $uuids;
                $accept[$field->key] = array_values(array_filter(array_map('trim', (array) ($field->settings['accept'] ?? []))));
            }
        }

        if ($fresh === []) {
            return [];
        }

        // The site scope keeps another site's files out, and a deleted file is left out too.
        $files = File::query()->whereIn('uuid', array_merge(...array_values($fresh)))->get()
            ->keyBy(fn (File $file) => strtolower($file->uuid));
        $errors = [];

        foreach ($fresh as $key => $uuids) {
            foreach ($uuids as $uuid) {
                $file = $files->get($uuid);

                $problem = match (true) {
                    $file === null => 'The selected file does not exist.',
                    ! $this->allows($accept[$key], $file) => "\"{$file->original_name}\" isn't one of the allowed file types (".implode(', ', $accept[$key]).').',
                    default => null,
                };

                if ($problem !== null) {
                    $errors["fields.{$key}"] = $problem;

                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function uuids(mixed $value): array
    {
        return array_values(array_map(
            'strtolower',
            array_filter((array) $value, fn (mixed $uuid) => is_string($uuid) && $uuid !== ''),
        ));
    }

    /**
     * Each item is a MIME type, a MIME group such as `image/*`, or an
     * extension with or without its dot. No item allows any file.
     *
     * @param  list<string>  $accept
     */
    private function allows(array $accept, File $file): bool
    {
        $mime = strtolower($file->mime);
        $extension = $this->spelling($file->extension());

        foreach ($accept as $item) {
            $item = strtolower($item);

            $matches = match (true) {
                str_ends_with($item, '/*') => str_starts_with($mime, substr($item, 0, -1)),
                str_contains($item, '/') => $mime === $item,
                default => $extension === $this->spelling(ltrim($item, '.')),
            };

            if ($matches) {
                return true;
            }
        }

        return $accept === [];
    }

    private function spelling(string $extension): string
    {
        return $extension === 'jpeg' ? 'jpg' : $extension;
    }
}
