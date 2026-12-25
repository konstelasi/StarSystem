<?php

namespace App\Http\Controllers\Admin;

use App\Activity\ActivityAction;
use App\Activity\ActivityLog;
use App\Health\TickStatus;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\Webhook;
use App\Models\WebhookCall;
use App\Net\FetchRefused;
use App\Net\UrlGuard;
use App\Sites\CurrentSite;
use App\Webhooks\WebhookSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The addresses of other services that hear when this site's public content
 * changes. The address is often a secret by itself, so no page gets more of
 * it than the host.
 */
class WebhookController extends Controller
{
    /** The session key a new signing secret waits under, sealed. */
    private const SECRET = 'webhook_secret';

    public function __construct(
        private readonly ActivityLog $activity,
        private readonly CurrentSite $site,
    ) {}

    public function index(Request $request, TickStatus $ticks): Response
    {
        $sealed = $request->session()->get(self::SECRET);

        if (is_array($sealed)) {
            Inertia::flash('webhookSecret', ['name' => $sealed['name'], 'secret' => Crypt::decryptString($sealed['secret'])]);
        }

        return Inertia::render('admin/webhooks/Index', [
            'webhooks' => Webhook::query()->with('calls')->orderBy('name')->orderBy('id')->get()->map(fn (Webhook $webhook) => $this->row($webhook))->values(),
            'most' => Webhook::MOST,
            // Without a scheduled run a failed call waits for the next change.
            'scheduled' => ! $ticks->late(),
        ]);
    }

    public function store(Request $request, UrlGuard $guard): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $target = $guard->check($data['url']);
        } catch (FetchRefused $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        if (strlen($target['host']) > 190) {
            throw ValidationException::withMessages(['url' => 'The host name in the address is too long.']);
        }

        $secret = Webhook::newSecret();

        $webhook = DB::transaction(function () use ($data, $target, $secret): Webhook {
            // Held, so two requests can't both add the last one allowed.
            Site::query()->lockForUpdate()->findOrFail($this->site->tenantId());

            if (Webhook::query()->count() >= Webhook::MOST) {
                throw ValidationException::withMessages(['url' => 'A site can have '.Webhook::MOST.' webhooks. Delete one first.']);
            }

            return Webhook::create(['name' => trim($data['name']), 'url' => $data['url'], 'host' => $target['host'], 'secret' => $secret]);
        });

        $this->activity->record(ActivityAction::WEBHOOK_ADDED, $webhook->name, ['host' => $webhook->host]);

        // Shown once, on the next page. A session can be a row in the
        // database, so it waits there encrypted.
        $request->session()->flash(self::SECRET, ['name' => $webhook->name, 'secret' => Crypt::encryptString($secret)]);

        return to_route('admin.webhooks.index');
    }

    public function test(Webhook $webhook, WebhookSender $sender): RedirectResponse
    {
        $result = $sender->test($webhook);

        Inertia::flash('toast', $result['error'] === null
            ? ['type' => 'success', 'message' => "{$webhook->name} answered {$result['status']}."]
            : ['type' => 'error', 'message' => "The test of {$webhook->name} failed. {$result['error']}"]);

        return to_route('admin.webhooks.index');
    }

    public function update(Request $request, Webhook $webhook): RedirectResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];

        if ($active !== $webhook->active) {
            $webhook->update(['active' => $active, 'given_up' => false]);

            // Old news would go out when it is switched on again.
            if (! $active) {
                $webhook->calls()->delete();
            }

            $this->activity->record(ActivityAction::WEBHOOK_SWITCHED, $webhook->name, ['host' => $webhook->host, 'active' => $active]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $active ? "{$webhook->name} is switched on." : "{$webhook->name} is switched off."]);

        return to_route('admin.webhooks.index');
    }

    public function destroy(Webhook $webhook): RedirectResponse
    {
        $webhook->delete();

        $this->activity->record(ActivityAction::WEBHOOK_DELETED, $webhook->name, ['host' => $webhook->host]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$webhook->name} was deleted."]);

        return to_route('admin.webhooks.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Webhook $webhook): array
    {
        $call = $webhook->calls->sortBy('id')->first();

        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'host' => $webhook->host,
            'active' => $webhook->active,
            'lastCalledAt' => $webhook->last_called_at?->toIso8601String(),
            'lastStatus' => $webhook->last_status,
            'lastError' => $webhook->last_error,
            'givenUp' => $webhook->given_up,
            'waiting' => $call instanceof WebhookCall ? ['tries' => $call->attempts, 'nextAt' => $call->next_at->toIso8601String()] : null,
        ];
    }
}
