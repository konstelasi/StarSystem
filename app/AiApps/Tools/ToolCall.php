<?php

namespace App\AiApps\Tools;

use App\Api\ApiCaller;
use App\Api\Content\ContentReader;
use App\Api\Refusal;
use Closure;
use Throwable;

/**
 * What a module's tool is handed for one call.
 *
 * It reads entries as the key may and no further. There is no way from here to
 * change one, or to the key or the person behind it: entries are changed with
 * StarSystem's own tools, where drafts, history and limits hold.
 */
final class ToolCall
{
    /** How long a tool has, in seconds. PHP can't stop it, so it is asked to look. */
    public const SECONDS = 10;

    /** @var list<Throwable> */
    private array $refusals = [];

    /** When the call began, in milliseconds. */
    private readonly float $started;

    /**
     * @param  int  $siteId  The site the call is for. A module's own rows carry it.
     * @param  int  $by  The account the key acts as.
     * @param  array<string, mixed>  $arguments  As the manifest says they are. One the app left out is absent.
     */
    public function __construct(
        public readonly int $siteId,
        public readonly int $by,
        public readonly array $arguments,
        private readonly ApiCaller $caller,
        private readonly ContentReader $reader,
    ) {
        $this->started = now()->getPreciseTimestamp(3);
    }

    /**
     * One page of a model's entries, as the content API gives them.
     *
     * @param  array<string, mixed>  $query  Such as ['limit' => 10, 'filter' => [...], 'cursor' => ...].
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     *
     * @throws Refusal
     */
    public function entries(string $model, array $query = []): array
    {
        return $this->read(fn () => $this->reader->entries($this->caller, $model, $query));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public function entry(string $model, int $id): array
    {
        return $this->read(fn () => $this->reader->entry($this->caller, $model, $id)['data']);
    }

    public function secondsLeft(): float
    {
        return max(0.0, self::SECONDS - $this->seconds());
    }

    public function seconds(): float
    {
        return (now()->getPreciseTimestamp(3) - $this->started) / 1000;
    }

    /**
     * Whether this is a refusal StarSystem itself gave while reading, whose
     * words an app may get as they are. Any other came out of the module.
     */
    public function raised(Throwable $e): bool
    {
        return in_array($e, $this->refusals, true);
    }

    /**
     * @template T of array<array-key, mixed>
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function read(Closure $read): array
    {
        try {
            $found = $read();
        } catch (Refusal $e) {
            $this->refusals[] = $e;

            throw $e;
        }

        // The content API writes an entry's fields as an object, and a tool
        // answers with plain values.
        /** @var T */
        return json_decode(json_encode($found, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE), true, 512, JSON_THROW_ON_ERROR);
    }
}
