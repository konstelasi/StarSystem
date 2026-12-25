<?php

namespace Modules\Frontend\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Frontend\Start\StarterSite;
use Modules\Frontend\Start\StarterSiteFailed;
use Throwable;

/**
 * Makes the starter site, a round for each request, and puts its last message
 * away.
 */
class StartController extends Controller
{
    public function __construct(private readonly StarterSite $starter) {}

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
}
