<?php

namespace App\Access;

/**
 * What one account holds on one site: abilities for every model, and
 * abilities for particular models on top of those.
 *
 * A grant only ever allows, so every question here is answered by looking
 * for one grant that covers it.
 */
final readonly class Grants
{
    /**
     * @param  list<string>  $abilities  What is held for every model.
     * @param  array<int, list<string>>  $models  What is held for one model only, by model id.
     */
    public function __construct(
        public array $abilities = [],
        public array $models = [],
    ) {}

    /**
     * Whether the ability, or its own-entries form, is held for this model,
     * or for any model when none is given.
     */
    public function allows(string $ability, ?int $modelId = null): bool
    {
        $forms = array_filter([$ability, Ability::OWN[$ability] ?? null]);

        if (array_intersect($forms, $this->abilities) !== []) {
            return true;
        }

        if ($modelId !== null) {
            return array_intersect($forms, $this->models[$modelId] ?? []) !== [];
        }

        foreach ($this->models as $abilities) {
            if (array_intersect($forms, $abilities) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the ability reaches an entry whose author is $authorId when
     * $accountId is asking. An entry with no author is nobody's own.
     */
    public function allowsOnEntry(string $ability, ?int $authorId, ?int $accountId, ?int $modelId = null): bool
    {
        $held = $this->on($modelId);

        if (in_array($ability, $held, true)) {
            return true;
        }

        $own = Ability::OWN[$ability] ?? null;

        return $own !== null
            && $authorId !== null
            && $authorId === $accountId
            && in_array($own, $held, true);
    }

    /**
     * What is held for every model, plus what is held for this one when a
     * model is given.
     *
     * @return list<string>
     */
    public function on(?int $modelId): array
    {
        return $modelId === null
            ? $this->abilities
            : array_values(array_unique([...$this->abilities, ...($this->models[$modelId] ?? [])]));
    }

    /**
     * The same, counted the way handing out is: an ability for every entry
     * also stands for its own-entries form.
     *
     * @return list<string>
     */
    public function effective(?int $modelId = null): array
    {
        $held = $this->on($modelId);

        foreach (Ability::OWN as $full => $own) {
            if (in_array($full, $held, true)) {
                $held[] = $own;
            }
        }

        return array_values(array_unique($held));
    }
}
