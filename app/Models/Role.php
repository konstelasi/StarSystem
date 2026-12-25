<?php

namespace App\Models;

use App\Access\AbilityRegistry;
use App\Sites\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * A named set of abilities. The built-in roles (Administrator, Editor,
 * Viewer) have no site and are locked; a role made for one site carries that
 * site's id as tenant_id and exists only there.
 *
 * Not site-scoped by a global scope, because the built-in roles must be
 * visible on every site. Use available() to list what the current site may
 * pick from.
 *
 * An API key keeps its permissions in a row here too. That row belongs to
 * the key alone, so available() leaves it out.
 *
 * @property int $id
 * @property int|null $tenant_id
 * @property string $name
 * @property bool $system
 * @property bool $is_api_key
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Role extends Model
{
    public const ADMINISTRATOR = 'Administrator';

    public const EDITOR = 'Editor';

    public const VIEWER = 'Viewer';

    protected $table = 'ss_roles';

    protected $fillable = ['tenant_id', 'name', 'system'];

    protected function casts(): array
    {
        return ['system' => 'boolean', 'is_api_key' => 'boolean'];
    }

    /**
     * The roles the current site can use: the built-in ones and its own.
     *
     * @param  Builder<Role>  $query
     * @return Builder<Role>
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_api_key', false)->where(fn (Builder $q) => $q
            ->whereNull('tenant_id')
            ->orWhere('tenant_id', app(CurrentSite::class)->tenantId()));
    }

    /**
     * The validation rule for a role someone on the current site may be given.
     */
    public static function existsHere(): Exists
    {
        return Rule::exists('ss_roles', 'id')
            ->where('is_api_key', false)
            ->where(fn ($query) => $query->whereNull('tenant_id')->orWhere('tenant_id', app(CurrentSite::class)->tenantId()));
    }

    /**
     * Whether this is the built-in Administrator role, not a custom one that
     * happens to hold many abilities.
     */
    public function isAdministrator(): bool
    {
        return $this->system && $this->tenant_id === null && $this->name === self::ADMINISTRATOR;
    }

    /**
     * One line on what someone with this role may do, for whoever hands it
     * out. The built-in roles are locked, so their lines are written out.
     */
    public function description(): string
    {
        return match ($this->system && $this->tenant_id === null ? $this->name : null) {
            self::ADMINISTRATOR => 'Can do everything on this site, including its users, roles and settings.',
            self::EDITOR => 'Writes, publishes and deletes entries and manages files. Can\'t change models, users or settings.',
            self::VIEWER => 'Can look at entries and files, and can\'t change anything.',
            default => 'A role made for this site. It may do what was chosen for it on the Roles page.',
        };
    }

    public static function builtIn(string $name): self
    {
        return static::query()->whereNull('tenant_id')->where('name', $name)->firstOrFail();
    }

    /**
     * What the role holds. The built-in Administrator holds every ability
     * that exists, a module's included, so it needs no row for each. Any
     * other role holds what its rows say.
     *
     * @return list<string>
     */
    public function abilities(): array
    {
        if ($this->isAdministrator()) {
            $all = app(AbilityRegistry::class)->all();
            sort($all);

            return $all;
        }

        $names = DB::table('ss_role_abilities')->where('role_id', $this->id)->orderBy('ability')->pluck('ability')->all();

        return array_values(array_map(strval(...), $names));
    }

    /**
     * What the role holds for particular models, on top of what it holds for
     * all of them, as the abilities by model id. The built-in Administrator
     * holds everything everywhere, so it has none.
     *
     * @return array<int, list<string>>
     */
    public function modelAbilities(): array
    {
        if ($this->isAdministrator()) {
            return [];
        }

        $rows = DB::table('ss_role_model_abilities')
            ->where('role_id', $this->id)
            ->orderBy('model_id')
            ->orderBy('ability')
            ->get(['model_id', 'ability']);

        $grants = [];

        foreach ($rows as $row) {
            $grants[(int) $row->model_id][] = (string) $row->ability;
        }

        return $grants;
    }

    /**
     * What changed between two sets of grants, by the model's label, for the
     * activity log: the abilities added and removed on each model.
     *
     * @param  array<int, list<string>>  $before
     * @param  array<int, list<string>>  $after
     * @return array<string, array{added?: list<string>, removed?: list<string>}>
     */
    public static function modelChanges(array $before, array $after): array
    {
        $ids = array_values(array_unique([...array_keys($before), ...array_keys($after)]));

        if ($ids === []) {
            return [];
        }

        $labels = SchemaModel::query()->whereIn('id', $ids)->pluck('label', 'id');
        $changes = [];

        foreach ($ids as $id) {
            $added = array_values(array_diff($after[$id] ?? [], $before[$id] ?? []));
            $removed = array_values(array_diff($before[$id] ?? [], $after[$id] ?? []));

            if ($added !== [] || $removed !== []) {
                $changes[(string) ($labels[$id] ?? "Model {$id}")] = array_filter(['added' => $added, 'removed' => $removed]);
            }
        }

        return $changes;
    }

    /**
     * Replace the role's per-model abilities with exactly these.
     *
     * @param  array<int, list<string>>  $grants  The abilities by model id.
     */
    public function syncModelAbilities(array $grants): void
    {
        DB::transaction(function () use ($grants) {
            DB::table('ss_role_model_abilities')->where('role_id', $this->id)->delete();

            $rows = [];

            foreach ($grants as $modelId => $abilities) {
                foreach (array_unique($abilities) as $ability) {
                    $rows[] = ['role_id' => $this->id, 'model_id' => $modelId, 'ability' => $ability];
                }
            }

            if ($rows !== []) {
                DB::table('ss_role_model_abilities')->insert($rows);
            }
        });
    }

    /**
     * Replace the role's abilities with exactly these.
     *
     * @param  list<string>  $abilities
     */
    public function syncAbilities(array $abilities): void
    {
        DB::transaction(function () use ($abilities) {
            DB::table('ss_role_abilities')->where('role_id', $this->id)->delete();

            DB::table('ss_role_abilities')->insert(array_map(
                fn (string $ability) => ['role_id' => $this->id, 'ability' => $ability],
                array_values(array_unique($abilities)),
            ));
        });
    }
}
