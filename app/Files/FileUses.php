<?php

namespace App\Files;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Entries\EntryChange;
use App\Entries\EntryLinks;
use App\Entries\EntryManager;
use App\Entries\EntryWritten;
use App\Models\SchemaModel;
use App\Models\User;
use App\Sites\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the list of which entries hold which file, brought up to date each
 * time an entry is written. An entry in the trash isn't on it.
 */
final class FileUses
{
    private const TABLE = 'ss_file_uses';

    /** Most entries named for one file. The rest are counted. */
    private const NAMED = 20;

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /** Field types whose value reads as a title. */
    private const TITLE_TYPES = ['text', 'textarea', 'email', 'url', 'number', 'select'];

    public function __construct(
        private readonly EntryManager $entries,
        private readonly SiteAccess $access,
        private readonly CurrentSite $site,
    ) {}

    public function record(EntryWritten $event): void
    {
        $entry = in_array($event->change, [EntryChange::Trashed, EntryChange::Deleted], true)
            ? null
            : $this->entries->get($event->model, $event->entryId);
        $uuids = $entry === null ? [] : $this->uuidsIn($entry->fields);

        $files = $uuids === [] ? [] : File::withoutGlobalScope('site')->withTrashed()
            ->where('tenant_id', $event->model->tenant_id)
            ->whereIn('uuid', $uuids)
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($event, $files) {
            $use = ['model_id' => $event->model->id, 'entry_id' => $event->entryId];

            DB::table(self::TABLE)->where($use)->delete();
            DB::table(self::TABLE)->insertOrIgnore(array_map(fn (int $file) => ['file_id' => $file, ...$use], $files));
        });
    }

    /**
     * The ids of the entries that hold a file, by model id, newest first.
     *
     * @return array<int, list<int>>
     */
    public function holding(File $file): array
    {
        $uses = [];

        foreach (DB::table(self::TABLE)->where('file_id', $file->id)->orderByDesc('entry_id')->get() as $use) {
            $uses[(int) $use->model_id][] = (int) $use->entry_id;
        }

        return $uses;
    }

    /**
     * The entries that use a file. All are counted, and those of a model
     * $viewer may see are named, up to 20. Also says whether the site's
     * settings hold the file, which no entry shows.
     *
     * @return array{total: int, entries: list<array{title: string, model: string, url: string}>, settings: bool}
     */
    public function of(File $file, User $viewer): array
    {
        $byModel = DB::table(self::TABLE)->where('file_id', $file->id)->orderByDesc('entry_id')->get()->groupBy('model_id');
        $models = SchemaModel::query()->with('fields')->whereIn('id', $byModel->keys())->get();
        $total = 0;
        $named = [];

        foreach ($models as $model) {
            if ($model->isDeleting()) {
                continue;
            }

            $ids = $byModel[$model->id]->pluck('entry_id')->map(fn ($id) => (int) $id)->values()->all();
            $total += count($ids);
            $room = self::NAMED - count($named);

            if ($room === 0 || ! $this->access->allows($viewer, Ability::ENTRIES_VIEW, $model->id)) {
                continue;
            }

            $title = $model->fields->first(fn ($field) => in_array($field->type, self::TITLE_TYPES, true))?->key;

            foreach ($this->entries->getMany($model, array_slice($ids, 0, $room)) as $entry) {
                $named[] = [
                    'title' => EntryLinks::text($entry, $title),
                    'model' => $model->label,
                    'url' => route('admin.models.entries.edit', ['model' => $model->id, 'entry' => $entry->id], false),
                ];
            }
        }

        return ['total' => $total, 'entries' => $named, 'settings' => $this->inSettings($file)];
    }

    /**
     * Whether the site's settings hold the file, under any name, so this
     * knows nothing of what modules keep there.
     */
    public function inSettings(File $file): bool
    {
        return str_contains(strtolower((string) json_encode($this->site->get()->settings)), strtolower($file->uuid));
    }

    /**
     * Every file id written anywhere in the values, alone as a file field
     * holds it or inside an address in formatted text.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function uuidsIn(array $values): array
    {
        $uuids = [];

        array_walk_recursive($values, function (mixed $value) use (&$uuids) {
            if (is_string($value) && preg_match_all(self::UUID, $value, $found) > 0) {
                foreach ($found[0] as $uuid) {
                    $uuids[strtolower($uuid)] = true;
                }
            }
        });

        return array_keys($uuids);
    }
}
