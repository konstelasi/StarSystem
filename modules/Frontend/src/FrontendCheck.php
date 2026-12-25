<?php

namespace Modules\Frontend;

use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Schema\ModelToCheck;
use App\Schema\SchemaGuard;

/**
 * What the builder may not do to a model the site shows at an address,
 * checked when a model is saved or deleted. The address table names a model
 * and some of its fields by id, and the public pages rest on them: the
 * address field finds an entry and the title field names it. The switch that
 * keeps drafts out is PublicAccessGuard's to protect.
 *
 * It is one of the SchemaGuards, whose errors SchemaManager adds to the pure
 * diff's.
 */
final class FrontendCheck implements SchemaGuard
{
    public function __construct(private readonly FrontendSettings $settings) {}

    /**
     * @return list<array{field_uuid: ?string, message: string}>
     */
    public function errors(ModelToCheck $change): array
    {
        [$current, $desired] = [$change->current, $change->desired];
        $route = $current === null ? null : $this->route($current);

        if ($current === null || $route === null) {
            return [];
        }

        $errors = [];

        foreach ($this->uses($route) as $uuid => $use) {
            /** @var SchemaField|null $saved */
            $saved = $current->fields->firstWhere('id', $uuid);
            $now = $desired->field($uuid);

            if ($saved === null) {
                continue;
            }

            $message = match (true) {
                $now === null => "\"{$saved->label}\" is used as {$use['role']} on the Website page, so it can't be removed.",
                $now->type !== $saved->type => "\"{$saved->label}\" is used as {$use['role']} on the Website page, so its type can't change.",
                $use['filterable'] && ! $now->filterable => "\"{$saved->label}\" is used as {$use['role']} on the Website page, so it must stay filterable.",
                $use['required'] && ! $now->required => "\"{$saved->label}\" is used as {$use['role']} on the Website page, so it must stay required.",
                default => null,
            };

            if ($message !== null) {
                $errors[] = ['field_uuid' => $uuid, 'message' => $message];
            }
        }

        return $errors;
    }

    /**
     * Why the model can't be deleted, or null when the site doesn't publish it.
     */
    public function deleteProblem(SchemaModel $model): ?string
    {
        $route = $this->route($model);

        if ($route === null) {
            return null;
        }

        $where = $route->isRoot() ? 'right after your domain' : "at /{$route->path}";

        return "The site publishes this model {$where}. Remove it from the Website page first.";
    }

    private function route(SchemaModel $model): ?FrontendRoute
    {
        foreach ($this->settings->routes() as $route) {
            if ($route->modelId === $model->id) {
                return $route;
            }
        }

        return null;
    }

    /**
     * The fields the row depends on, by uuid, with how each is used and what
     * it must stay. A field used twice must stay what either use needs.
     *
     * @return array<string, array{role: string, filterable: bool, required: bool}>
     */
    private function uses(FrontendRoute $route): array
    {
        $uses = [];

        foreach ([
            [$route->slugField, 'the address of its entries', true, true],
            [$route->titleField, 'the title of its entries', false, false],
            [$route->menuField ?? '', 'the menu box', true, false],
            [$route->orderField ?? '', 'the order of its list', true, false],
        ] as [$uuid, $role, $filterable, $required]) {
            if ($uuid !== '') {
                // A title that also orders the list is named by the order, which is why it must stay filterable.
                $first = $uses[$uuid]['role'] ?? $role;

                $uses[$uuid] = [
                    'role' => $filterable && ! ($uses[$uuid]['filterable'] ?? true) ? $role : $first,
                    'filterable' => ($uses[$uuid]['filterable'] ?? false) || $filterable,
                    'required' => ($uses[$uuid]['required'] ?? false) || $required,
                ];
            }
        }

        return $uses;
    }
}
