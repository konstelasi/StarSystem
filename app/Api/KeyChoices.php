<?php

namespace App\Api;

use App\Access\Ability;
use App\Access\KeyAbility;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The permissions a form offers for a key, and reading back what was ticked.
 * The keys page and the page that connects an AI app both use it, so they
 * offer the same boxes in the same words.
 */
final class KeyChoices
{
    public function __construct(private readonly ApiKeys $keys) {}

    /**
     * The site's models with what the person may give for each.
     *
     * @param  list<string>  $without  Permissions this form doesn't offer.
     * @return list<array{id: int, label: string, group: string|null, held: list<string>}>
     */
    public function models(User $person, array $without = []): array
    {
        return array_values(SchemaModel::query()
            ->where('status', SchemaModel::ACTIVE)
            ->orderBy('group')
            ->orderBy('label')
            ->get(['id', 'label', 'group'])
            ->map(fn (SchemaModel $model) => [
                'id' => $model->id,
                'label' => $model->label,
                'group' => $model->group,
                'held' => array_values(array_diff($this->keys->givable($person, $model->id), $without)),
            ])->all());
    }

    /**
     * The permissions a key can hold on a model, one row each. One with a
     * narrower form carries it as `own`, and the form offers None, that or All.
     *
     * @param  list<string>  $without
     * @return list<array<string, mixed>>
     */
    public function rows(array $without = []): array
    {
        $labels = array_diff_key(KeyAbility::entries(), array_flip($without));
        $narrower = KeyAbility::narrower();
        $rows = [];

        foreach (array_diff_key($labels, array_flip($narrower)) as $ability => $label) {
            $row = ['key' => $ability, 'label' => $label];

            if (isset($narrower[$ability])) {
                $row['own'] = ['key' => $narrower[$ability], 'label' => $labels[$narrower[$ability]]];
                $row['choices'] = $ability === Ability::ENTRIES_VIEW
                    ? ['own' => 'Published only', 'all' => 'All, drafts too']
                    : ['own' => 'Only what it created', 'all' => 'Any entry'];
            }

            if ($ability === Ability::ENTRIES_PUBLISH) {
                $row['needs'] = KeyAbility::WRITING;
                $row['hint'] = 'Without this the key can change drafts only, and what it creates or restores is a draft until a person publishes it.';
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return list<array{key: string, label: string, held: bool}>
     */
    public function files(User $person): array
    {
        $held = $this->keys->givable($person);

        return array_map(
            fn (string $ability, string $label) => ['key' => $ability, 'label' => $label, 'held' => in_array($ability, $held, true)],
            array_keys(KeyAbility::files()),
            KeyAbility::files(),
        );
    }

    /**
     * What was ticked, by model, without what adds nothing.
     *
     * @param  array<int|string, list<string>>  $asked
     * @return array<int, list<string>>
     *
     * @throws ValidationException when a model is not one of this site's
     */
    public function ticked(array $asked): array
    {
        $known = SchemaModel::query()->where('status', SchemaModel::ACTIVE)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $models = [];

        foreach ($asked as $id => $abilities) {
            $abilities = KeyAbility::tidy($abilities);

            if ($abilities === []) {
                continue;
            }

            if (! ctype_digit((string) $id) || ! in_array((int) $id, $known, true)) {
                throw ValidationException::withMessages(['models' => 'One of those models is not on this site.']);
            }

            $models[(int) $id] = $abilities;
        }

        return $models;
    }
}
