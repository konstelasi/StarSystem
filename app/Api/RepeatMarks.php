<?php

namespace App\Api;

use App\Models\ApiKey;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lets an app send a create again when it never got the answer. The app marks
 * the request with a text of its own, and a second request with that mark
 * gets the first answer instead of a second entry.
 *
 * The mark is written down before the work starts and filled in with the
 * answer after it. If the server stops in between, the mark opens again after
 * two minutes, since nobody can tell any more whether the work was done.
 */
final class RepeatMarks
{
    public const HEADER = 'Idempotency-Key';

    private const TABLE = 'ss_api_repeats';

    private const HOURS_KEPT = 24;

    private const SECONDS_TO_FINISH = 120;

    /**
     * @param  string|null  $mark  What the app sent, or null when it sent none.
     * @param  string  $request  Everything that makes this request what it is.
     * @param  Closure(): JsonResponse  $work
     *
     * @throws Refusal
     */
    public function once(ApiKey $key, ?string $mark, string $request, Closure $work): JsonResponse
    {
        if ($mark === null) {
            return $work();
        }

        if (preg_match('/^[\x21-\x7E]{1,200}$/D', $mark) !== 1) {
            throw Refusal::malformed(self::HEADER.' is 1 to 200 visible ASCII characters.', '/header/'.self::HEADER);
        }

        $claim = Str::random(16);
        $row = $this->rows($key, $mark);
        $answer = $this->claim($row, $key, $mark, hash('sha256', $request), $claim);

        if ($answer !== null) {
            return $answer;
        }

        // Taken over by another request after two minutes, it isn't ours to fill in.
        $ours = fn () => $row->clone()->where('claim', $claim);

        try {
            $response = $work();
        } catch (Refusal $refusal) {
            // Nothing was created, so the same mark may be used again.
            $ours()->delete();

            throw $refusal;
        }

        $ours()->update([
            'status' => $response->getStatusCode(),
            'answer' => (string) $response->getContent(),
            'location' => $response->headers->get('Location'),
        ]);

        return $response;
    }

    /**
     * Forgets the marks nobody can use any more.
     */
    public function prune(): int
    {
        return DB::table(self::TABLE)->where('claimed_at', '<', now()->subHours(self::HOURS_KEPT))->delete();
    }

    /**
     * Null when the work is ours to do, or else the first answer.
     */
    private function claim(Builder $row, ApiKey $key, string $mark, string $request, string $claim): ?JsonResponse
    {
        $ours = ['request' => $request, 'claim' => $claim, 'claimed_at' => now(), 'status' => null, 'answer' => null, 'location' => null];

        try {
            DB::table(self::TABLE)->insert(['api_key_id' => $key->id, 'mark' => hash('sha256', $mark), ...$ours]);

            return null;
        } catch (UniqueConstraintViolationException) {
            $stored = $row->clone()->first();
        }

        // Refused and forgotten between the two questions.
        if ($stored === null) {
            throw Refusal::repeatInProgress(1);
        }

        $age = (int) now()->getTimestamp() - (int) now()->parse($stored->claimed_at)->getTimestamp();

        if ($age < self::HOURS_KEPT * 3600) {
            if (! hash_equals($stored->request, $request)) {
                throw Refusal::repeatMismatch();
            }

            if ($stored->status !== null) {
                return $this->replay($stored->answer, (int) $stored->status, $stored->location);
            }

            if ($age < self::SECONDS_TO_FINISH) {
                throw Refusal::repeatInProgress(min(5, self::SECONDS_TO_FINISH - $age));
            }
        }

        // Of two that find it open, the one that changes the row has it.
        return $row->clone()->where('claim', $stored->claim)->update($ours) === 1 ? null : throw Refusal::repeatInProgress(5);
    }

    private function replay(string $answer, int $status, ?string $location): JsonResponse
    {
        return new JsonResponse($answer, $status, ['Idempotent-Replayed' => 'true', ...($location === null ? [] : ['Location' => $location])], json: true);
    }

    private function rows(ApiKey $key, string $mark): Builder
    {
        return DB::table(self::TABLE)->where('api_key_id', $key->id)->where('mark', hash('sha256', $mark));
    }
}
