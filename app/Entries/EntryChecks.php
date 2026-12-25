<?php

namespace App\Entries;

use App\Hooks\ExtensionPoint;
use App\Models\SchemaModel;
use App\Models\User;
use App\PublicAccess\PublishRule;
use Illuminate\Support\Arr;
use StarDust\Read\Entry;
use Throwable;
use UnexpectedValueException;

/**
 * Every check an entry has to pass: whether publishing allows it, which is
 * core's own, and what modules added. Code that saves an entry for a
 * person or an API key asks this first, as EntryController does.
 *
 * @extends ExtensionPoint<EntryCheck>
 */
final class EntryChecks extends ExtensionPoint
{
    protected function type(): string
    {
        return EntryCheck::class;
    }

    public function isEmpty(): bool
    {
        return $this->added() === [];
    }

    protected function point(): string
    {
        return 'entry_check';
    }

    /**
     * What every check has to say, by field key, with the sentences about the
     * whole entry under an empty key. A module's check that fails refuses the
     * save, since letting it through would store what it exists to stop.
     *
     * @param  array<string, mixed>  $fields
     * @param  User|null  $by  The account saving it, which for an API key is the one it acts as. Null only for StarSystem itself.
     * @return array<string, list<string>>
     */
    public function problems(SchemaModel $model, array $fields, ?Entry $stored, ?User $by): array
    {
        // The model's own fields only, never what StarSystem keeps beside them.
        $keys = $model->fields->pluck('key')->all();
        $entry = new EntryToCheck(
            $model,
            Arr::only($fields, $keys),
            $stored?->id,
            $stored === null ? null : Arr::only($stored->fields, $keys),
            $by?->id,
        );
        // Looked up here, since checks are added while the app boots and the rule
        // needs the field types, which have to wait for the modules.
        $problems = $by === null ? [] : app(PublishRule::class)->problems($model, $fields, $stored, $by);

        foreach ($this->added() as $added) {
            try {
                $answer = $this->checked($this->build($added)->problems($entry));
            } catch (Throwable $e) {
                $name = $this->blame($added, 'Its entry check failed', $e);
                $answer = ['' => ["The module {$name} could not check this, so nothing was saved."]];
            }

            foreach ($answer as $key => $sentences) {
                // A sentence about no field of the model is about the entry.
                $at = in_array($key, $keys, true) ? $key : '';
                $problems[$at] = [...($problems[$at] ?? []), ...$sentences];
            }
        }

        return $problems;
    }

    /**
     * The same answer under the names a form gives its errors.
     *
     * @param  array<string, list<string>>  $problems
     * @return array<string, list<string>>
     */
    public static function formErrors(array $problems): array
    {
        $errors = [];

        foreach ($problems as $key => $sentences) {
            $errors[$key === '' ? 'form' : "fields.{$key}"] = $sentences;
        }

        return $errors;
    }

    /**
     * @param  array<mixed>  $answer
     * @return array<string, list<string>>
     */
    private function checked(array $answer): array
    {
        foreach ($answer as $key => $sentences) {
            if (! is_string($key) || ! is_array($sentences) || ! array_is_list($sentences)
                || array_filter($sentences, fn (mixed $sentence) => ! is_string($sentence) || $sentence === '') !== []) {
                throw new UnexpectedValueException('A check answers with a list of sentences under each field key.');
            }
        }

        /** @var array<string, list<string>> $answer */
        return array_filter($answer);
    }
}
