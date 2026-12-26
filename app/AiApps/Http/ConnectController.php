<?php

namespace App\AiApps\Http;

use App\Access\KeyAbility;
use App\AiApps\ConnectedApps;
use App\AiApps\SignIn\Choice;
use App\AiApps\SignIn\ClientDocument;
use App\AiApps\SignIn\ClientDocuments;
use App\AiApps\SignIn\ConnectCodes;
use App\AiApps\SignIn\ConnectRefused;
use App\AiApps\SignIn\ConnectRequest;
use App\AiApps\SignIn\SendBack;
use App\AiApps\SiteAddress;
use App\AiApps\Tools\KeyTools;
use App\Api\KeyChoices;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\User;
use App\Sites\CurrentSite;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page an AI app sends a person to, where they decide whether to let it
 * in and with what.
 *
 * What the app asked for waits in the person's session, and the form sends
 * back only its random id. So nothing about where the browser goes next can
 * be swapped between the page and the button.
 */
class ConnectController extends Controller
{
    /** The session key the requests wait under, newest last. */
    private const WAITING = 'ai_app_requests';

    /** How many may wait, for a person with several tabs open. */
    private const MOST_WAITING = 5;

    /** How long one may wait, in seconds. */
    private const WAIT = 1800;

    /** How long an app may stay connected, in days. Its secret lies on somebody else's servers, so never forever. */
    private const LIFETIMES = [30, 90, 365];

    public function __construct(
        private readonly ConnectedApps $apps,
        private readonly KeyChoices $choices,
        private readonly CurrentSite $site,
        private readonly KeyTools $tools,
    ) {}

    public function show(Request $request, ClientDocuments $documents): Response
    {
        return $this->ask($request, function () use ($request, $documents) {
            $clientId = $request->query('client_id');

            // Only now, for somebody who may connect apps, is anything read
            // from an address a stranger chose.
            $app = $documents->get(is_string($clientId) ? $clientId : '');

            return $this->page($request, ConnectRequest::read($request->query->all(), $app, SiteAddress::of($request)));
        });
    }

    public function store(Request $request, ConnectCodes $codes): Response
    {
        return $this->ask($request, function () use ($request, $codes) {
            $asked = $this->waiting($request);

            if ($request->boolean('cancel')) {
                $this->forget($request);

                return $this->leave($asked->denied());
            }

            try {
                $choice = $this->choice($request, $asked);
            } catch (ValidationException $e) {
                // The page sends no referrer, so the framework wouldn't know
                // where the form was.
                throw $e->redirectTo($this->allWaiting($request)[$request->string('request')->toString()]['page']);
            }

            $code = $codes->issue($this->person($request), $asked, $choice);
            $this->forget($request);

            return $this->leave($asked->withCode($code));
        });
    }

    /**
     * Runs $then for a person who may connect apps and confirmed their
     * password lately, and turns what is wrong with the app into a page.
     *
     * @param  Closure(): Response  $then
     */
    private function ask(Request $request, Closure $then): Response
    {
        if (! SiteAddress::mayCarrySecrets($request)) {
            return $this->problem($request, 'This site is open over http, and an app can only be connected over https. Open the site\'s https address, or ask whoever runs the site for one.', 403);
        }

        if (! $this->apps->mayConnect($this->person($request))) {
            return $this->problem($request, 'Your role here can\'t connect apps, because that is making an API key. Ask an administrator of this site to connect it, or to let your role create keys.', 403);
        }

        return app(RequirePassword::class)->handle($request, function () use ($request, $then) {
            try {
                return $then();
            } catch (SendBack $e) {
                return $this->leave($e->url);
            } catch (ConnectRefused $e) {
                return $this->problem($request, $e->getMessage(), 400);
            }
        });
    }

    private function page(Request $request, ConnectRequest $asked): Response
    {
        $person = $this->person($request);
        $id = Str::random(32);
        $waiting = [...$this->allWaiting($request), $id => ['at' => now()->getTimestamp(), 'page' => $request->fullUrl(), 'request' => $asked->toArray()]];
        $request->session()->put(self::WAITING, array_slice($waiting, -self::MOST_WAITING, preserve_keys: true));

        return $this->guarded(Inertia::render('admin/ai-apps/Connect', [
            'request' => $id,
            'siteName' => $this->site->get()->name,
            'app' => [
                'name' => $asked->appName,
                'host' => $asked->host(),
                'goesTo' => ClientDocument::hostOf($asked->redirectUri),
                'onThisComputer' => ClientDocument::isOnThisComputer($asked->redirectUri),
            ],
            'keyName' => $this->apps->freeName($asked->appName),
            'renewable' => $this->apps->renewable($person, $asked->clientId)->map(fn (ApiKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'lastUsedAt' => $key->secrets->max('last_used_at')?->toIso8601String(),
                'files' => $key->role->abilities(),
                'models' => (object) $key->role->modelAbilities(),
                // The ones that still read as they were allowed.
                'tools' => array_column(array_filter($this->tools->choices($person, $key), fn (array $tool) => $tool['ticked']), 'name'),
            ])->all(),
            'models' => $this->choices->models($person, ConnectedApps::NOT_OFFERED),
            'modelRows' => $this->choices->rows(ConnectedApps::NOT_OFFERED),
            'files' => $this->choices->files($person),
            'tools' => $this->tools->choices($person),
        ])->toResponse($request));
    }

    private function choice(Request $request, ConnectRequest $asked): Choice
    {
        $person = $this->person($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'days' => ['required', 'integer', Rule::in(self::LIFETIMES)],
            'files' => ['present', 'array'],
            'files.*' => ['string', Rule::in(array_keys(KeyAbility::files()))],
            'models' => ['present', 'array'],
            'models.*' => ['array'],
            'models.*.*' => ['string', Rule::in(array_keys(ConnectedApps::entryAbilities()))],
            'tools' => ['sometimes', 'array', 'max:100'],
            'tools.*' => ['string', 'size:64'],
            'renews' => ['nullable', 'integer'],
        ]);

        $files = array_values(array_unique($data['files']));
        $models = $this->choices->ticked($data['models']);
        $tools = $data['tools'] ?? [];

        if ($files === [] && $models === [] && $tools === []) {
            throw ValidationException::withMessages(['models' => 'Tick at least one model the app may use.']);
        }

        if ($this->tools->refused($person, $tools)) {
            throw ValidationException::withMessages(['tools' => "One of these tools changed or can't be given by you. Reload the page and tick it again."]);
        }

        if (! $this->apps->mayGive($person, $files, $models)) {
            throw ValidationException::withMessages(['models' => 'You can only give permissions you hold yourself.']);
        }

        $renews = isset($data['renews']) ? (int) $data['renews'] : null;

        if ($renews !== null && ! $this->apps->renewable($person, $asked->clientId)->contains('id', $renews)) {
            throw ValidationException::withMessages(['renews' => 'That connection can\'t be renewed any more. Connect it as another app.']);
        }

        return new Choice(trim($data['name']), $files, $models, now()->addDays((int) $data['days'])->endOfDay()->startOfSecond(), $renews, $tools);
    }

    /**
     * @throws ConnectRefused when it is not waiting any more
     */
    private function waiting(Request $request): ConnectRequest
    {
        $kept = $this->allWaiting($request)[$request->string('request')->toString()] ?? null;

        if ($kept === null) {
            throw new ConnectRefused('This page was open for too long, or was already answered. Go back to the app and connect it again.');
        }

        return ConnectRequest::fromArray($kept['request']);
    }

    /**
     * @return array<string, array{at: int, page: string, request: array<string, string|null>}>
     */
    private function allWaiting(Request $request): array
    {
        $since = now()->getTimestamp() - self::WAIT;

        return array_filter($request->session()->get(self::WAITING, []), fn (array $kept) => $kept['at'] >= $since);
    }

    private function forget(Request $request): void
    {
        $request->session()->forget(self::WAITING.'.'.$request->string('request')->toString());
    }

    private function problem(Request $request, string $message, int $status): Response
    {
        return $this->guarded(Inertia::render('admin/ai-apps/ConnectProblem', ['message' => $message])->toResponse($request)->setStatusCode($status));
    }

    /**
     * Sends the browser out of the site with a full page load, since what
     * comes next is not a page of the admin.
     */
    private function leave(string $url): Response
    {
        return $this->guarded(Inertia::location($url));
    }

    /**
     * No other website may show this page inside its own, where it could hide
     * the button under something else, and the next one learns no address.
     */
    private function guarded(Response $response): Response
    {
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function person(Request $request): User
    {
        /** @var User $person */
        $person = $request->user();

        return $person;
    }
}
