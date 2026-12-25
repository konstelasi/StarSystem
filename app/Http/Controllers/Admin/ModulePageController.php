<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\Manifest;
use App\Modules\ModulePage;
use App\Modules\ModulePageProps;
use App\Modules\ModulePages;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use UnexpectedValueException;

/**
 * The host for the admin pages of modules. It finds the page, checks who may
 * open it and hands it to one core page, which loads the module's script.
 */
class ModulePageController extends Controller
{
    public function __construct(private readonly ModulePages $pages) {}

    public function show(Request $request, string $module, string $page): Response
    {
        $found = $this->pages->find($module, $page);
        abort_if($found === null, 404);

        ['module' => $manifest, 'page' => $declared] = $found;
        abort_unless($request->user()?->can($declared->qualifiedAbility($manifest->slug)), 403);

        [$props, $problem] = $this->data($request, $manifest, $declared);

        return Inertia::render('admin/modules/Page', [
            'module' => ['slug' => $manifest->slug, 'name' => $manifest->name],
            'page' => ['key' => $declared->key, 'title' => $declared->title],
            'src' => $problem === null ? $manifest->assetUrl($declared->script) : null,
            'stylesheet' => $problem === null && $declared->style !== null ? $manifest->assetUrl($declared->style) : null,
            'component' => $declared->component,
            'props' => $props,
            'problem' => $problem,
            'uiVersion' => ModulePages::UI_CURRENT,
        ]);
    }

    /**
     * The page's data, or why it can't be shown. A module's code is not
     * trusted to work, so what it throws stays on its own page.
     *
     * @return array{array<string, mixed>, string|null}
     */
    private function data(Request $request, Manifest $module, ModulePage $page): array
    {
        if ($module->ui > ModulePages::UI_CURRENT) {
            return [[], "The {$module->name} module needs a newer StarSystem."];
        }

        if ($module->ui < ModulePages::UI_OLDEST) {
            return [[], "The {$module->name} module needs an update to work with this StarSystem."];
        }

        try {
            $source = app()->make($page->props);

            if (! $source instanceof ModulePageProps) {
                throw new UnexpectedValueException("{$page->props} does not implement ".ModulePageProps::class.'.');
            }

            return [$source->props($request), null];
        } catch (HttpExceptionInterface|HttpResponseException|AuthorizationException|ModelNotFoundException|ValidationException $e) {
            // A refusal the page means, which the framework answers.
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return [[], "This page could not load its data. It comes from the {$module->name} module."];
        }
    }
}
