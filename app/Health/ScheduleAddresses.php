<?php

namespace App\Health;

use App\Install\Installation;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The cron line and the secret address that start background work, for the
 * install owner to copy after the installer's one showing of them.
 */
class ScheduleAddresses
{
    public function __construct(private readonly Installation $installation) {}

    public function cron(): string
    {
        return sprintf('* * * * * php %s schedule:run >> /dev/null 2>&1', base_path('artisan'));
    }

    /**
     * Null while no secret is set, when the address doesn't exist.
     */
    public function tickUrl(): ?string
    {
        $secret = (string) config('stardust.tick.secret');

        return $secret === '' ? null : rtrim((string) config('app.url'), '/').'/_system/tick?key='.$secret;
    }

    /**
     * Writes a new secret, which stops the old address working at once.
     *
     * @throws RuntimeException when `.env` can't be written
     */
    public function renew(): void
    {
        $secret = Str::random(48);
        $env = $this->installation->env();

        if (! $env->exists() || ! $env->writable()) {
            throw new RuntimeException('The .env file can\'t be written.');
        }

        $env->set(['STARDUST_TICK_SECRET' => $secret]);
        config(['stardust.tick.secret' => $secret]);
    }
}
