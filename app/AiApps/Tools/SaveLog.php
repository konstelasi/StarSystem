<?php

namespace App\AiApps\Tools;

use App\Api\Refusal;
use App\Models\AiAppSave;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What AI apps saved: how much one app may save, whether it sent the same
 * thing twice, and the list on the key's page.
 */
final class SaveLog
{
    /** How long the same request again counts as a repeat, in minutes. */
    private const REPEAT = 10;

    private const KEEP_DAYS = 90;

    private const LISTED = 50;

    /** How many addresses one app may have the site fetch in an hour. */
    private const FETCHES = 20;

    /**
     * Lets one app save. The saves of one key wait for each other, so two
     * that arrive together can't both be the first or both be the last that
     * was allowed.
     *
     * @template T of array<string, mixed>
     *
     * @param  array<string, mixed>  $arguments
     * @param  Closure(): array{T, array{model_id?: int, entry_id?: int, file_id?: string}}  $save  Gives the answer, and what was saved.
     * @param  (Closure(AiAppSave): (T|null))|null  $again  Gives the first answer again for a repeat, or null when what it made is gone. Without it a repeat is saved like any other.
     * @return T
     *
     * @throws Refusal
     */
    public function run(ApiKey $key, string $tool, array $arguments, Closure $save, ?Closure $again = null): array
    {
        return Cache::lock("ai-app-saves:{$key->id}", 60)->block(15, function () use ($key, $tool, $arguments, $save, $again) {
            $fingerprint = self::fingerprint($tool, $arguments);
            $first = $again === null ? null : $this->of($key)
                ->where('fingerprint', $fingerprint)
                ->where('created_at', '>', CarbonImmutable::now()->subMinutes(self::REPEAT))
                ->first();
            $answer = $first === null ? null : $again($first);

            if ($answer !== null) {
                return ['repeated' => true, ...$answer];
            }

            $this->mustHaveRoom($key);
            [$answer, $what] = $save();
            AiAppSave::create(['key_id' => $key->id, 'tool' => $tool, 'fingerprint' => $fingerprint, ...$what]);

            return $answer;
        });
    }

    /**
     * Counts a try and not only a success, since asking the site to fetch an
     * address is work and tells something, whatever comes of it.
     *
     * @throws Refusal
     */
    public function mayFetch(ApiKey $key): void
    {
        $counter = "ai-app-fetches:{$key->id}";

        if (RateLimiter::tooManyAttempts($counter, self::FETCHES)) {
            throw self::limited(RateLimiter::availableIn($counter), 'This connection may add '.self::FETCHES.' files from an address in an hour, and it has.');
        }

        RateLimiter::hit($counter, 3600);
    }

    /**
     * The last things this key saved, newest first.
     *
     * @return list<AiAppSave>
     */
    public function latest(ApiKey $key): array
    {
        return array_values($this->of($key)->limit(self::LISTED)->get()->all());
    }

    /**
     * Forgets what is older than three months, on every site.
     */
    public function prune(): int
    {
        return AiAppSave::withoutGlobalScopes()->where('created_at', '<', CarbonImmutable::now()->subDays(self::KEEP_DAYS))->toBase()->delete();
    }

    /**
     * @throws Refusal
     */
    private function mustHaveRoom(ApiKey $key): void
    {
        foreach ([
            [60, config()->integer('starsystem.ai_apps.saves_per_minute'), 'minute'],
            [86400, config()->integer('starsystem.ai_apps.saves_per_day'), '24 hours'],
        ] as [$seconds, $most, $time]) {
            // The one that has to grow old before there is room again.
            $blocking = $this->of($key)->where('created_at', '>', CarbonImmutable::now()->subSeconds($seconds))->skip(max(0, $most - 1))->first();

            if ($blocking !== null) {
                throw self::limited(
                    max(1, $seconds - (int) $blocking->created_at->diffInSeconds(CarbonImmutable::now())),
                    "This connection may save {$most} times in {$time}, and it has.",
                );
            }
        }
    }

    /**
     * @return Builder<AiAppSave>
     */
    private function of(ApiKey $key): Builder
    {
        return AiAppSave::query()->where('key_id', $key->id)->orderByDesc('created_at')->orderByDesc('id');
    }

    private static function limited(int $seconds, string $why): Refusal
    {
        $wait = $seconds >= 120 ? ceil($seconds / 60).' minutes' : "{$seconds} seconds";

        return new Refusal('rate_limited', 429, "{$why} Nothing was saved. Try again in {$wait}.", details: ['retry_after' => $seconds]);
    }

    /**
     * The same whatever order the names were sent in.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function fingerprint(string $tool, array $arguments): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash('sha256', $tool.json_encode($sort($arguments), JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
