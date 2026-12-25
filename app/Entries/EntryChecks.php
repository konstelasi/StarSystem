<?php

namespace App\Entries;

use App\Hooks\ExtensionPoint;
use App\Hooks\HookRegistry;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use Illuminate\Contracts\Container\Container;
use StarDust\Read\Entry;

/**
 * Every check an entry has to pass: whether publishing allows it, which is
 * core's own, and what modules added. Code that saves an entry for a
 * person or an API key asks this first, as EntryController does.
 *
 * @extends ExtensionPoint<EntryCheck>
 */
final class EntryChecks extends ExtensionPoint
{
    public function __construct(HookRegistry $hooks, Container $container, private readonly PublishRule $publishing)
    {
        parent::__construct($hooks, $container);
    }

    protected function type(): string
    {
        return EntryCheck::class;
    }

    public function isEmpty(): bool
    {
        return $this->added() === [];
    }

    /**
     * What every check has to say, with the messages for one field together.
     *
     * @param  array<string, mixed>  $fields
     * @param  User|null  $by  The account saving it, which for an API key is the one it acts as. Null only for StarSystem itself.
     * @return array<string, list<string>>
     */
    public function problems(SchemaModel $model, array $fields, ?Entry $stored, ?User $by): array
    {
        $problems = $by === null ? [] : $this->publishing->problems($model, $fields, $stored, $by);

        foreach ($this->added() as $check) {
            $problems = array_merge_recursive($problems, $check->problems($model, $fields, $stored));
        }

        return $problems;
    }
}
