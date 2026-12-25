<?php

namespace App\Modules;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use WeakMap;

/**
 * Holds a module's migrations to tables named after the module, such as
 * `mod_events_seats`, so that two modules can't want the same table and
 * nobody takes one for a table of StarSystem.
 *
 * It looks at each statement right before it is sent, since what a
 * migration will do can't be read from its file. That stops mistakes. A
 * module is PHP and could still reach the database another way.
 */
final class ModuleTables
{
    /** The module whose migrations are running. */
    private ?Manifest $module = null;

    /** @var WeakMap<Connection, true> The connections that are watched. */
    private WeakMap $watched;

    public function __construct(private readonly DatabaseManager $databases)
    {
        $this->watched = new WeakMap;
    }

    public static function prefix(string $slug): string
    {
        return 'mod_'.str_replace('-', '_', $slug).'_';
    }

    public function during(Manifest $module, callable $migrations): void
    {
        $this->databases->connection();
        $this->databases->connection(config()->string('stardust.connection'));

        foreach ($this->databases->getConnections() as $connection) {
            if (! isset($this->watched[$connection])) {
                $this->watched[$connection] = true;
                $connection->beforeExecuting(fn (string $query) => $this->check($query));
            }
        }

        $this->module = $module;

        try {
            $migrations();
        } finally {
            $this->module = null;
        }
    }

    /**
     * @throws ModuleException
     */
    private function check(string $query): void
    {
        if ($this->module === null) {
            return;
        }

        $name = '[`"]?([^\s`".(]+)[`"]?';
        $table = "(?:{$name}\s*\.\s*)?{$name}";

        if (! preg_match("/^\s*create\s+table\s+(?:if\s+not\s+exists\s+)?{$table}/i", $query, $match)
            && ! preg_match("/^\s*rename\s+table\s+.+\s+to\s+{$table}/is", $query, $match)) {
            return;
        }

        $prefix = self::prefix($this->module->slug);

        if (! str_starts_with(strtolower($match[2]), $prefix)) {
            throw new ModuleException("the table {$match[2]} has to have a name that starts with {$prefix}.");
        }
    }
}
