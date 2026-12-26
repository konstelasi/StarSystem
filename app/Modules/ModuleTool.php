<?php

namespace App\Modules;

use stdClass;

/**
 * One tool a module lists under "tools" in its module.json, checked. Connected
 * AI apps call it, once a person has ticked it for their key.
 *
 * All of it is in the manifest and none in PHP, so it can be shown, checked and
 * fingerprinted without running the module's code, and no text of a site can
 * get into what a language model is told about it.
 */
final readonly class ModuleTool
{
    /** The longest full name. A save log keeps it, and apps put a prefix of their own in front. */
    private const MOST_NAME = 40;

    private const MOST_ARGUMENTS = 10;

    private const KEYS = ['title', 'description', 'ability', 'does', 'arguments'];

    /** What an argument may say besides "type", "description" and "required", by its type. */
    private const RULES = [
        'string' => ['enum', 'minLength', 'maxLength'],
        'integer' => ['minimum', 'maximum'],
        'boolean' => [],
        'array' => ['items', 'minItems', 'maxItems'],
    ];

    /** The longest text and list an argument may allow, and what holds when it doesn't say. */
    private const MOST_LENGTH = 20000;

    private const LENGTH = 500;

    private const MOST_ITEMS = 100;

    private const ITEMS = 50;

    /**
     * What can't be in any text a person has to read before allowing a tool:
     * line breaks, control and formatting characters, and the ones that are
     * drawn as nothing and could carry words only a model reads.
     */
    private const HIDDEN = '/[\p{C}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    /**
     * @param  string  $short  The name in the manifest.
     * @param  string  $name  What apps call it: the module's slug, a hyphen and the short name.
     * @param  string  $key  What the module's provider attaches its class under.
     * @param  string  $ability  The module's ability a person needs to give a key this tool, with the slug.
     * @param  'reads'|'changes'|'publishes'  $does
     * @param  array<string, array<string, mixed>>  $arguments  The schema of each, by name.
     * @param  list<string>  $required  The arguments an app has to send.
     */
    private function __construct(
        public string $short,
        public string $name,
        public string $key,
        public string $slug,
        public string $module,
        public string $title,
        public string $description,
        public string $ability,
        public string $does,
        private array $arguments,
        private array $required,
    ) {}

    /**
     * @param  array<string, string>  $abilities  The module's own, by short name.
     *
     * @throws InvalidManifest
     */
    public static function read(string $short, mixed $data, string $slug, string $module, array $abilities): self
    {
        if (! self::isName($short)) {
            throw new InvalidManifest('A tool name must be lowercase letters, digits and underscores, like "look_up_stock".');
        }

        // Core's own tools have no hyphen and a short name can't, so no two
        // tools can end up with one name.
        $name = "{$slug}-{$short}";
        $tool = "The tool \"{$short}\"";

        if (strlen($name) > self::MOST_NAME) {
            throw new InvalidManifest("{$tool} has the full name {$name}, which is ".strlen($name).' characters long. The most is '.self::MOST_NAME.'.');
        }

        $data = self::object($data, $tool);
        self::onlyKnown($data, self::KEYS, $tool);
        [$arguments, $required] = self::arguments($data['arguments'] ?? [], $short);

        $names = array_keys($arguments);
        $title = self::told($data['title'] ?? null, 1, 60, "The \"title\" of the tool \"{$short}\"", $names);
        $description = self::told($data['description'] ?? null, 20, 1000, "The \"description\" of the tool \"{$short}\"", $names);
        $ability = $data['ability'] ?? null;
        $does = $data['does'] ?? null;

        if (! is_string($ability) || ! array_key_exists($ability, $abilities)) {
            throw new InvalidManifest("{$tool} needs an \"ability\", one the module declares under \"abilities\".");
        }

        // No default, so the author has to think about it.
        if (! in_array($does, ['reads', 'changes', 'publishes'], true)) {
            throw new InvalidManifest("{$tool} needs \"does\", which is \"reads\", \"changes\" or \"publishes\".");
        }

        return new self($short, $name, "{$slug}.{$short}", $slug, $module, $title, $description, "{$slug}.{$ability}", $does, $arguments, $required);
    }

    /**
     * The tool as tools/list gives it. The description says where it comes
     * from, so an app doesn't take the module's words for StarSystem's.
     */
    public function definition(): stdClass
    {
        $properties = new stdClass;

        foreach ($this->arguments as $name => $schema) {
            $properties->{$name} = self::schema($schema);
        }

        $reads = $this->does === 'reads';

        return (object) [
            'name' => $this->name,
            'title' => $this->title,
            'description' => "From the module {$this->module}. {$this->description}",
            'inputSchema' => (object) [
                'type' => 'object',
                'properties' => $properties,
                ...($this->required === [] ? [] : ['required' => $this->required]),
                'additionalProperties' => false,
            ],
            // Both labels of harm follow from "does", so a module can't claim
            // one thing here and another there.
            'annotations' => (object) [
                'title' => $this->title,
                'readOnlyHint' => $reads,
                'destructiveHint' => ! $reads,
                'idempotentHint' => $reads,
                // Nobody can tell whether a module calls another service.
                'openWorldHint' => true,
            ],
        ];
    }

    /**
     * A fingerprint of everything a person allows. A tick keeps it, so a tool
     * that reads otherwise after an update is off until somebody ticks it again.
     */
    public function mark(): string
    {
        return hash('sha256', json_encode([$this->definition(), $this->ability, $this->does], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private static function schema(array $schema): stdClass
    {
        if (isset($schema['items'])) {
            $schema['items'] = (object) $schema['items'];
        }

        return (object) $schema;
    }

    /**
     * @return array{array<string, array<string, mixed>>, list<string>}
     *
     * @throws InvalidManifest
     */
    private static function arguments(mixed $declared, string $tool): array
    {
        if ($declared === [] || $declared === null) {
            return [[], []];
        }

        $declared = self::object($declared, "\"arguments\" of the tool \"{$tool}\"");

        if (count($declared) > self::MOST_ARGUMENTS) {
            throw new InvalidManifest("The tool \"{$tool}\" can take at most ".self::MOST_ARGUMENTS.' arguments.');
        }

        $arguments = $required = [];

        foreach ($declared as $name => $data) {
            if (! is_string($name) || ! self::isName($name)) {
                throw new InvalidManifest("An argument of the tool \"{$tool}\" has a name that isn't lowercase letters, digits and underscores.");
            }

            $argument = "The argument \"{$name}\" of the tool \"{$tool}\"";
            $data = self::object($data, $argument);
            $schema = self::rules($data, $argument, ['description', 'required']);
            $schema['description'] = self::told($data['description'] ?? null, 1, 300, "The \"description\" of the argument \"{$name}\" of the tool \"{$tool}\"", array_map(strval(...), array_keys($declared)));

            if (! is_bool($data['required'] ?? false)) {
                throw new InvalidManifest("{$argument} has a \"required\" that isn't true or false.");
            }

            if ($data['required'] ?? false) {
                $required[] = $name;
            }

            $arguments[$name] = $schema;
        }

        return [$arguments, $required];
    }

    /**
     * The type of an argument, or of the items of a list, with its limits.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $also  Keys allowed besides the type's own.
     * @return array<string, mixed>
     *
     * @throws InvalidManifest
     */
    private static function rules(array $data, string $what, array $also = []): array
    {
        $type = $data['type'] ?? null;
        $types = $also === [] ? array_diff_key(self::RULES, ['array' => true]) : self::RULES;

        if (! is_string($type) || ! isset($types[$type])) {
            throw new InvalidManifest("{$what} needs a \"type\", one of ".implode(', ', array_keys($types)).'.');
        }

        // Refused and not ignored: a misspelt limit would leave the input unchecked.
        self::onlyKnown($data, ['type', ...$also, ...$types[$type]], $what);

        $schema = ['type' => $type];

        switch ($type) {
            case 'string':
                $least = self::number($data, 'minLength', 0, self::MOST_LENGTH, $what);
                $most = self::number($data, 'maxLength', 1, self::MOST_LENGTH, $what) ?? self::LENGTH;
                self::inOrder($least, $most, 'minLength', 'maxLength', $what);

                if (array_key_exists('enum', $data)) {
                    $schema['enum'] = self::choices($data['enum'], $least ?? 0, $most, $what);
                }

                return [...$schema, ...($least === null ? [] : ['minLength' => $least]), 'maxLength' => $most];

            case 'integer':
                $least = self::number($data, 'minimum', PHP_INT_MIN, PHP_INT_MAX, $what);
                $most = self::number($data, 'maximum', PHP_INT_MIN, PHP_INT_MAX, $what);
                self::inOrder($least, $most, 'minimum', 'maximum', $what);

                return [...$schema, ...($least === null ? [] : ['minimum' => $least]), ...($most === null ? [] : ['maximum' => $most])];

            case 'array':
                $least = self::number($data, 'minItems', 0, self::MOST_ITEMS, $what);
                $most = self::number($data, 'maxItems', 1, self::MOST_ITEMS, $what) ?? self::ITEMS;
                self::inOrder($least, $most, 'minItems', 'maxItems', $what);
                $items = "The \"items\" in {$what}";

                return [...$schema, 'items' => self::rules(self::object($data['items'] ?? null, $items), $items), ...($least === null ? [] : ['minItems' => $least]), 'maxItems' => $most];

            default:
                return $schema;
        }
    }

    /**
     * @return list<string>
     *
     * @throws InvalidManifest
     */
    private static function choices(mixed $declared, int $least, int $most, string $what): array
    {
        $wrong = new InvalidManifest("{$what} has an \"enum\" that isn't 1 to 50 different texts, each on one line and within its length limits.");

        if (! is_array($declared) || ! array_is_list($declared) || $declared === [] || count($declared) > 50) {
            throw $wrong;
        }

        foreach ($declared as $choice) {
            if (! is_string($choice) || preg_match(self::HIDDEN, $choice) !== 0 || mb_strlen($choice) < $least || mb_strlen($choice) > $most) {
                throw $wrong;
            }
        }

        /** @var list<string> $declared */
        if (count(array_unique($declared)) !== count($declared)) {
            throw $wrong;
        }

        return $declared;
    }

    /**
     * A text a language model reads as guidance. It names no other tool, so it
     * can't send an app after one.
     *
     * @param  list<string>  $arguments  The tool's own argument names, which may look like one.
     *
     * @throws InvalidManifest
     */
    private static function told(mixed $value, int $least, int $most, string $what, array $arguments): string
    {
        $value = is_string($value) ? trim($value) : '';

        if (mb_strlen($value) < $least || mb_strlen($value) > $most) {
            throw new InvalidManifest("{$what} must be a text of {$least} to {$most} characters.");
        }

        if (preg_match(self::HIDDEN, $value) !== 0) {
            throw new InvalidManifest("{$what} must be plain text on one line, without line breaks or hidden characters.");
        }

        preg_match_all('/\b[a-z0-9]+(?:_[a-z0-9]+)+\b/i', $value, $words);

        foreach ($words[0] as $word) {
            if (! in_array($word, $arguments, true)) {
                throw new InvalidManifest("{$what} names something like another tool: {$word}.");
            }
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws InvalidManifest
     */
    private static function object(mixed $data, string $what): array
    {
        if (! is_array($data) || array_is_list($data)) {
            throw new InvalidManifest("{$what} must be a JSON object.");
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $known
     *
     * @throws InvalidManifest
     */
    private static function onlyKnown(array $data, array $known, string $what): void
    {
        $unknown = array_key_first(array_diff_key($data, array_flip($known)));

        if ($unknown !== null) {
            throw new InvalidManifest("{$what} has the key \"{$unknown}\", which can't be there.");
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidManifest
     */
    private static function number(array $data, string $key, int $from, int $to, string $what): ?int
    {
        if (! array_key_exists($key, $data)) {
            return null;
        }

        if (! is_int($data[$key]) || $data[$key] < $from || $data[$key] > $to) {
            throw new InvalidManifest("{$what} has a \"{$key}\" that isn't a whole number".($to === PHP_INT_MAX ? '.' : " from {$from} to {$to}."));
        }

        return $data[$key];
    }

    /**
     * @throws InvalidManifest
     */
    private static function inOrder(?int $least, ?int $most, string $first, string $second, string $what): void
    {
        if ($least !== null && $most !== null && $least > $most) {
            throw new InvalidManifest("{$what} has a \"{$first}\" above its \"{$second}\".");
        }
    }

    private static function isName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) === 1;
    }
}
