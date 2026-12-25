<?php

namespace Modules\Frontend\Http;

use App\Ai\AiException;
use App\Blocks\BlocksRule;
use App\Http\Controllers\Controller;
use App\Models\SchemaModel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Frontend\Start\PageWriter;
use Modules\Frontend\Start\SitePlanner;
use Modules\Frontend\Start\StarterSite;
use Modules\Frontend\Start\StarterSiteFailed;
use Modules\Frontend\Start\StartWriting;
use Throwable;

/**
 * Makes the starter site, a round for each request, and puts its last message
 * away. With AI help it can then propose more pages and write them, one page
 * for each request, and saves only what the person presses the button on.
 */
class StartController extends Controller
{
    /** The longest description of a business, in characters. */
    private const LONGEST_ABOUT = 1500;

    public function __construct(
        private readonly StarterSite $starter,
        private readonly StartWriting $writing,
    ) {}

    public function plan(Request $request, SitePlanner $planner): JsonResponse
    {
        [$user, $model] = $this->writer($request);
        $about = $request->validate(['about' => $this->aboutRules()], $this->aboutMessages())['about'];
        $pages = [];

        foreach ($planner->plan($about) as $page) {
            $fills = $page['kind'] !== 'new' && $this->writing->untouched($model, $page['kind'], $user) !== null;

            // A home page somebody changed stays as it is, and there is no second one.
            if ($page['kind'] === 'home' && ! $fills) {
                continue;
            }

            // Said before saving, since writing it anyway makes a second page.
            $exists = ! $fills && $this->writing->exists($model, $page['kind'], $page['title'], $user);
            $pages[] = [...$page, 'kind' => $fills ? $page['kind'] : 'new', 'fills' => $fills, 'exists' => $exists];
        }

        if ($pages === []) {
            throw AiException::because('The answer held no page to propose. Try again with a few more words.');
        }

        return response()->json(['pages' => $pages]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $this->starter->allows($user), 403);

        try {
            $this->starter->advance($user);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['start' => $e instanceof StarterSiteFailed
                ? $e->getMessage()
                : 'The starter site could not be made. The reason is in the log in storage/logs.']);
        }

        return to_route('dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $this->starter->allows($user), 403);

        $this->starter->close();

        return to_route('dashboard');
    }

    public function page(Request $request, PageWriter $writer): JsonResponse
    {
        [, $model] = $this->writer($request);
        $input = $request->validate([
            'about' => $this->aboutRules(),
            'title' => ['required', 'string', 'max:'.SitePlanner::LONGEST_TITLE],
            'purpose' => ['nullable', 'string', 'max:'.SitePlanner::LONGEST_PURPOSE],
            'home' => ['boolean'],
        ], $this->aboutMessages());

        return response()->json($writer->write(
            $model,
            $model->fields->where('key', 'body')->firstOrFail(),
            $input['about'],
            $input['title'],
            (string) ($input['purpose'] ?? ''),
            (bool) ($input['home'] ?? false),
        ));
    }

    public function save(Request $request): JsonResponse
    {
        [$user, $model] = $this->writer($request);
        $input = $request->validate([
            'kind' => ['required', Rule::in(['home', 'about', 'contact', 'new'])],
            'title' => ['required', 'string', 'max:'.SitePlanner::LONGEST_TITLE],
            'blocks' => ['required', 'array', 'list', 'max:'.BlocksRule::MOST_BLOCKS],
        ], [
            'title.required' => 'Give the page a title.',
            'blocks.required' => 'There is nothing to save on this page.',
        ]);
        $saved = $this->writing->save($model, $input['kind'], $input['title'], $input['blocks'], $user);

        return response()->json([
            'url' => route('admin.models.entries.edit', [$model, $saved['id']], false),
            'published' => $saved['published'],
        ]);
    }

    /**
     * Who is asking and the model their pages go into.
     *
     * @return array{User, SchemaModel}
     */
    private function writer(Request $request): array
    {
        $user = $request->user();
        abort_unless($user !== null && $this->starter->allows($user), 403);

        $model = $this->writing->model();
        abort_if($model === null, 404);
        abort_unless($this->writing->allows($user, $model), 403);

        return [$user, $model];
    }

    /**
     * @return list<string>
     */
    private function aboutRules(): array
    {
        return ['required', 'string', 'max:'.self::LONGEST_ABOUT];
    }

    /**
     * @return array<string, string>
     */
    private function aboutMessages(): array
    {
        return ['about.required' => 'Tell about the business first.'];
    }
}
