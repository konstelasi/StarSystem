<?php

namespace App\Api\Content;

use App\Access\Ability;
use App\Api\ApiCaller;
use App\Api\Refusal;
use App\Entries\EntryManager;
use App\Files\File;
use App\Files\FileKind;
use App\Files\FileRejected;
use App\Files\FileStore;
use App\Files\FileUses;
use App\Files\FolderPath;
use App\Files\UploadLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * The site's files for an API key: listing them, reading the details of one,
 * uploading and setting alt text. Every question can end in a Refusal.
 */
final class ContentFiles
{
    public const NAMES = ['limit', 'cursor', 'folder', 'kind'];

    private const LONGEST_ALT = 1000;

    /** How many entries that hold a file are read at once, to find a published one. */
    private const READ_AT_ONCE = 200;

    public function __construct(
        private readonly FileStore $store,
        private readonly FileForms $forms,
        private readonly UploadLimits $limits,
        private readonly FileUses $uses,
        private readonly EntryManager $entries,
    ) {}

    /**
     * One page of files, newest first.
     *
     * @param  array<string, mixed>  $query  Any of NAMES, as an app would send them.
     * @param  string|null  $text  Part of a name or a description. The HTTP addresses don't offer it.
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function list(ApiCaller $caller, array $query = [], ?string $text = null): array
    {
        $this->expect($caller, Ability::MEDIA_VIEW);

        foreach (array_keys($query) as $name) {
            if (! in_array($name, self::NAMES, true)) {
                throw Refusal::query((string) $name, "\"{$name}\" is not a name this address takes in the query.");
            }
        }

        $limit = ListQuery::limit($query['limit'] ?? null);
        $folder = isset($query['folder']) ? $this->folder($query['folder'], fn (string $message) => Refusal::query('folder', $message)) : null;
        $kind = $query['kind'] ?? null;

        if ($kind !== null && ! in_array($kind, FileKind::ALL, true)) {
            throw Refusal::query('kind', 'kind is one of '.implode(', ', FileKind::ALL).'.');
        }

        $list = (string) json_encode(['files', $folder, $kind, ...($text === null ? [] : [$text])]);
        $files = File::query()->orderByDesc('id');

        if (isset($query['cursor'])) {
            // The place is the public id, since the number behind it never
            // leaves the server. A file deleted meanwhile still marks its place.
            $last = File::withTrashed()->where('uuid', ListMark::read($query['cursor'], $list))->value('id');
            $files->where('id', '<', $last ?? throw Refusal::cursor());
        }

        if ($folder !== null) {
            $files->where('folder', $folder);
        }

        if ($kind !== null) {
            FileKind::constrain($files, [$kind]);
        }

        if ($text !== null) {
            $like = '%'.addcslashes($text, '\\%_').'%';
            $files->where(fn ($either) => $either->where('original_name', 'like', $like)->orWhere('alt', 'like', $like));
        }

        // One more than asked for tells whether there is another page.
        $found = $files->limit($limit + 1)->get();
        $page = $found->take($limit);

        return [
            'data' => array_values($page->map($this->forms->whole(...))->all()),
            'next_cursor' => $found->count() > $limit ? ListMark::write($page->last()?->uuid, $list) : null,
        ];
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function find(ApiCaller $caller, string $id): array
    {
        $this->expect($caller, Ability::MEDIA_VIEW);

        return ['data' => $this->forms->whole(File::query()->where('uuid', $id)->first() ?? throw Refusal::fileNotFound())];
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function upload(ApiCaller $caller, mixed $file, mixed $folder = null, mixed $alt = null): array
    {
        $this->expect($caller, Ability::MEDIA_UPLOAD);

        if (! $file instanceof UploadedFile || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw self::wrong('file', 'One file is required.');
        }

        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $file->getSize() > $this->limits->maxFileBytes()) {
            throw Refusal::tooLarge($this->limits->maxFileBytes(), '/body/file');
        }

        $folder = $this->folder($folder ?? '', fn (string $message) => self::wrong('folder', $message));

        $alt = self::alt($alt);

        try {
            $this->store->inspect($file);
        } catch (FileRejected $e) {
            throw Refusal::file($e->getMessage());
        }

        try {
            $stored = $this->store->store($file, $folder, $caller->accountId());
        } catch (FileRejected) {
            // It passed every check, so the server couldn't write it. The
            // store has already logged why.
            throw Refusal::serverError();
        }

        return ['data' => $this->forms->whole($alt === null ? $stored : $this->store->describe($stored, $alt))];
    }

    /**
     * Sets or removes the alt text of one file. Where visitors get the new
     * text at once, changing it also takes the permission to publish.
     *
     * @return array{data: array<string, mixed>}
     */
    public function describe(ApiCaller $caller, string $id, mixed $alt): array
    {
        $this->expect($caller, Ability::MEDIA_UPDATE);
        $alt = self::alt($alt);
        $file = File::query()->where('uuid', $id)->first() ?? throw Refusal::fileNotFound();

        // Sending the stored text again changes nothing, so it needs no more.
        if (trim((string) $alt) !== (string) $file->alt && $this->needsPublish($caller, $file)) {
            throw Refusal::permission('publish', 'Published pages show this file, and this key may not publish. Ask someone who may.', '/path/id');
        }

        return ['data' => $this->forms->whole($this->store->describe($file, $alt))];
    }

    /**
     * Refuses a caller that lacks this permission for files.
     *
     * @param  string  $ability  Ability::MEDIA_VIEW, MEDIA_UPLOAD or MEDIA_UPDATE.
     */
    public function expect(ApiCaller $caller, string $ability): void
    {
        if ($caller->key === null) {
            throw Refusal::keyRequired();
        }

        if (! $caller->may($ability)) {
            $word = match ($ability) {
                Ability::MEDIA_VIEW => 'see_files',
                Ability::MEDIA_UPLOAD => 'upload_files',
                default => 'edit_files',
            };

            throw Refusal::permission($word, "This key lacks the permission \"{$word}\".");
        }
    }

    /**
     * Whether visitors are shown the file somewhere this caller may not
     * publish.
     */
    private function needsPublish(ApiCaller $caller, File $file): bool
    {
        // The settings belong to no model, so publishing on any one will do.
        if (! $caller->may(Ability::ENTRIES_PUBLISH) && $this->uses->inSettings($file)) {
            return true;
        }

        $view = CallerView::of($caller);

        foreach ($this->uses->holding($file) as $modelId => $ids) {
            if ($caller->mayPublish($modelId)) {
                continue;
            }

            $model = $view->modelById($modelId);
            $public = $model === null ? null : $view->public($model);

            if ($public === null) {
                continue;
            }

            // Without a published box every entry on the list is public.
            if ($public->publishedField === null) {
                return true;
            }

            foreach (array_chunk($ids, self::READ_AT_ONCE) as $chunk) {
                foreach ($this->entries->getMany($model, $chunk) as $entry) {
                    if ($view->isPublished($model, $entry)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  callable(string): Refusal  $refuse
     */
    private function folder(mixed $folder, callable $refuse): string
    {
        if (! is_string($folder)) {
            throw $refuse('A folder is a path such as 2026/shop.');
        }

        try {
            return FolderPath::normalize($folder);
        } catch (FileRejected $e) {
            throw $refuse($e->getMessage());
        }
    }

    /**
     * The alt text as the admin takes it, where an empty one means none.
     */
    private static function alt(mixed $alt): ?string
    {
        $alt = is_string($alt) ? Str::trim($alt) : $alt;

        if ($alt !== null && (! is_string($alt) || mb_strlen($alt) > self::LONGEST_ALT)) {
            throw self::wrong('alt', 'alt is a text of at most '.self::LONGEST_ALT.' characters.');
        }

        return $alt;
    }

    private static function wrong(string $name, string $message): Refusal
    {
        return Refusal::validation([['pointer' => "/body/{$name}", 'message' => $message]]);
    }
}
