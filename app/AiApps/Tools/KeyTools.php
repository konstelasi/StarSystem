<?php

namespace App\AiApps\Tools;

use App\Access\Ability;
use App\Access\AbilityRegistry;
use App\Access\SiteAccess;
use App\Api\ApiCaller;
use App\Models\ApiKey;
use App\Models\ApiKeyTool;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleLoader;
use App\Modules\ModuleTool;

/**
 * Which tools of modules a key may use.
 *
 * A person allows them one at a time, and the tick keeps a fingerprint of the
 * tool as that person read it. When an update changes anything in it, the tool
 * is off for the key until somebody ticks it again. Like every permission of a
 * key, a tick stays when the person who gave it loses the ability.
 */
final class KeyTools
{
    public function __construct(
        private readonly SiteAccess $access,
        private readonly AbilityRegistry $abilities,
    ) {}

    /**
     * @return array<string, ModuleTool> The tools this key may use now, by name.
     */
    public function usable(ApiCaller $caller): array
    {
        $marks = $this->marks($caller->key);

        return array_filter($this->all(), fn (ModuleTool $tool) => $this->against($caller, $tool, $marks) === null);
    }

    /**
     * Why this key may not use a tool: nobody ticked it, it changed since, or
     * it publishes and the key may publish nowhere. Null when it may.
     *
     * @return 'unticked'|'changed'|'publishing'|null
     */
    public function barrier(ApiCaller $caller, ModuleTool $tool): ?string
    {
        return $this->against($caller, $tool, $this->marks($caller->key));
    }

    /**
     * Every tool as the form of a key shows it to this person.
     *
     * @return list<array{name: string, mark: string, title: string, description: string, module: string, does: string, held: bool, needs: string, changed: bool, ticked: bool}>
     */
    public function choices(User $person, ?ApiKey $key = null): array
    {
        $marks = $this->marks($key);

        return array_values(array_map(fn (ModuleTool $tool) => [
            'name' => $tool->name,
            'mark' => $tool->mark(),
            'title' => $tool->title,
            'description' => $tool->description,
            'module' => $tool->module,
            'does' => $tool->does,
            'held' => $this->holds($person, $tool->ability),
            'needs' => $this->abilities->label($tool->ability),
            'changed' => isset($marks[$tool->name]) && $marks[$tool->name] !== $tool->mark(),
            'ticked' => ($marks[$tool->name] ?? null) === $tool->mark(),
        ], $this->all()));
    }

    /**
     * Whether this person may not give what a form asked for: a tool that
     * isn't there, one that reads otherwise than the form showed it, or one
     * whose ability they don't hold.
     *
     * @param  array<array-key, string>  $asked  The mark of each tool, by name, as the form showed it.
     */
    public function refused(User $person, array $asked): bool
    {
        $tools = $this->all();

        foreach ($asked as $name => $mark) {
            $tool = $tools[$name] ?? null;

            if ($tool === null || ! hash_equals($tool->mark(), $mark) || ! $this->holds($person, $tool->ability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the person holds what every tool of the key asked for, those of
     * modules that are off included.
     */
    public function heldBy(User $person, ApiKey $key): bool
    {
        foreach (ApiKeyTool::query()->where('key_id', $key->id)->distinct()->pluck('ability') as $ability) {
            if (! $this->holds($person, (string) $ability)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Makes the key's tools the ones asked for, among the modules that run
     * now. A tick for a module that is off stays, since no form could show it.
     *
     * @param  array<array-key, string>  $asked  The mark of each tool, by name, checked with refused().
     * @return array{added: list<string>, removed: list<string>} What a person allowed and took away, for the activity log.
     */
    public function sync(ApiKey $key, array $asked): array
    {
        $tools = $this->all();
        $running = app(ModuleLoader::class)->loaded();
        $rows = ApiKeyTool::query()->where('key_id', $key->id)->get()->keyBy('tool');
        $added = $removed = [];

        foreach ($asked as $name => $mark) {
            $tool = $tools[$name] ?? null;

            if ($tool === null || $rows->get($tool->name)?->mark === $mark) {
                continue;
            }

            ApiKeyTool::query()->updateOrCreate(
                ['key_id' => $key->id, 'tool' => $tool->name],
                ['module' => $tool->slug, 'title' => $tool->title, 'ability' => $tool->ability, 'mark' => $mark],
            );
            $added[] = "{$tool->title} ({$tool->module})";
        }

        foreach ($rows as $row) {
            if (! isset($asked[$row->tool]) && isset($running[$row->module])) {
                $row->delete();
                $removed[] = "{$row->title} ({$running[$row->module]->name})";
            }
        }

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * What the key's tools come to, one sentence each, for the pages about it.
     *
     * @return list<string>
     */
    public function sentences(ApiKey $key): array
    {
        $rows = ApiKeyTool::query()->where('key_id', $key->id)->orderBy('module')->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $tools = $this->all();
        $running = app(ModuleLoader::class)->loaded();
        $names = Module::query()->pluck('name', 'slug');
        // Asked of the role, since a revoked key holds nothing but is still described.
        $publishes = in_array(Ability::ENTRIES_PUBLISH, array_merge([], ...array_values($key->role->modelAbilities())), true);
        $sentences = [];

        foreach ($rows as $row) {
            $tool = $tools[$row->tool] ?? null;
            $module = isset($running[$row->module]) ? $running[$row->module]->name : ($names[$row->module] ?? $row->module);

            if ($tool === null) {
                // A module that runs without it no longer has the tool, so
                // there is nothing left to say.
                if (! isset($running[$row->module])) {
                    $sentences[] = "\"{$row->title}\" from {$module}, which is turned off";
                }
            } elseif ($row->mark !== $tool->mark()) {
                $sentences[] = "\"{$tool->title}\" from {$module} changed and waits to be allowed again";
            } else {
                $sentences[] = "Use \"{$tool->title}\" from {$module}".($tool->does === 'publishes' && ! $publishes ? ', once the key may publish' : '');
            }
        }

        return $sentences;
    }

    /**
     * How the list of what was saved names these tools, for those it knows.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    public function savedAs(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $tools = $this->all();
        $running = app(ModuleLoader::class)->loaded();
        $modules = Module::query()->pluck('name', 'slug');
        $rows = ApiKeyTool::query()->whereIn('tool', $names)->get()->keyBy('tool');
        $labels = [];

        foreach (array_unique($names) as $name) {
            $tool = $tools[$name] ?? null;
            $row = $rows->get($name);

            if ($tool !== null) {
                $labels[$name] = "Used \"{$tool->title}\" from {$tool->module}";
            } elseif ($row !== null) {
                $module = isset($running[$row->module]) ? $running[$row->module]->name : ($modules[$row->module] ?? $row->module);
                $labels[$name] = "Used \"{$row->title}\" from {$module}";
            }
        }

        return $labels;
    }

    /**
     * @return array<string, ModuleTool>
     */
    private function all(): array
    {
        return app(ModuleTools::class)->all();
    }

    /**
     * @return array<string, string> The mark of each ticked tool, by name.
     */
    private function marks(?ApiKey $key): array
    {
        return $key === null ? [] : ApiKeyTool::query()->where('key_id', $key->id)->pluck('mark', 'tool')->all();
    }

    /**
     * @param  array<string, string>  $marks
     * @return 'unticked'|'changed'|'publishing'|null
     */
    private function against(ApiCaller $caller, ModuleTool $tool, array $marks): ?string
    {
        return match (true) {
            ! isset($marks[$tool->name]) => 'unticked',
            ! hash_equals($marks[$tool->name], $tool->mark()) => 'changed',
            // No text of a language model reaches a public page without a
            // person or a key that may publish.
            $tool->does === 'publishes' && ! $caller->may(Ability::ENTRIES_PUBLISH) => 'publishing',
            default => null,
        };
    }

    /**
     * A module that is off has no abilities to ask about, so what the person's
     * own role holds counts, as when a role is handed on.
     */
    private function holds(User $person, string $ability): bool
    {
        if ($this->abilities->exists($ability)) {
            return $this->access->lacks($person, [$ability]) === [];
        }

        $role = $this->access->role($person);

        return $person->is_install_owner
            || ($role !== null && ($role->isAdministrator() || in_array($ability, $role->abilities(), true)));
    }
}
