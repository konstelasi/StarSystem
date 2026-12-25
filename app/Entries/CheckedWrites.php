<?php

namespace App\Entries;

use App\Models\SchemaModel;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lets one request of a model at a time go from its entry checks to its
 * write, so two can't both take what only one may have, such as an address.
 * Every way in that asks EntryChecks saves through here.
 */
final class CheckedWrites
{
    public function __construct(private readonly EntryChecks $checks) {}

    /**
     * A model without checks isn't slowed. The lock is taken before the lock
     * of a single entry, never inside it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws LockTimeoutException when others keep it for 10 seconds.
     * @throws Throwable what the work throws.
     */
    public function run(SchemaModel $model, Closure $work): mixed
    {
        return $this->checks->isEmpty()
            ? $work()
            : Cache::lock("entry-checks:{$model->id}", 30)->block(10, $work);
    }
}
