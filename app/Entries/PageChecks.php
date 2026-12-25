<?php

namespace App\Entries;

use App\Hooks\ExtensionPoint;
use App\Models\SchemaModel;
use Throwable;
use UnexpectedValueException;

/**
 * Every page check modules added. It only reports, so it stops no save.
 *
 * @extends ExtensionPoint<ChecksPage>
 */
final class PageChecks extends ExtensionPoint
{
    protected function type(): string
    {
        return ChecksPage::class;
    }

    public function isEmpty(): bool
    {
        return $this->added() === [];
    }

    protected function point(): string
    {
        return 'page_check';
    }

    /**
     * What every check has to say about the entry's page. Null when none of
     * them knows a page for it.
     *
     * @return list<string>|null
     *
     * @throws PageCheckFailed
     */
    public function problems(SchemaModel $model, int $entryId): ?array
    {
        $problems = null;

        foreach ($this->added() as $added) {
            try {
                $answer = $this->checked($this->build($added)->problems($model, $entryId));
            } catch (Throwable $e) {
                $this->blame($added, 'Its page check failed', $e);

                throw new PageCheckFailed(previous: $e);
            }

            if ($answer !== null) {
                $problems = [...($problems ?? []), ...$answer];
            }
        }

        return $problems;
    }

    /**
     * @param  array<mixed>|null  $answer
     * @return list<string>|null
     */
    private function checked(?array $answer): ?array
    {
        if ($answer === null) {
            return null;
        }

        if (! array_is_list($answer) || array_filter($answer, fn (mixed $sentence) => ! is_string($sentence) || $sentence === '') !== []) {
            throw new UnexpectedValueException('A page check answers with a list of sentences, or null.');
        }

        /** @var list<string> $answer */
        return $answer;
    }
}
