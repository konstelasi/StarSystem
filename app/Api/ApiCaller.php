<?php

namespace App\Api;

use App\Access\Ability;
use App\Access\Grants;
use App\Access\KeyAbility;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Http\Request;
use LogicException;

/**
 * Who is asking the content API, and the one permission check for both
 * kinds of caller: a key, or nobody known.
 *
 * A caller without a key is treated as a key that sees the published entries
 * of the public models. It is built here and holds nothing else, so there is
 * no setting that could let it write.
 */
final readonly class ApiCaller
{
    private function __construct(
        public ?ApiKey $key,
        private Grants $grants,
    ) {}

    public static function withKey(ApiKey $key): self
    {
        return new self($key, $key->grants());
    }

    /**
     * @param  list<int>  $publicModelIds
     */
    public static function withoutKey(array $publicModelIds): self
    {
        return new self(null, new Grants([], array_fill_keys($publicModelIds, [KeyAbility::ENTRIES_VIEW_PUBLISHED])));
    }

    /**
     * The caller of this request, which the `api.caller` middleware found.
     */
    public static function of(Request $request): self
    {
        $caller = $request->attributes->get(self::class);

        return $caller instanceof self ? $caller : throw new LogicException('This route needs the api.caller middleware.');
    }

    /**
     * Whether the caller holds a permission: for this model, for any model
     * when none is given, or for the site's files. For edit, trash, restore
     * and delete this is also true when only its own entries are covered, so
     * ask mayOnEntry() once the entry is known.
     */
    public function may(string $ability, ?int $modelId = null): bool
    {
        return $this->grants->allows($ability, $modelId);
    }

    /**
     * Whether the caller may do this to an entry of this model whose author
     * is $authorId, as EntryManager::createdBy() gives it.
     */
    public function mayOnEntry(string $ability, ?int $authorId, int $modelId): bool
    {
        return $this->grants->allowsOnEntry($ability, $authorId, $this->accountId(), $modelId);
    }

    /**
     * Whether the caller may do anything at all with this model. Where it
     * can't, the model is to look as if it didn't exist.
     */
    public function reaches(int $modelId): bool
    {
        return ($this->grants->models[$modelId] ?? []) !== [];
    }

    /**
     * What the caller holds on this model, own-entries forms by their own
     * names, for describing it.
     *
     * @return list<string>
     */
    public function abilitiesOn(int $modelId): array
    {
        return $this->grants->models[$modelId] ?? [];
    }

    /**
     * Whether the caller sees anything of this model. With this and without
     * seesDrafts() it gets published entries only.
     */
    public function sees(int $modelId): bool
    {
        return $this->grants->allows(KeyAbility::ENTRIES_VIEW_PUBLISHED, $modelId);
    }

    /**
     * Whether the caller sees every entry of this model, drafts included.
     */
    public function seesDrafts(int $modelId): bool
    {
        return $this->grants->allows(Ability::ENTRIES_VIEW, $modelId);
    }

    /**
     * Whether the caller decides the published box of this model's entries.
     * PublishRule, which EntryChecks asks on every save, refuses what this
     * says no to.
     */
    public function mayPublish(int $modelId): bool
    {
        return $this->grants->allows(Ability::ENTRIES_PUBLISH, $modelId);
    }

    /**
     * The account the caller acts as, for the author of what it writes and
     * for the activity log. Null without a key.
     */
    public function account(): ?User
    {
        return $this->key?->account;
    }

    public function accountId(): ?int
    {
        return $this->key?->user_id;
    }
}
