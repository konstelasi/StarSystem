<?php

use App\Api\Http\IdentifyApiCaller;
use App\Api\Http\RefuseApiErrors;
use App\Http\Middleware\EndOutdatedSessions;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureSiteMember;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepSignedInPagesPrivate;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\ResolveSite;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

// A stack trace lists what each call was given, which can be what somebody
// typed, and the log keeps traces.
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::group([], base_path('routes/system.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A trusted proxy says who the visitor is and nothing more, so it
        // can't pass on a forged host. config/trustedproxy.php names them.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR);

        // laravel_maintenance is the updater's maintenance bypass. It's
        // read before the web group decrypts anything, so it stays plain;
        // it carries its own signature.
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'laravel_maintenance']);

        // The owner has to be able to sign in and finish an update from any
        // browser, since the bypass cookie only reaches the one that started
        // it. These routes keep their own checks. One address per line.
        $middleware->preventRequestsDuringMaintenance(except: [
            'admin/updates',
            'admin/updates/*',
            'login',
            'two-factor-challenge',
            'user/confirm-password',
            'user/confirmed-password-status',
        ]);

        // The content API stores what an app sends as it was sent.
        $api = fn (Request $request) => $request->is('api/*');
        $middleware->trimStrings(except: [$api]);
        $middleware->convertEmptyStringsToNull(except: [$api]);

        $middleware->alias([
            'api.caller' => IdentifyApiCaller::class,
            'site.member' => EnsureSiteMember::class,
            'verified' => EnsureEmailIsVerified::class,
        ]);

        // No session, cookies or CSRF here. Each request says who it is.
        $middleware->api(prepend: [
            ResolveSite::class,
            IdentifyApiCaller::class,
        ]);

        $middleware->web(prepend: [
            ResolveSite::class,
        ], append: [
            EndOutdatedSessions::class,
            KeepSignedInPagesPrivate::class,
            RequireTwoFactor::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form that fails validation keeps its input in the session, where a
        // provider key would sit unencrypted.
        $exceptions->dontFlash('api_key');

        // The mailer quotes an address it refuses, and a visitor typed it.
        $exceptions->map(fn (RfcComplianceException $e) => new RfcComplianceException('An email address was refused, because it does not follow the rules for addresses.'));

        // A signed-in account that follows a link its role doesn't allow gets a
        // page inside the admin, not the framework's bare error screen.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($response->getStatusCode() === 403 && ! $request->is('api/*') && ! $request->expectsJson() && $request->user() !== null) {
                return Inertia::render('errors/Forbidden')->toResponse($request)->setStatusCode(403);
            }

            return $response;
        });

        $exceptions->render(fn (Throwable $e, Request $request) => app(RefuseApiErrors::class)($e, $request));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The confirm page says the email could not be sent, not an error page.
        $exceptions->render(fn (TransportExceptionInterface $e, Request $request) => $request->routeIs('verification.send')
            ? back()->with('status', 'verification-link-failed')
            : null);
    })->create();
