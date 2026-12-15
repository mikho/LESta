<?php

use App\Exceptions\RendersApiProblem;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\BlocksSuspendedAccountWrites;
use App\Http\Middleware\EnforcesStaffSignIn;
use App\Http\Middleware\HandleApiIdempotencyKey;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitsImpersonation;
use App\Http\Middleware\RequireApiAbility;
use App\Http\Middleware\RequireApiPermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SerializesDomainClaims;
use App\Http\Middleware\ThrottlePasswordConfirmation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Both files define their own full prefix (agent.php's "agent/v1",
        // internal-adminer.php's "internal/adminer-credentials") and are
        // registered identically: Laravel's own stateless "api" middleware
        // group (no EncryptCookies/StartSession/CSRF), never Sanctum's
        // stateful guard, and no leading "api" segment (apiPrefix: '' below)
        // -- every client (the Go daemon, .install/lib/enrollment.sh, and
        // now .install/services/adminer/vendor/adminer-lesta-login.php) posts
        // to "<control_plane_url>/<its own prefix>/...", never
        // "/api/...".
        api: [
            __DIR__.'/../routes/agent.php',
            __DIR__.'/../routes/internal-adminer.php',
            __DIR__.'/../routes/internal-webmail.php',
            // The public API carries its own "api/v1" prefix like the others.
            __DIR__.'/../routes/api.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: '',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['api.ability' => RequireApiAbility::class, 'api.idempotent' => HandleApiIdempotencyKey::class, 'api.permission' => RequireApiPermission::class, 'domain-claims' => SerializesDomainClaims::class]);

        // The API token is checked first: the "api" rate limiter counts per token, and a caller
        // without a valid token gets 401 before any account in the path is looked up. The ability
        // check runs after route model binding, since it reads the bound account.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateApiToken::class);
        $middleware->appendToPriorityList(after: SubstituteBindings::class, append: RequireApiAbility::class);
        $middleware->appendToPriorityList(after: RequireApiAbility::class, append: RequireApiPermission::class);
        $middleware->appendToPriorityList(after: SubstituteBindings::class, append: BlocksSuspendedAccountWrites::class);

        // The panel answers for its own host name only (APP_URL, plus TRUSTED_HOSTS): every absolute
        // URL it builds, a password reset link among them, follows the request's Host header, so a
        // request for any other host is refused before it is read (audit 2026-12, H-02).
        $middleware->trustHosts(at: fn (): array => array_map(
            fn (string $host): string => '^'.preg_quote($host).'$',
            array_values(array_filter([parse_url((string) config('app.url'), PHP_URL_HOST), ...config('app.trusted_hosts')])),
        ), subdomains: false);

        // Which proxies are believed is set in AppServiceProvider from config('app.trusted_proxies')
        // (TRUSTED_PROXIES): none by default. nginx hands requests over by FastCGI, which carries
        // the client's address and the HTTPS flag itself. X-Forwarded-Host is never believed: the
        // host is the one checked above.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // On every response, also the API's, /up and an error page (audit 2026-12, L-23).
        $middleware->append(SecurityHeaders::class);

        // A changed password invalidates every other session of that user.
        $middleware->web(append: [
            AuthenticateSession::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            BlocksSuspendedAccountWrites::class,
            LimitsImpersonation::class,
            ThrottlePasswordConfirmation::class,
            EnforcesStaffSignIn::class,
            // The 'panel-writes' limiter in AppServiceProvider: changes only, a user at a time.
            'throttle:panel-writes',
            // Not AddLinkHeadersForPreloadedAssets: its Link header repeats every preload tag the page
            // already has and made the response header larger than nginx's default FastCGI buffer
            // once the security headers and encrypted cookies were added (a 502 from nginx).
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every API error is a problem document (RFC 9457), see RendersApiProblem; the panel's
        // own pages are unchanged.
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/*') ? RendersApiProblem::render($e) : null);
    })->create();
