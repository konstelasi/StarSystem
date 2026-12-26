<?php

namespace App\AiApps\Tools;

use App\AiApps\Protocol\ToolAnswer;
use App\Api\ApiCaller;
use App\Api\Content\ContentReader;
use App\Api\Refusal;
use App\Models\ApiKey;
use App\Modules\ModuleTool;
use App\Sites\CurrentSite;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Everything around one call of a module's tool, so the module writes only the
 * work: the permission, the limits, the arguments, the answer and what goes
 * wrong.
 */
final class ModuleToolRunner
{
    /** How many calls of modules' tools one key may make in a minute. */
    private const CALLS = 30;

    /** How much of a module's refusal an app is given, in characters. */
    private const SENTENCE = 500;

    /** How deep an answer may nest. */
    private const DEPTH = 32;

    public function __construct(
        private readonly ApiCaller $caller,
        private readonly KeyTools $tools,
        private readonly SaveLog $saves,
        private readonly ContentReader $reader,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @throws Refusal
     * @throws LockTimeoutException
     */
    public function run(ModuleTool $tool, stdClass $arguments): ToolAnswer
    {
        $key = $this->mayUse($tool);
        $this->countCall($key);
        $read = ToolArguments::read($tool->definition()->inputSchema, $arguments);
        $call = new ToolCall($this->site->tenantId(), $key->user_id, $read, $this->caller, $this->reader);

        // One that changes something counts and waits like every other save.
        $answer = $tool->does === 'reads'
            ? $this->ask($tool, $call)
            : $this->saves->run($key, $tool->name, $read, fn () => [['answer' => $this->ask($tool, $call)], []])['answer'];

        $this->check($tool, $answer);

        if ($call->seconds() > ToolCall::SECONDS) {
            app(ModuleTools::class)->slow($tool);
        }

        // All a module says is material from the site, its own sentences
        // included, since nobody can tell which of them quote a customer.
        return ToolAnswer::done(['module' => $tool->module, 'notice' => SiteTools::NOTICE, 'site_content' => $answer]);
    }

    /**
     * @throws Refusal
     */
    private function mayUse(ModuleTool $tool): ApiKey
    {
        $why = match ($this->tools->barrier($this->caller, $tool)) {
            'unticked' => 'This connection may not use this tool. A person can allow it on the key\'s page.',
            'changed' => 'This tool changed since a person allowed it. A person has to allow it again on the key\'s page.',
            'publishing' => 'This tool changes what visitors see, so the connection also needs the permission to publish.',
            null => null,
        };

        if ($why !== null || $this->caller->key === null) {
            throw Refusal::permission('use_tool', $why ?? 'This connection may not use this tool.');
        }

        return $this->caller->key;
    }

    /**
     * Counted before the module runs, so calls that fail count too.
     *
     * @throws Refusal
     */
    private function countCall(ApiKey $key): void
    {
        $counter = "ai-app-module-tools:{$key->id}";

        if (RateLimiter::tooManyAttempts($counter, self::CALLS)) {
            $seconds = RateLimiter::availableIn($counter);

            throw new Refusal('rate_limited', 429, 'This connection may call the tools of modules '.self::CALLS." times in a minute, and it has. Nothing was done. Try again in {$seconds} seconds.", details: ['retry_after' => $seconds]);
        }

        RateLimiter::hit($counter, 60);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws Refusal
     * @throws LockTimeoutException
     */
    private function ask(ModuleTool $tool, ToolCall $call): array
    {
        try {
            return app(ModuleTools::class)->handler($tool)->answer($call);
        } catch (ToolRefused $e) {
            $argument = $e->argument !== null && isset($tool->definition()->inputSchema->properties->{$e->argument}) ? $e->argument : null;

            throw new Refusal('validation_failed', 422, "The module {$tool->module} refused this.", $argument === null ? null : ToolArguments::at($argument), [
                'notice' => SiteTools::NOTICE,
                'site_content' => mb_substr($e->getMessage(), 0, self::SENTENCE),
            ]);
        } catch (LockTimeoutException $e) {
            throw $e;
        } catch (Throwable $e) {
            // What reading entries refuses is about the module's own request,
            // so it points at nothing the app sent.
            if ($e instanceof Refusal && $call->raised($e)) {
                throw new Refusal($e->reason, $e->status, $e->getMessage(), null, $e->details);
            }

            throw $this->failure($tool, $e);
        }
    }

    /**
     * An object turned into JSON would give away whatever it holds, such as
     * every column of a row, so only plain values go out. An answer too long
     * for an app is not cut, since half of one can mislead.
     *
     * @param  array<array-key, mixed>  $answer
     *
     * @throws Refusal
     */
    private function check(ModuleTool $tool, array $answer): void
    {
        if (! self::isPlain($answer)) {
            throw $this->failure($tool, new UnexpectedValueException('It answered with something other than arrays, texts, numbers, booleans and null.'));
        }

        $length = mb_strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));

        // Room is left for what stands around it.
        if ($length > Texts::MOST - 1000) {
            throw $this->failure($tool, new UnexpectedValueException("Its answer of {$length} characters is longer than an app takes."));
        }
    }

    /**
     * Notes what went wrong against the module, which stays on. The app is told
     * nothing of it.
     */
    private function failure(ModuleTool $tool, Throwable $e): Refusal
    {
        app(ModuleTools::class)->failed($tool, $e);

        return new Refusal('server_error', 500, $tool->does === 'reads'
            ? "The module {$tool->module} could not answer this. The Modules page says why."
            : "The module {$tool->module} failed, and it may have saved something first. Check before trying again.");
    }

    private static function isPlain(mixed $value, int $depth = 0): bool
    {
        if (is_array($value)) {
            // The limit also ends an array that holds itself.
            if ($depth >= self::DEPTH) {
                return false;
            }

            foreach ($value as $item) {
                if (! self::isPlain($item, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_bool($value) || is_int($value) || is_string($value) || (is_float($value) && is_finite($value));
    }
}
