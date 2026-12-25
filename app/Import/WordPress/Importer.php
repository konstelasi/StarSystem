<?php

namespace App\Import\WordPress;

use App\Access\AbilityRegistry;
use App\Access\SiteAccess;
use App\Entries\AddressFill;
use App\Entries\CheckedWrites;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Files\File;
use App\Files\FileRejected;
use App\Files\FileStore;
use App\Models\SchemaModel;
use App\Models\User;
use App\Models\WordPressImport;
use App\Models\WordPressImportLink;
use App\Models\WordPressImportRow;
use App\PublicAccess\PublishRule;
use App\Schema\SchemaManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use StarDust\Read\Entry;
use Throwable;

/**
 * Turns one row of an export into a file or an entry, and takes the entries
 * of an import back out again.
 *
 * A link is saved before the entry is written and completed after it, so a
 * request that dies in between is seen by the next one instead of writing
 * the entry twice.
 */
final class Importer
{
    /** A row that has cost this many requests is given up on. */
    private const MOST_ATTEMPTS = 3;

    /** The longest old address that is remembered. */
    private const MOST_PATH = 191;

    /** The longest text a filterable field holds. */
    private const MOST_TEXT = 4096;

    private const FOLDER = 'wordpress';

    private const PUBLISH = 'entries.publish';

    public function __construct(
        private readonly EntryManager $entries,
        private readonly FileStore $files,
        private readonly MediaDownloader $downloader,
        private readonly ContentConverter $converter,
        private readonly EntryChecks $checks,
        private readonly AbilityRegistry $abilities,
        private readonly SiteAccess $access,
        private readonly PublishRule $publishing,
        private readonly SchemaManager $schema,
        private readonly CheckedWrites $writes,
    ) {}

    /**
     * Whether the person who started an import may publish on a model. Where
     * no ability for publishing exists, whoever may import may publish.
     */
    public function mayPublish(?int $userId, SchemaModel $model): bool
    {
        if (! $this->abilities->exists(self::PUBLISH)) {
            return true;
        }

        $user = $userId === null ? null : User::query()->find($userId);

        return $user !== null && $this->access->allows($user, self::PUBLISH, $model->id);
    }

    /**
     * Brings in the next waiting row, files before posts so that content can
     * point at the copies. False when none is left.
     */
    public function next(WordPressImport $import): bool
    {
        $row = $this->waiting($import, WordPressImportRow::MEDIA) ?? $this->waiting($import, WordPressImportRow::POST);

        if ($row === null) {
            return false;
        }

        $row->attempts++;
        $row->save();

        if ($row->attempts > self::MOST_ATTEMPTS) {
            $this->finish($row, WordPressImportRow::FAILED, ['It stopped the server each time it was tried.']);

            return true;
        }

        try {
            $row->kind === WordPressImportRow::MEDIA ? $this->media($import, $row) : $this->post($import, $row);
        } catch (MediaRefused|FileRejected $e) {
            $this->finish($row, WordPressImportRow::FAILED, [$e->getMessage()]);
        } catch (LockTimeoutException) {
            // Somebody else is saving in this model, so the row waits and this try doesn't count.
            $row->attempts--;
            $row->save();
        } catch (Throwable $e) {
            report($e);
            $this->finish($row, WordPressImportRow::FAILED, ['It could not be saved. The error log has details.']);
        }

        return true;
    }

    /**
     * Moves one entry this import made to the trash, and forgets its link so
     * a later import can bring the post again. False when none is left.
     */
    public function undoNext(WordPressImport $import): bool
    {
        $link = WordPressImportLink::query()
            ->where('import_id', $import->id)
            ->where('kind', WordPressImportLink::ENTRY)
            ->orderBy('id')
            ->first();

        if ($link === null) {
            return false;
        }

        $model = $link->model_id === null ? null : SchemaModel::query()->find($link->model_id);

        if ($model !== null && ! $model->isDeleting() && $link->entry_id !== null) {
            $entry = $this->entries->get($model, $link->entry_id);

            if ($entry !== null && ! $this->entries->isTrashed($entry)) {
                $this->entries->trash($model, $entry);
            }
        }

        $link->delete();

        return true;
    }

    private function waiting(WordPressImport $import, string $kind): ?WordPressImportRow
    {
        return WordPressImportRow::query()
            ->where('import_id', $import->id)
            ->where('state', WordPressImportRow::WAITING)
            ->where('kind', $kind)
            ->orderBy('position')
            ->first();
    }

    /**
     * @param  list<string>  $notes
     */
    private function finish(WordPressImportRow $row, string $state, array $notes = []): void
    {
        $row->state = $state;
        $row->notes = $notes === [] ? null : $notes;
        $row->save();
    }

    private function link(WordPressImport $import, string $kind, int $wpId): ?WordPressImportLink
    {
        return WordPressImportLink::query()
            ->where('source', $import->source)
            ->where('kind', $kind)
            ->where('wp_id', $wpId)
            ->first();
    }

    private function media(WordPressImport $import, WordPressImportRow $row): void
    {
        $link = $this->link($import, WordPressImportLink::MEDIA, $row->wp_id);

        if ($link !== null && $link->file_id !== null && File::query()->whereKey($link->file_id)->exists()) {
            $this->finish($row, WordPressImportRow::SKIPPED, ['Already imported.']);

            return;
        }

        $url = (string) $row->payload['url'];
        $hosts = array_values(array_map('strval', (array) ($import->options['hosts'] ?? [])));
        $temporary = $this->downloader->download($url, $hosts);

        try {
            $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
            $file = $this->files->store(new UploadedFile($temporary, $name, null, null, true), self::FOLDER, $import->created_by);
        } finally {
            @unlink($temporary);
        }

        if (($row->payload['alt'] ?? '') !== '') {
            $this->files->describe($file, mb_substr((string) $row->payload['alt'], 0, 1000));
        }

        ($link ?? new WordPressImportLink)->fill([
            'import_id' => $import->id,
            'source' => $import->source,
            'kind' => WordPressImportLink::MEDIA,
            'wp_id' => $row->wp_id,
            'file_id' => $file->id,
            'url_hash' => self::urlHash($url),
        ])->save();

        $this->finish($row, WordPressImportRow::DONE);
    }

    private function post(WordPressImport $import, WordPressImportRow $row): void
    {
        $target = $import->options['types'][$row->post_type] ?? null;

        if ($target === null) {
            $this->finish($row, WordPressImportRow::IGNORED);

            return;
        }

        $model = SchemaModel::query()->whereKey($target['model_id'])->first();

        if ($model === null || $model->isDeleting()) {
            $this->finish($row, WordPressImportRow::FAILED, ['The model it was to go into has been deleted.']);

            return;
        }

        $link = $this->link($import, WordPressImportLink::ENTRY, $row->wp_id);

        if ($link !== null && $link->entry_id !== null) {
            $held = SchemaModel::query()->find($link->model_id);

            if ($held !== null && $this->entries->get($held, $link->entry_id) !== null) {
                $this->finish($row, WordPressImportRow::SKIPPED, ['Already imported.']);

                return;
            }

            // The entry or its model has been deleted for good since.
            $link->delete();
            $link = null;
        }

        // The content of a renamed field would be written under its old name.
        if ($this->schema->outOfStep($model)) {
            $this->finish($row, WordPressImportRow::FAILED, ["The last change to this model didn't finish. Finish it in the model builder, then import the file again."]);

            return;
        }

        // Asked for each post, since the model may have been opened to everyone
        // after the import began.
        $by = $import->created_by === null ? null : User::query()->find($import->created_by);
        $refused = $this->publishing->problems($model, [], null, $by)[''] ?? null;

        if ($refused !== null) {
            $this->finish($row, WordPressImportRow::FAILED, $refused);

            return;
        }

        $this->writes->run($model, fn () => $this->write($import, $row, $model, $target['mapping'], $link, $by));
    }

    /**
     * Writes a post's entry, or finds the one already written. It runs while
     * no other save of the model can pass the entry checks, so the address it
     * picks is still free when written.
     *
     * @param  array<string, string>  $mapping  Source => field key.
     */
    private function write(WordPressImport $import, WordPressImportRow $row, SchemaModel $model, array $mapping, ?WordPressImportLink $link, ?User $by): void
    {
        // An entry left by a request that died holds the address chosen then,
        // which now counts as taken, so it is looked for under that one.
        if ($link !== null) {
            [$values, $notes] = $this->values($import, $row, $model, $mapping, $link->slug);
            $written = $this->written($model, $values);

            if ($written !== null) {
                $link->update(['entry_id' => $written->id]);
                $this->rememberAddress($import, $row, $model, $written->id);
                $this->finish($row, WordPressImportRow::DONE, $notes);

                return;
            }
        }

        [$values, $notes] = $this->values($import, $row, $model, $mapping);
        $slugKey = $mapping['slug'] ?? null;

        // The same rules as an entry saved by hand.
        $problems = $this->checks->problems($model, $values, null, $by);

        if ($problems !== []) {
            $this->finish($row, WordPressImportRow::FAILED, [...$notes, ...array_merge(...array_values($problems))]);

            return;
        }

        $link ??= new WordPressImportLink;
        $link->fill([
            'import_id' => $import->id,
            'source' => $import->source,
            'kind' => WordPressImportLink::ENTRY,
            'wp_id' => $row->wp_id,
            'model_id' => $model->id,
            'slug' => $slugKey === null ? null : ($values[$slugKey] ?? null),
        ])->save();

        try {
            $entryId = $this->entries->create($model, $values, $import->created_by);
        } catch (Throwable $e) {
            $link->delete();

            throw $e;
        }

        $link->update(['entry_id' => $entryId]);
        $this->rememberAddress($import, $row, $model, $entryId);
        $this->finish($row, WordPressImportRow::DONE, $notes);
    }

    /**
     * Notes where the post was in WordPress, so an old link can lead to it
     * even when its new address differs. It is kept the way the website module
     * reads old addresses. What the owner wrote for that address stays.
     */
    private function rememberAddress(WordPressImport $import, WordPressImportRow $row, SchemaModel $model, int $entryId): void
    {
        $link = (string) ($row->payload['link'] ?? '');

        // "/?p=12", as a draft has, is not told apart by its path.
        if (parse_url($link, PHP_URL_QUERY) !== null) {
            return;
        }

        $path = trim(rawurldecode((string) parse_url($link, PHP_URL_PATH)), "/ \t\r\n");

        if (! mb_check_encoding($path, 'UTF-8')) {
            return;
        }

        // A server drops "index.php" before the path is compared.
        $path = (string) preg_replace('~^index\.php(/|$)~', '', mb_strtolower($path));

        if ($path === '' || mb_strlen($path) > self::MOST_PATH || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return;
        }

        $at = ['tenant_id' => $import->tenant_id, 'path' => $path];

        if (DB::table('ss_old_addresses')->where($at)->whereNotNull('target')->exists()) {
            return;
        }

        DB::table('ss_old_addresses')->updateOrInsert($at, ['model_id' => $model->id, 'entry_id' => $entryId, 'target' => null, 'created_at' => now()]);
    }

    /**
     * The newest entry holding exactly these values, which is what a request
     * that died after writing it left behind.
     *
     * @param  array<string, mixed>  $values
     */
    private function written(SchemaModel $model, array $values): ?Entry
    {
        foreach ($this->entries->page($model)->rows as $entry) {
            foreach ($values as $key => $value) {
                if (($entry->fields[$key] ?? null) != $value) {
                    continue 2;
                }
            }

            return $entry;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $mapping  Source => field key.
     * @param  string|null  $heldSlug  The address to use as it is, without making it unique.
     * @return array{array<string, mixed>, list<string>}
     */
    private function values(WordPressImport $import, WordPressImportRow $row, SchemaModel $model, array $mapping, ?string $heldSlug = null): array
    {
        $post = $row->payload;
        $converted = $this->converter->convert(
            (string) $post['content'],
            fn (string $url) => $this->copyOf($import, $url),
            (string) strtok($import->source, '/'),
            (bool) $post['elementor'],
        );
        $notes = $converted['notes'];
        $published = $post['status'] === 'publish' && ! $post['password'];

        match (true) {
            (bool) $post['password'] => $notes[] = 'It had a password in WordPress, so it was not published.',
            $post['status'] === 'private' => $notes[] = 'It was private in WordPress, so it was not published.',
            $post['status'] === 'future' => $notes[] = 'It was scheduled in WordPress, so it was not published.',
            default => null,
        };

        if ($published && isset($mapping['published']) && ! $this->mayPublish($import->created_by, $model)) {
            $published = false;
            $notes[] = 'You may not publish in this model, so it was not published.';
        }

        $source = [
            'title' => (string) $post['title'],
            // Made unique below, once the rest of the row is known.
            'slug' => isset($mapping['slug']) ? $this->slug($row) : '',
            'content' => $converted['html'],
            'excerpt' => trim(html_entity_decode(strip_tags((string) $post['excerpt']), ENT_QUOTES | ENT_HTML5)),
            'date' => $post['date'],
            'published' => $published,
            'author' => (string) $post['author'],
            'categories' => array_values((array) $post['categories']),
            'tags' => array_values((array) $post['tags']),
            'featured_image' => $this->image($import, (int) $post['thumbnail']),
        ];

        $fields = $model->fields->keyBy('key');
        $input = [];

        foreach ($mapping as $name => $key) {
            $field = $fields->get($key);
            $value = $source[$name] ?? null;

            if ($field === null) {
                continue;
            }

            if (is_array($value)) {
                $list = $field->type === 'checkboxes' || ($field->type === 'select' && ($field->settings['multiple'] ?? false));
                $value = match (true) {
                    $list => $value,
                    $field->type === 'select' => $value[0] ?? null,
                    default => implode(', ', $value),
                };
            }

            if (in_array($field->type, ['text', 'hidden'], true) && is_string($value) && mb_strlen($value) > self::MOST_TEXT) {
                $value = mb_substr($value, 0, self::MOST_TEXT);
                $notes[] = "The {$field->label} was too long and was cut short.";
            }

            if (in_array($field->type, ['checkboxes', 'file'], true) && ($value === [] || $value === null)) {
                continue;
            }

            $input[$key] = $value === '' ? null : $value;
        }

        $slugKey = $mapping['slug'] ?? null;

        if ($slugKey !== null && isset($input[$slugKey])) {
            $input[$slugKey] = $heldSlug ?? $this->unique($model, $slugKey, $row, $input);
        }

        $input = AddressFill::fill($model, $input);

        if ($model->fields->contains(fn ($field) => $field->required && ($input[$field->key] ?? null) === null)) {
            $notes[] = 'Some required fields are empty. Fill them in when you next edit it.';
        }

        return [$this->entries->normalizeFields($model, $input), $notes];
    }

    /**
     * The WordPress slug written the way a StarSystem address is.
     */
    private function slug(WordPressImportRow $row): string
    {
        $text = rawurldecode((string) $row->payload['slug']) ?: (string) $row->payload['title'];
        $slug = Str::limit(Str::slug($text), 100, '');

        return trim($slug, '-') ?: "post-{$row->wp_id}";
    }

    /**
     * The address made unique within the model by adding the WordPress id.
     *
     * @param  array<string, mixed>  $input  The row's values by field key.
     */
    private function unique(SchemaModel $model, string $key, WordPressImportRow $row, array $input): string
    {
        $slug = (string) $input[$key];

        $taken = WordPressImportLink::query()
            ->where('model_id', $model->id)
            ->where('slug', $slug)
            ->where('wp_id', '!=', $row->wp_id)
            ->exists()
            || isset($this->checks->problems($model, $input, null, null)[$key]);

        return $taken ? "{$slug}-{$row->wp_id}" : $slug;
    }

    private function image(WordPressImport $import, int $wpId): ?string
    {
        if ($wpId === 0) {
            return null;
        }

        $link = $this->link($import, WordPressImportLink::MEDIA, $wpId);

        return $link?->file_id === null ? null : File::query()->find($link->file_id)?->uuid;
    }

    /**
     * The address of our copy of an old file, as a path on this site so it
     * holds under any domain.
     */
    private function copyOf(WordPressImport $import, string $url): ?string
    {
        // Some sites write their uploads without the host.
        if (str_starts_with($url, '/wp-content/')) {
            $url = 'https://'.strtok($import->source, '/').$url;
        }

        if (! preg_match('/^(https?:)?\/\//i', $url)) {
            return null;
        }

        $link = WordPressImportLink::query()
            ->where('source', $import->source)
            ->where('kind', WordPressImportLink::MEDIA)
            ->where('url_hash', self::urlHash($url))
            ->first();
        $file = $link?->file_id === null ? null : File::query()->find($link->file_id);

        return $file === null ? null : route('files.show', ['uuid' => $file->uuid, 'name' => $file->original_name], false);
    }

    /**
     * One value for every way WordPress writes the address of an upload,
     * including its resized and scaled versions.
     */
    public static function urlHash(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $path = preg_replace('/(-\d+x\d+|-scaled)(?=\.[a-z0-9]+$)/i', '', $path) ?? $path;

        return hash('sha256', $host.$path);
    }
}
