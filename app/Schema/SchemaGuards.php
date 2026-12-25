<?php

namespace App\Schema;

use App\Hooks\ExtensionPoint;
use App\Models\SchemaModel;
use Throwable;
use UnexpectedValueException;

/**
 * Every guard the builder asks before it changes or deletes a model.
 *
 * @extends ExtensionPoint<SchemaGuard>
 */
final class SchemaGuards extends ExtensionPoint
{
    protected function type(): string
    {
        return SchemaGuard::class;
    }

    protected function point(): string
    {
        return 'model_guard';
    }

    /**
     * What every guard has against the change. A module's guard that fails
     * refuses it, since letting it through could break what it protects.
     *
     * @return list<array{field_uuid: ?string, message: string}>
     */
    public function errors(?SchemaModel $current, ModelSchema $desired): array
    {
        $change = new ModelToCheck($current, $desired);
        $errors = [];

        foreach ($this->added() as $added) {
            try {
                $errors = [...$errors, ...$this->checked($this->build($added)->errors($change))];
            } catch (Throwable $e) {
                $name = $this->blame($added, 'Its model guard failed', $e);
                $errors[] = ['field_uuid' => null, 'message' => "The module {$name} could not check this, so nothing was saved."];
            }
        }

        return $errors;
    }

    /**
     * The first reason a guard gives, or null when none has one.
     */
    public function deleteProblem(SchemaModel $model): ?string
    {
        foreach ($this->added() as $added) {
            try {
                $problem = $this->build($added)->deleteProblem($model);

                if ($problem === '') {
                    throw new UnexpectedValueException('A guard answered with an empty sentence.');
                }
            } catch (Throwable $e) {
                $name = $this->blame($added, 'Its model guard failed', $e);
                $problem = "The module {$name} could not check this, so nothing was deleted.";
            }

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $answer
     * @return list<array{field_uuid: ?string, message: string}>
     */
    private function checked(array $answer): array
    {
        foreach ($answer as $error) {
            if (! is_array($error)
                || ! array_key_exists('field_uuid', $error)
                || ! (is_string($error['field_uuid']) || $error['field_uuid'] === null)
                || ! is_string($error['message'] ?? null)
                || $error['message'] === '') {
                throw new UnexpectedValueException('A guard answers with a list of field_uuid and message pairs.');
            }
        }

        /** @var array<array{field_uuid: ?string, message: string}> $answer */
        return array_values($answer);
    }
}
