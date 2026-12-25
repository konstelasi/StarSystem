<?php

namespace App\Ai\Http;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Ai\AddressGuard;
use App\Ai\AiConnection;
use App\Ai\AiException;
use App\Ai\AiUsage;
use App\Ai\Assistant;
use App\Ai\Prompt;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connects this site to an AI provider, which turns AI help on, and
 * disconnects it, which turns it off.
 *
 * The page is told whether a key is saved and never what it is.
 */
class AiSettingsController extends Controller
{
    private const SUGGESTED_MODEL = 'claude-opus-5-6';

    private const SUGGESTED_LIMIT = 500;

    public function __construct(
        private readonly ActivityLog $activity,
        private readonly AddressGuard $addresses,
    ) {}

    public function show(AiUsage $usage): Response
    {
        $connection = AiConnection::query()->first();

        return Inertia::render('admin/ai/Index', [
            'connection' => $connection === null ? null : [
                'provider' => $connection->provider,
                'address' => $connection->address,
                'model' => $connection->model,
                'monthlyLimit' => $connection->monthly_limit,
                'hasKey' => $connection->getRawOriginal('api_key') !== null,
            ],
            'suggested' => ['model' => self::SUGGESTED_MODEL, 'monthlyLimit' => self::SUGGESTED_LIMIT],
            'usage' => $usage->thisMonth(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'provider' => ['required', Rule::in(AiConnection::PROVIDERS)],
            'address' => ['nullable', 'required_if:provider,'.AiConnection::OPENAI_COMPATIBLE, 'string', 'max:255'],
            // It travels in a header, so only visible characters without spaces.
            'api_key' => ['nullable', 'string', 'max:512', 'regex:/^[\x21-\x7E]+$/'],
            'model' => ['required', 'string', 'max:128', 'regex:/^\S+$/'],
            'monthly_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
        ], [
            'address.required_if' => 'Enter the address of the server.',
            'api_key.regex' => 'This key has a space or an unusual character in it. Copy it again.',
            'model.regex' => 'A model\'s name has no spaces.',
        ]);

        $address = $input['provider'] === AiConnection::OPENAI_COMPATIBLE ? AddressGuard::normalize((string) $input['address']) : null;

        if ($address !== null) {
            try {
                $this->addresses->check($address);
            } catch (AiException $e) {
                throw ValidationException::withMessages(['address' => $e->getMessage()]);
            }
        }

        $connection = AiConnection::query()->first() ?? new AiConnection;
        $moved = ! $connection->exists || $connection->provider !== $input['provider'] || $connection->address !== $address;
        $key = $input['api_key'] ?? null;

        // A saved key stays with the address it was saved for. Otherwise
        // someone could point the connection at a server of their own and
        // collect a key they were never shown.
        if ($key === null && $moved && $input['provider'] === AiConnection::ANTHROPIC) {
            throw ValidationException::withMessages(['api_key' => 'Enter the key Anthropic gave you.']);
        }

        if ($connection->exists && ($key !== null || $moved)) {
            // Saving compares the new key with the old one, and a key
            // encrypted with another APP_KEY can't be read for that.
            AiConnection::query()->whereKey($connection->id)->update(['api_key' => null]);
            $connection->refresh();
        }

        $connection->fill([
            'provider' => $input['provider'],
            'address' => $address,
            'model' => $input['model'],
            'monthly_limit' => (int) $input['monthly_limit'],
            ...($key !== null || $moved ? ['api_key' => $key] : []),
        ])->save();

        $this->activity->record(ActivityAction::AI_CONNECTED, null, [
            'provider' => $connection->providerName(),
            'model' => $connection->model,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'AI help is set up. Test the connection to be sure it works.']);

        return to_route('admin.ai.show');
    }

    public function destroy(): RedirectResponse
    {
        $connection = AiConnection::query()->first();

        if ($connection !== null) {
            $connection->delete();
            $this->activity->record(ActivityAction::AI_REMOVED);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'AI help is off and the saved key is gone.']);

        return to_route('admin.ai.show');
    }

    /**
     * One short request that holds none of the site's content. A failure
     * comes with the provider's own explanation, which this page alone shows.
     */
    public function test(Assistant $assistant): JsonResponse
    {
        try {
            $assistant->text(new Prompt('This is a connection test. Put the word OK in "text".', ['request' => 'Say OK.'], Prompt::textSchema(), 2000));
        } catch (AiException $e) {
            return response()->json(['message' => $e->getMessage(), 'detail' => $e->detail], 422);
        }

        return response()->json(['message' => 'The connection works.']);
    }
}
