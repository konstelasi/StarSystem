<?php

namespace App\Entries;

use App\Blocks\BlockList;
use App\Blocks\BlockTypeRegistry;
use App\Files\File;
use App\Models\SchemaField;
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
    public function __construct(
        private readonly BlockList $blocks,
        private readonly BlockTypeRegistry $blockTypes,
    ) {}

    /**
     * @param  array<string, mixed>  $fields  Normalized values, keyed by field key.
     * @return array<string, string> Messages keyed `fields.<key>`, and for a file in a block
     *                               `fields.<key>.<place of the block>.data.<value>`.
     */
    public function check(SchemaModel $model, array $fields, ?Entry $stored): array
    {
        $fresh = [];
        $accept = [];

        foreach ($model->fields as $field) {
            if (! array_key_exists($field->key, $fields)) {
                continue;
            }

            foreach ($this->added($field, $fields[$field->key], $stored?->fields[$field->key] ?? null) as [$place, $uuids, $allowed]) {
                if ($uuids !== []) {
                    $fresh[$place] = $uuids;
                    $accept[$place] = array_values(array_filter(array_map('trim', $allowed)));
                }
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
                    $errors[$key] = $problem;

                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * Puts back into blocks an app sent the files it couldn't see. A deleted
     * file is read as null, or is missing from a list, so sending a block back
     * would otherwise remove it, and restoring the file wouldn't bring it back.
     *
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    public function keepUnseen(array $sent, mixed $stored): array
    {
        $named = $this->blocks->fileIds($stored);

        if ($named === []) {
            return $sent;
        }

        $seen = $this->uuids(File::query()->whereIn('uuid', $named)->pluck('uuid')->all());
        $unseen = array_diff($named, $seen);
        $held = array_column(BlockList::read($stored), null, 'id');

        return array_map(function (mixed $block) use ($held, $unseen) {
            if (! is_array($block) || ! is_array($block['data'] ?? null) || ! is_string($block['id'] ?? null) || ! is_string($block['type'] ?? null)) {
                return $block;
            }

            $before = $held[$block['id']] ?? null;

            if (($before['type'] ?? null) !== $block['type']) {
                return $block;
            }

            foreach ($this->blockTypes->find($block['type'])?->fields() ?? [] as $field) {
                $gone = $field->type === 'file' ? array_values(array_intersect($this->uuids($before['data'][$field->key] ?? null), $unseen)) : [];
                $value = $block['data'][$field->key] ?? null;

                if ($gone === []) {
                    continue;
                }

                if (! ($field->settings['multiple'] ?? false)) {
                    $block['data'][$field->key] = $value ?? $gone[0];
                } elseif ($value === null || is_array($value)) {
                    $block['data'][$field->key] = [...(array) $value, ...array_diff($gone, $this->uuids($value))];
                }
            }

            return $block;
        }, $sent);
    }

    /**
     * The files this value names that the stored one didn't, for each place
     * that takes a file. Moving a picture to another block asks nothing.
     *
     * @return list<array{string, array<int, string>, array<array-key, mixed>}> The place, the files and the types it allows.
     */
    private function added(SchemaField $field, mixed $value, mixed $stored): array
    {
        if ($field->type === 'file') {
            return [["fields.{$field->key}", array_diff($this->uuids($value), $this->uuids($stored)), (array) ($field->settings['accept'] ?? [])]];
        }

        if ($field->type !== 'blocks') {
            return [];
        }

        $held = $this->blocks->fileIds($stored);
        $places = [];

        foreach (BlockList::read($value) as $position => $block) {
            foreach ($this->blockTypes->find($block['type'])?->fields() ?? [] as $inside) {
                if ($inside->type === 'file') {
                    $places[] = ["fields.{$field->key}.{$position}.data.{$inside->key}", array_diff($this->uuids($block['data'][$inside->key] ?? null), $held), (array) ($inside->settings['accept'] ?? [])];
                }
            }
        }

        return $places;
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
