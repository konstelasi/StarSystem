<?php

namespace App\AiApps\Tools;

use App\Access\Ability;
use App\AiApps\SiteAddress;
use App\Api\ApiCaller;
use App\Api\Content\CallerView;
use App\Api\Content\ContentFiles;
use App\Api\Content\ContentReader;
use App\Api\Content\ContentWriter;
use App\Api\Refusal;
use App\Entries\EntryManager;
use App\Files\UploadLimits;
use App\Models\AiAppSave;
use App\Models\ApiKey;
use App\Models\SchemaModel;
use App\Net\FetchRefused;
use App\Net\PinnedDownload;
use Illuminate\Http\UploadedFile;

/**
 * The tools that save something. Whether the key may, and whether the values
 * are right, is for the writer of the content API to say. What is added here
 * is what an app needs beyond that: a new entry is a draft whatever the key
 * holds, going online is a tool of its own, and a long text can't be replaced
 * by an app that read only a part of it.
 *
 * The parameters of each method are the arguments of the tool by name.
 */
final class WritingTools
{
    /** The most one file from an address may hold, in bytes, where the site allows as much. */
    private const LARGEST_FETCH = 10 * 1024 * 1024;

    private readonly ApiKey $key;

    public function __construct(
        private readonly ApiCaller $caller,
        private readonly SiteAddress $address,
        private readonly ContentReader $reader,
        private readonly ContentWriter $writer,
        private readonly ContentFiles $files,
        private readonly SaveLog $log,
        private readonly PinnedDownload $download,
        private readonly UploadLimits $limits,
        private readonly EntryManager $entries,
        private readonly BlockTexts $blockTexts,
    ) {
        $this->key = $caller->key ?? throw Refusal::keyRequired();
    }

    /**
     * @param  array<string, mixed>|object  $fields
     * @return array<string, mixed>
     */
    public function createEntry(string $model, array|object $fields): array
    {
        $fields = (array) $fields;
        $this->writer->expect($this->caller, $model, Ability::ENTRIES_CREATE);
        [$described, $box] = $this->model($model);

        // An app that copies the shape of an entry it read says false itself,
        // and a new entry is a draft anyway.
        if ($box !== null && ($fields[$box] ?? null) === false) {
            unset($fields[$box]);
        }

        $this->mustNotPublish($described, $box, $fields);

        return $this->log->run($this->key, 'create_entry', ['model' => $model, 'fields' => $fields], function () use ($model, $described, $box, $fields) {
            $entry = $this->writer->create($this->caller, $model, $box === null ? $fields : [...$fields, $box => false])['data'];

            return [
                $this->saved($described, $entry, $this->aboutNew($described, $box, $entry)),
                ['model_id' => $described->id, 'entry_id' => $entry['id']],
            ];
        }, function (AiAppSave $first) use ($model, $described) {
            try {
                $entry = $this->reader->entry($this->caller, $model, (int) $first->entry_id)['data'];
            } catch (Refusal $e) {
                // A key can be allowed to write and not to read back.
                if ($e->reason === 'entry_not_found' && $this->caller->seesDrafts($described->id)) {
                    return null;
                }

                $entry = ['id' => $first->entry_id, 'model' => $model];
            }

            return $this->saved($described, $entry, 'This was already saved a moment ago, so no second entry was made.');
        });
    }

    /**
     * @param  array<string, mixed>|object  $fields
     * @param  list<array{field: string, find: string, with: string}>  $replace
     * @return array<string, mixed>
     */
    public function updateEntry(string $model, int $id, int $version, array|object $fields = [], array $replace = []): array
    {
        $sent = ['model' => $model, 'id' => $id, 'version' => $version, 'fields' => $fields, 'replace' => $replace];
        $fields = (array) $fields;

        if ($fields === [] && $replace === []) {
            throw Refusal::malformed('Send "fields", "replace" or both.', '/arguments');
        }

        $this->writer->expect($this->caller, $model, Ability::ENTRIES_UPDATE);
        [$described, $box] = $this->model($model);
        $this->mustNotPublish($described, $box, $fields);

        return $this->log->run($this->key, 'update_entry', $sent, function () use ($described, $id, $version, $fields, $replace) {
            $entry = $this->change($described, $id, $version, [...$fields, ...$this->replaced($described, $id, $version, $fields, $replace)]);

            return [
                $this->saved($described, $entry, ($entry['published'] ?? false)
                    ? 'Saved. The entry is published, so visitors see the change now.'
                    : 'Saved. The entry is not published, so visitors don\'t see it.'),
                ['model_id' => $described->id, 'entry_id' => $id],
            ];
        });
    }

    /**
     * @param  array<string, mixed>|object  $fields
     * @param  list<array{field: string, find: string, with: string}>  $replace
     * @return array<string, mixed>
     */
    public function proposeChange(string $model, int $id, int $version, string $reason, array|object $fields = [], array $replace = []): array
    {
        $sent = ['model' => $model, 'id' => $id, 'version' => $version, 'reason' => $reason, 'fields' => $fields, 'replace' => $replace];
        $fields = (array) $fields;

        if ($fields === [] && $replace === []) {
            throw Refusal::malformed('Send "fields", "replace" or both.', '/arguments');
        }

        $this->writer->expect($this->caller, $model, Ability::ENTRIES_UPDATE);
        [$described, $box] = $this->model($model);
        $this->mustNotPublish($described, $box, $fields);

        return $this->log->run($this->key, 'propose_change', $sent, function () use ($model, $described, $id, $version, $reason, $fields, $replace) {
            $fields = [...$fields, ...$this->replaced($described, $id, $version, $fields, $replace)];
            $this->writer->propose($this->caller, $model, $id, $fields, $version, trim($reason) === '' ? null : trim($reason));

            return [
                $this->saved($described, ['id' => $id, 'model' => $model, 'version' => $version], 'The suggestion is waiting for a person. Nothing has changed yet. They can look at it at the review_url.'),
                ['model_id' => $described->id, 'entry_id' => $id],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function setPublished(string $model, int $id, int $version, bool $published): array
    {
        $this->writer->expect($this->caller, $model, Ability::ENTRIES_UPDATE);
        [$described, $box, $public] = $this->model($model);

        if ($box === null) {
            $offline = $this->caller->may(Ability::ENTRIES_TRASH, $described->id) ? ' trash_entry takes one offline.' : '';

            throw Refusal::malformed($public
                ? "Everything in this model is public, so its entries can't be put online or taken offline one by one.{$offline}"
                : 'This model is not public, so none of its entries can be put online. A person can open it in the admin under Public access.', ToolArguments::at('model'));
        }

        return $this->log->run($this->key, 'set_published', ['model' => $model, 'id' => $id, 'version' => $version, 'published' => $published], function () use ($described, $box, $id, $version, $published) {
            $entry = $this->change($described, $id, $version, [$box => $published], ToolArguments::at('published'));

            return [
                $this->saved($described, $entry, $published ? 'The entry is online now, and everyone can see it.' : 'The entry is offline now, and visitors can\'t see it.'),
                ['model_id' => $described->id, 'entry_id' => $id],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function trashEntry(string $model, int $id, int $version): array
    {
        $this->writer->expect($this->caller, $model, Ability::ENTRIES_TRASH);
        [$described] = $this->model($model);

        return $this->log->run($this->key, 'trash_entry', ['model' => $model, 'id' => $id, 'version' => $version], function () use ($model, $described, $id, $version) {
            $entry = $this->writer->trash($this->caller, $model, $id, $version)['data'];

            return [
                $this->saved($described, $entry, 'Moved to the trash, so visitors can\'t see it. A person can restore it in the admin.'),
                ['model_id' => $described->id, 'entry_id' => $id],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function addFileFromAddress(string $address, ?string $name = null, ?string $alt = null): array
    {
        $this->files->expect($this->caller, Ability::MEDIA_UPLOAD);

        return $this->log->run($this->key, 'add_file_from_address', ['address' => $address, 'name' => $name, 'alt' => $alt], function () use ($address, $name, $alt) {
            $this->log->mayFetch($this->key);
            $path = $this->fetched($address);

            try {
                $file = $this->files->upload($this->caller, new UploadedFile($path, $name ?? self::nameIn($address), test: true), alt: $alt)['data'];
            } catch (Refusal $e) {
                // The app sent an address, so that is what it can change.
                throw $e->pointer === '/body/file' ? new Refusal($e->reason, $e->status, $e->getMessage(), ToolArguments::at('address'), $e->details) : $e;
            } finally {
                @unlink($path);
            }

            return [
                ['message' => 'Copied into the site\'s files. Use its id in a file field.', 'site_content' => $file],
                ['file_id' => $file['id']],
            ];
        }, function (AiAppSave $first) {
            try {
                $file = $this->files->find($this->caller, (string) $first->file_id)['data'];
            } catch (Refusal $e) {
                if ($e->reason === 'file_not_found') {
                    return null;
                }

                $file = ['id' => $first->file_id];
            }

            return ['message' => 'This file was already copied a moment ago, so no second copy was made.', 'site_content' => $file];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function updateFile(string $id, string $alt): array
    {
        $this->files->expect($this->caller, Ability::MEDIA_UPDATE);

        return $this->log->run($this->key, 'update_file', ['id' => $id, 'alt' => $alt], function () use ($id, $alt) {
            try {
                $file = $this->files->describe($this->caller, $id, $alt)['data'];
            } catch (Refusal $e) {
                // An app has no way to suggest this one to a person.
                throw ($e->details['permission'] ?? null) === 'publish'
                    ? new Refusal($e->reason, $e->status, 'Published pages show this file, and this connection may not publish. Ask a person to change the alt text in the admin.', $e->pointer, $e->details)
                    : $e;
            }

            return [
                ['message' => $file['alt'] === null ? 'Saved. The file has no alt text now.' : 'Saved. Every page that shows the file uses this text now.', 'site_content' => $file],
                ['file_id' => $file['id']],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  string|null  $at  The argument to name when the app may not make this change, where it sent no field.
     * @return array<string, mixed>
     */
    private function change(SchemaModel $model, int $id, int $version, array $fields, ?string $at = null): array
    {
        try {
            return $this->writer->update($this->caller, $model->slug, $id, $fields, $version)['data'];
        } catch (Refusal $e) {
            if ($e->reason !== 'permission_denied') {
                throw $e;
            }

            // A change to the fields of a published entry can wait for a
            // person, and going online or offline can't.
            $message = $at === null && $e->pointer === '/path/id' && ($e->details['permission'] ?? null) === 'publish'
                ? 'This entry is published, and this connection may not publish. Use propose_change to suggest the change to a person.'
                : $e->getMessage();

            // Where a person can do what the app may not.
            throw new Refusal($e->reason, $e->status, $message, $at ?? $e->pointer, [...$e->details, 'review_url' => $this->address->review($model->id, $id)]);
        }
    }

    /**
     * Each field that has passages to change, as a whole: a text, or for a
     * text inside a block the list of all blocks. A passage is looked for in
     * the text as read_entry gives it, which is the one the app knows, so
     * hidden parts of a rich text go when it is saved.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{field: string, find: string, with: string}>  $replace
     * @return array<string, mixed>
     */
    private function replaced(SchemaModel $model, int $id, int $version, array $fields, array $replace): array
    {
        $entry = $this->reader->entry($this->caller, $model->slug, $id)['data'];
        $shown = (array) $entry['fields'];

        if ($entry['version'] !== $version) {
            throw Refusal::versionConflict($entry['version']);
        }

        $this->mustHaveReadWhole($model, $shown, $fields);

        // By the name in "replace", so two passages of one text add up.
        $texts = [];

        foreach ($replace as $n => ['field' => $name, 'find' => $find, 'with' => $with]) {
            $inside = BlockTexts::split($name);
            $key = $inside['field'] ?? $name;
            $at = ToolArguments::at('replace', $n, 'field');

            if (! $model->fields->contains('key', $key)) {
                throw Refusal::malformed("This model has no field \"{$name}\".", $at);
            }

            if (array_key_exists($key, $fields)) {
                throw Refusal::malformed("\"{$key}\" is in both \"fields\" and \"replace\". Use one of them.", $at);
            }

            if ($inside === null && $model->fields->where('type', 'blocks')->contains('key', $name)) {
                throw Refusal::malformed("\"{$name}\" holds blocks. Name one text in it, such as \"{$name}.k3f9a2c1.title\", or send the whole list in \"fields\".", $at);
            }

            if ($inside === null && ! $model->fields->whereIn('type', ['text', 'textarea', 'rich_text', 'code'])->contains('key', $name)) {
                throw Refusal::malformed("\"{$name}\" is not a text, so it is changed with \"fields\".", $at);
            }

            $text = $texts[$name] ?? (string) ($inside === null ? ($shown[$name] ?? '') : $this->blockTexts->find($model, $shown, $name, $at));
            $times = substr_count($text, $find);

            if ($times !== 1) {
                throw new Refusal('validation_failed', 422, $times === 0
                    ? "This passage is not in \"{$name}\". Send it exactly as read_entry returns it, HTML tags included."
                    : "This passage is in \"{$name}\" {$times} times. Send more of the text around it, so that it occurs once.", ToolArguments::at('replace', $n, 'find'), ['times' => $times]);
            }

            $texts[$name] = str_replace($find, $with, $text);
        }

        return $this->gathered($model, $id, $texts);
    }

    /**
     * A text that read_entry gives only a part of can't be sent back whole,
     * since the rest would be lost.
     *
     * @param  array<string, mixed>  $shown
     * @param  array<string, mixed>  $fields
     */
    private function mustHaveReadWhole(SchemaModel $model, array $shown, array $fields): void
    {
        foreach ($fields as $name => $value) {
            if (is_string($shown[$name] ?? null) && mb_strlen($shown[$name]) > Texts::PART) {
                throw Refusal::malformed("\"{$name}\" holds a longer text than read_entry gives at once, so sending it whole could lose a part. Use \"replace\" to change a passage.", ToolArguments::at('fields', $name));
            }

            if ($model->fields->where('type', 'blocks')->contains('key', $name)
                && ($lost = $this->blockTexts->lost($model, $name, $shown, $value)) !== null) {
                throw Refusal::malformed("read_entry gives only a part of \"{$lost}\", so this list could lose the rest. Send that text whole, as read by its name, or change a passage of it with \"replace\".", ToolArguments::at('fields', $name));
            }
        }
    }

    /**
     * The changed texts by field. The blocks of a field are sent whole, so
     * the other blocks are taken as they are stored.
     *
     * @param  array<string, string>  $texts  By the name in "replace".
     * @return array<string, mixed>
     */
    private function gathered(SchemaModel $model, int $id, array $texts): array
    {
        $changed = [];
        $lists = [];
        $stored = null;

        foreach ($texts as $name => $text) {
            $inside = BlockTexts::split($name);

            if ($inside === null) {
                $changed[$name] = $text;

                continue;
            }

            ['field' => $field, 'id' => $block, 'key' => $key] = $inside;
            $stored ??= $this->entries->get($model, $id)->fields ?? throw Refusal::entryNotFound();
            $lists[$field] = $this->blockTexts->put($lists[$field] ?? $this->blockTexts->written($stored[$field] ?? null), $block, $key, $text);
        }

        return [...$changed, ...$lists];
    }

    /**
     * The model, the name of the box that puts its entries online when it has
     * one, and whether it is public at all.
     *
     * @return array{SchemaModel, string|null, bool}
     */
    private function model(string $name): array
    {
        $view = CallerView::of($this->caller);
        $model = $view->model($name);
        $public = $view->public($model);

        return [
            $model,
            $public?->publishedField === null ? null : $model->fields->firstWhere('id', $public->publishedField)?->key,
            $public !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function mustNotPublish(SchemaModel $model, ?string $box, array $fields): void
    {
        if ($box !== null && array_key_exists($box, $fields)) {
            $who = $this->maySetPublished($model) ? 'only set_published changes it' : 'this connection may not change it';

            throw Refusal::malformed("\"{$box}\" decides whether an entry is online, and {$who}.", ToolArguments::at('fields', $box));
        }
    }

    private function maySetPublished(SchemaModel $model): bool
    {
        return $this->caller->mayPublish($model->id) && $this->caller->may(Ability::ENTRIES_UPDATE, $model->id);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function aboutNew(SchemaModel $model, ?string $box, array $entry): string
    {
        return match (true) {
            $entry['published'] ?? false => 'Saved. Everything in this model is public, so visitors can see it now.',
            $box === null => 'Saved. This model is not public, so visitors can\'t see it.',
            $this->maySetPublished($model) => 'Saved as a draft. Visitors can\'t see it yet. When the person wants it online, use set_published.',
            default => 'Saved as a draft. Visitors can\'t see it until a person publishes it at the review_url.',
        };
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{message: string, review_url: string, site_content: array<string, mixed>}
     */
    private function saved(SchemaModel $model, array $entry, string $message): array
    {
        unset($entry['fields']);

        return ['message' => $message, 'review_url' => $this->address->review($model->id, $entry['id']), 'site_content' => $entry];
    }

    private function fetched(string $address): string
    {
        try {
            return $this->download->toFile($address, min(self::LARGEST_FETCH, $this->limits->maxFileBytes()));
        } catch (FetchRefused $e) {
            throw new Refusal('file_refused', 422, $e->getMessage(), ToolArguments::at('address'));
        }
    }

    private static function nameIn(string $address): string
    {
        return rawurldecode(basename((string) parse_url($address, PHP_URL_PATH))) ?: 'file';
    }
}
