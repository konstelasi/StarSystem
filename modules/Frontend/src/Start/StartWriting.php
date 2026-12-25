<?php

namespace Modules\Frontend\Start;

use App\Access\Ability;
use App\Access\SiteAccess;
use App\Ai\Assistant;
use App\Ai\NewPictures;
use App\Blocks\BlockList;
use App\Blocks\BlockTypeRegistry;
use App\Entries\CheckedWrites;
use App\Entries\EntryChangedException;
use App\Entries\EntryChecks;
use App\Entries\EntryManager;
use App\Entries\HtmlCleaner;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublicAccess;
use App\Schema\SchemaManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Frontend\AddressLookup;
use Modules\Frontend\FrontendSettings;
use StarDust\Read\Entry;

/**
 * Whether a first draft of pages can be written into a starter site, which of
 * the pages it made are still as it left them, and the saving of one page. A
 * page is checked and written as one saved by hand is.
 */
final class StartWriting
{
    /** How many numbers are tried for an address before giving up. */
    private const MOST_ADDRESSES = 30;

    public function __construct(
        private readonly StarterSite $starter,
        private readonly SiteAccess $access,
        private readonly SchemaManager $schema,
        private readonly EntryManager $entries,
        private readonly PublicAccess $public,
        private readonly EntryChecks $checks,
        private readonly CheckedWrites $writes,
        private readonly BlockTypeRegistry $types,
        private readonly HtmlCleaner $cleaner,
        private readonly Assistant $assistant,
        private readonly OwnFacts $facts,
        private readonly FrontendSettings $settings,
        private readonly AddressLookup $addresses,
    ) {}

    /**
     * The model of the starter's pages, or null when no draft can be written
     * into it: the starter isn't made or its box is closed, or someone changed
     * the model in a way that leaves no place for one.
     */
    public function model(): ?SchemaModel
    {
        $model = $this->starter->state() === 'done' ? $this->starter->pagesModel() : null;

        if ($model === null || $model->isDeleting() || $this->schema->outOfStep($model)) {
            return null;
        }

        $types = $model->fields->pluck('type', 'key');

        if ($types->get('body') !== 'blocks' || ! $types->has('title') || ! $types->has('address') || $types->get('published') !== 'checkbox') {
            return null;
        }

        // With every entry public, a draft would be online as soon as it is saved.
        $public = $this->public->forModel($model);

        return $public !== null && $public->publishedField === null ? null : $model;
    }

    /**
     * Whether the account could set up the starter site and add pages to it.
     */
    public function allows(User $user, SchemaModel $model): bool
    {
        return $this->starter->allows($user) && $this->access->allows($user, Ability::ENTRIES_CREATE, $model->id);
    }

    /**
     * What the dashboard shows under the finished starter site: the addresses
     * the drafts are written through, or for a site with no provider the way to
     * connect one. Null for an account that may do neither.
     *
     * @return array{plan_url: string, page_url: string, save_url: string}|array{connect_url: string}|null
     */
    public function offer(User $user): ?array
    {
        $model = $this->model();

        if ($model === null || ! $this->allows($user, $model)) {
            return null;
        }

        if (! $this->assistant->connected()) {
            return $this->access->allows($user, Ability::AI_MANAGE) ? ['connect_url' => route('admin.ai.show', absolute: false)] : null;
        }

        return $this->access->allows($user, Ability::AI_USE) ? [
            'plan_url' => route('frontend.start.plan', absolute: false),
            'page_url' => route('frontend.start.page', absolute: false),
            'save_url' => route('frontend.start.save', absolute: false),
        ] : null;
    }

    /**
     * The home, about or contact page the starter made, when nobody has saved
     * it since and this account may fill it in. The home page is online from
     * the start. The other two count only while they are drafts.
     */
    public function untouched(SchemaModel $model, string $name, User $user): ?Entry
    {
        $id = $this->starter->entryId($name);
        $entry = $id === null ? null : $this->entries->get($model, $id);

        if ($entry === null || $this->entries->isTrashed($entry) || $this->entries->version($entry) !== 1
            || ($name !== 'home' && (bool) ($entry->fields['published'] ?? false))) {
            return null;
        }

        return $this->access->mayOnEntry($user, Ability::ENTRIES_UPDATE, $this->entries->createdBy($entry), $model->id) ? $entry : null;
    }

    /**
     * Whether the site already has the page that is proposed: the starter's own
     * About or Contact, or one at the address the title would give.
     *
     * @param  'home'|'about'|'contact'|'new'  $kind
     */
    public function exists(SchemaModel $model, string $kind, string $title, User $user): bool
    {
        // Someone who may not see the entries isn't told which there are.
        if (! $this->access->allows($user, Ability::ENTRIES_VIEW, $model->id)) {
            return false;
        }

        $id = $kind === 'new' ? null : $this->starter->entryId($kind);
        $entry = $id === null ? null : $this->entries->get($model, $id);

        if ($entry !== null && ! $this->entries->isTrashed($entry)) {
            return true;
        }

        // Asked of the pages alone, since the entry checks also refuse addresses
        // no page has, such as "admin".
        $slug = $this->slug($title);

        foreach ($slug === '' ? [] : $this->settings->routes() as $route) {
            if ($route->modelId === $model->id) {
                return $this->addresses->taken($model, $route, $slug, null);
            }
        }

        return false;
    }

    /**
     * Saves a page the person has read. The home, about and contact pages the
     * starter made are filled in while untouched. Otherwise about and contact
     * become a new draft, and the home page is left alone.
     *
     * @param  'home'|'about'|'contact'|'new'  $kind
     * @param  array<array-key, mixed>  $blocks  As a browser sent them.
     * @return array{id: int, published: bool}
     *
     * @throws ValidationException
     */
    public function save(SchemaModel $model, string $kind, string $title, array $blocks, User $user): array
    {
        try {
            return $this->writes->run($model, function () use ($model, $kind, $title, $blocks, $user) {
                $entry = $kind === 'new' ? null : $this->untouched($model, $kind, $user);

                if ($entry === null && $kind === 'home') {
                    $this->refuse('The home page has changed since the starter site made it, so it stays as it is. Open it to change it.');
                }

                $written = ['title' => $title, 'body' => $this->wordsOf($blocks)];

                if ($kind === 'home' && $this->hasGap($written)) {
                    $this->refuse('The home page is online, and this text still has a gap in square brackets. Leave it out, or write the page by hand.');
                }

                return $entry === null ? $this->add($model, $written, $user) : $this->fill($model, $entry, $written, $user);
            });
        } catch (LockTimeoutException) {
            $this->refuse('Someone else is saving a page. Try again in a moment.');
        } catch (EntryChangedException) {
            $this->refuse('Somebody changed this page just now, so nothing was saved. Try again.');
        }
    }

    /**
     * @param  array{title: string, body: list<mixed>}  $written
     * @return array{id: int, published: bool}
     */
    private function fill(SchemaModel $model, Entry $entry, array $written, User $user): array
    {
        $rules = Arr::only($this->entries->rulesFor($model, $entry->fields), array_keys($written));
        Validator::make($written, $rules)->validate();

        $fields = [
            ...Arr::only($entry->fields, $model->fields->pluck('key')->all()),
            ...$this->entries->normalizeFields($model, $written),
        ];
        $this->check($this->checks->problems($model, $fields, $entry, $user));
        $this->entries->update($model, $entry->id, $fields, $user->id, $this->entries->version($entry));

        return ['id' => $entry->id, 'published' => (bool) ($fields['published'] ?? false)];
    }

    /**
     * A new draft in the menu, at an address made from its title.
     *
     * @param  array{title: string, body: list<mixed>}  $written
     * @return array{id: int, published: bool}
     */
    private function add(SchemaModel $model, array $written, User $user): array
    {
        $slug = $this->slug($written['title']) ?: 'page';
        $row = [...$written, 'address' => $slug, 'published' => false, 'in_menu' => true];
        Validator::make($row, $this->entries->rulesFor($model))->validate();
        $fields = $this->entries->normalizeFields($model, $row);

        // The entry checks know which addresses are taken, so they are asked
        // again with a number until only the address stops being in the way.
        for ($number = 2; ; $number++) {
            $problems = $this->checks->problems($model, $fields, null, $user);

            if (array_keys($problems) !== ['address'] || $number > self::MOST_ADDRESSES) {
                break;
            }

            $fields['address'] = "{$slug}-{$number}";
        }

        $this->check($problems);

        return ['id' => $this->entries->create($model, $fields, $user->id), 'published' => false];
    }

    /**
     * The address a title gives, empty for one with no letter or digit.
     */
    private function slug(string $title): string
    {
        return trim(mb_substr(Str::slug($title), 0, 100), '-');
    }

    /**
     * Only the type and the words of each block are taken, which is all a page
     * is written with, so a request can't name a file or an address here. The
     * rules of the field refuse what is left if it is no block of this site.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<mixed>
     */
    private function wordsOf(array $blocks): array
    {
        return array_values(array_map(function (mixed $block) {
            $type = is_array($block) && is_string($block['type'] ?? null) ? $this->types->find($block['type']) : null;

            if ($type === null) {
                return $block;
            }

            $sent = is_array($block['data'] ?? null) ? $block['data'] : [];
            $data = [];

            foreach ($type->fields() as $value) {
                $text = $sent[$value->key] ?? null;

                if (in_array($value->type, BlockList::WORDS, true) && is_string($text)) {
                    $data[$value->key] = $value->type === 'rich_text' ? NewPictures::remove($this->cleaner->clean($text)) : $text;
                }
            }

            return ['type' => $type->key(), 'data' => $data];
        }, $blocks));
    }

    /**
     * Whether a gap still to fill stands in any text of the page.
     *
     * @param  array{title: string, body: list<mixed>}  $written
     */
    private function hasGap(array $written): bool
    {
        foreach (Arr::flatten($written) as $text) {
            if (is_string($text) && $this->facts->hasGap($text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $problems
     */
    private function check(array $problems): void
    {
        if ($problems !== []) {
            throw ValidationException::withMessages(EntryChecks::formErrors($problems));
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['form' => $message]);
    }
}
