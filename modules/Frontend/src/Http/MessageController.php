<?php

namespace Modules\Frontend\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Modules\Frontend\Contact\VisitorMessage;

/**
 * What can be done with a message on the Messages page. Rows are looked up
 * within the current site, so another site's message is not found.
 */
class MessageController extends Controller
{
    public function read(int $message): RedirectResponse
    {
        $row = VisitorMessage::query()->findOrFail($message);

        if ($row->read_at === null) {
            $row->update(['read_at' => now()]);
        }

        return back();
    }

    public function readAll(): RedirectResponse
    {
        VisitorMessage::query()->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    public function destroy(int $message): RedirectResponse
    {
        VisitorMessage::query()->findOrFail($message)->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Message deleted.']);

        return back();
    }
}
