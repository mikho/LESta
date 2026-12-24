<?php

namespace App\Providers;

use App\Models\WebDomain;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The artisan commands that do the panel's work in production, refused like web requests
     * when the settings are unsafe.
     *
     * @var list<string>
     */
    private const WORKER_COMMANDS = ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->refuseUnsafeProductionSettings();
        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->throttlePasswordResetRoutes();

        TrustProxies::at(config('app.trusted_proxies'));

        Event::listen(DiagnosingHealth::class, $this->checkHealth(...));
    }

    /**
     * Two settings that only make sense on a developer's machine, and fail quietly in production:
     * SQLite ignores lockForUpdate (the quota, enrollment and audit chain locks), and the fake
     * provisioning driver reports every change as applied without telling a node. An unset
     * DB_CONNECTION or PROVISIONING_DRIVER gives exactly these, so production refuses to serve.
     *
     * Only web requests and the queue and scheduler workers are refused. Other artisan commands
     * run before .env exists (composer install runs package:discover, and an unset APP_ENV is
     * production), so refusing them would stop every install.
     */
    protected function refuseUnsafeProductionSettings(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        if ($this->app->runningInConsole() && ! $this->app->runningConsoleCommand(self::WORKER_COMMANDS)) {
            return;
        }

        $connection = (string) config('database.default');

        if (config("database.connections.{$connection}.driver") === 'sqlite') {
            throw new RuntimeException('LESta does not run in production on SQLite: set DB_CONNECTION=mariadb (or mysql) in .env.');
        }

        if (config('provisioning.driver') === 'fake') {
            throw new RuntimeException('LESta does not run in production with PROVISIONING_DRIVER=fake: set PROVISIONING_DRIVER=daemon in .env.');
        }
    }

    /**
     * What /up answers for: the database is reachable and, when operations are signed by
     * lesta-signer, its socket is there. A failure makes /up answer 500; the reason is logged.
     */
    protected function checkHealth(): void
    {
        DB::select('select 1');

        $signer = config('provisioning.signer');

        if ($signer['driver'] !== 'socket') {
            return;
        }

        // A connection, not a look at the file: the pool's open_basedir hides the socket's folder
        // from file functions, and a socket nobody listens on is no better than none.
        $connection = @stream_socket_client('unix://'.$signer['socket'], $errorCode, $errorMessage, 2);

        if ($connection === false) {
            throw new RuntimeException('The operation signer does not answer on its socket.');
        }

        fclose($connection);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );

        // Names users choose (their own, an account's) go into mail sent to any address. Without
        // this, "[text](https://…)" or "![](https://…)" in a name became a link or a remote
        // image in mail from the panel.
        Markdown::withSecuredEncoding();

        if (app()->isProduction()) {
            // Enrollment tokens, the long-lived node credential, and the session cookie all
            // depend on every request really being HTTPS (see AuthenticateNodeCredential and
            // config/session.php's own "secure" flag) -- forcing the scheme here means a stray
            // absolute http:// link, redirect, or asset URL can never be generated by the app
            // itself, on top of TrustProxies (bootstrap/app.php) correctly resolving the real
            // client scheme behind nginx.
            URL::forceScheme('https');

            // A misconfigured production deploy that skips install-cp.sh (which forces this
            // itself) must fail loudly, not silently leak stack traces, file paths, and SQL in
            // error responses to every visitor.
            if (config('app.debug')) {
                throw new RuntimeException('APP_DEBUG must be false when APP_ENV=production.');
            }
        }
    }

    /**
     * Configure rate limiting for the agent-facing routes (routes/agent.php).
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('agent', function (Request $request) {
            return Limit::perMinute(120)->by($request->bearerToken() ?? $request->ip());
        });

        // The public API: per token, reads and writes counted apart, and per user across all of
        // their tokens twice that. AuthenticateApiToken runs first, so the token is known here.
        RateLimiter::for('api', function (Request $request) {
            $token = $request->attributes->get('api_token');
            $kind = $request->isMethodSafe() ? 'read' : 'write';
            $perMinute = $kind === 'read' ? 120 : 30;

            return [
                Limit::perMinute($perMinute)->by("api:{$kind}:token:{$token?->id}"),
                Limit::perMinute($perMinute * 2)->by("api:{$kind}:user:{$token?->user_id}"),
            ];
        });

        // Every change a signed-in user makes in the panel (the web middleware group carries
        // this): 240 a minute a user. Reads are not counted, and a route with a throttle of its
        // own keeps only that one.
        RateLimiter::for('panel-writes', function (Request $request) {
            if ($request->user() === null || $request->isMethodSafe()) {
                return Limit::none();
            }

            foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'throttle:') && $middleware !== 'throttle:panel-writes') {
                    return Limit::none();
                }
            }

            return Limit::perMinute(240)->by('panel-writes:'.$request->user()->id);
        });

        // A node's operation results, counted apart from its heartbeat ('agent' above). The fast
        // lane hands out at most ten operations every two seconds and posts each result on its own,
        // so this is above what it can send (scan F42).
        RateLimiter::for('agent-results', function (Request $request) {
            return Limit::perMinute(600)->by($request->bearerToken() ?? $request->ip());
        });

        // What one account's file manager and log viewer may ask of its node: each request becomes a
        // fast-lane operation whose result (up to a 4 MB file) the node posts and the panel keeps
        // for a while. Counted per account, whoever of its members asks, and per user across their
        // accounts (scan F14, F41, F42). The domain is still a uuid here: route bindings run after
        // the throttle.
        RateLimiter::for('file-manager', function (Request $request) {
            if ($request->user() === null || $request->isMethodSafe()) {
                return Limit::none();
            }

            $webDomain = $request->route('webDomain');
            $accountId = $webDomain instanceof WebDomain
                ? $webDomain->account_id
                : WebDomain::query()->where('uuid', (string) $webDomain)->value('account_id');

            return [
                Limit::perMinute(60)->by('file-manager:account:'.$accountId),
                Limit::perMinute(240)->by('file-manager:user:'.$request->user()->id),
            ];
        });

        RateLimiter::for('agent-enroll', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // files.manager.v1's own dedicated fast-lane poll, hit every 1-2 seconds per node (see
        // agent/internal/daemon's own fileops.go), not once a minute like the general 'agent'
        // bucket above -- a separate, deliberately more generous limit so this lane never
        // competes with or gets throttled by the general heartbeat traffic sharing the same
        // bearer token.
        RateLimiter::for('agent-files', function (Request $request) {
            return Limit::perMinute(600)->by($request->bearerToken() ?? $request->ip());
        });

        RateLimiter::for('reset-password', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });

        // The one-time token redemptions of tools.adminer.v1 and mail.webmail.v1: called by a node's
        // Adminer (.install/services/adminer/vendor/adminer-lesta-login.php) and Roundcube
        // (.install/services/webmail/vendor/lesta_autologin/lesta_autologin.php) with nothing but
        // the token. Every redemption from a node comes from the node's own address, so the limit
        // is per token, not per address: keyed by address, anyone who could reach a node's Adminer
        // or webmail used up the budget every tenant on it shared (scan F5, F6). Tokens that match
        // nothing are limited per address in AuthenticateAdminerToken and AuthenticateWebmailToken.
        RateLimiter::for('adminer-credentials', function (Request $request) {
            $token = $request->bearerToken();

            return $token === null ? Limit::none() : Limit::perMinute(10)->by('adminer-credentials:'.hash('sha256', $token));
        });

        RateLimiter::for('webmail-credentials', function (Request $request) {
            $token = $request->bearerToken();

            return $token === null ? Limit::none() : Limit::perMinute(10)->by('webmail-credentials:'.hash('sha256', $token));
        });
    }

    /**
     * Fortify's own password.email/password.update routes (vendor/laravel/fortify/routes/
     * routes.php) have no rate-limiting hook at all -- unlike login/two-factor/passkeys, which
     * each read a named limiter from config('fortify.limiters.*'), Fortify never exposes an
     * equivalent config key for password reset. Both routes are unlimited requests otherwise:
     * unbounded "forgot password" submissions enable email-flooding a target address, and
     * unbounded reset-token submissions remove the last friction against a leaked/guessed token.
     *
     * Enforced on the RouteMatched event, not by attaching the "throttle:reset-password"
     * middleware to the already-registered routes by name: confirmed directly (not assumed) that
     * this app's routing bootstrap only finishes loading route files (including Fortify's own,
     * package-discovered separately from this app's own FortifyServiceProvider) AFTER
     * Application::booted() callbacks already fired, so a route mutation deferred to
     * app()->booted() silently never finds the route and never attaches anything. RouteMatched
     * fires per-request, strictly after routing has resolved a real match, sidestepping that
     * ordering question entirely. Reuses the "reset-password" limiter registered above as the
     * single source of truth for the actual limit.
     */
    protected function throttlePasswordResetRoutes(): void
    {
        Route::matched(function (RouteMatched $event): void {
            if (! in_array($event->route->getName(), ['password.email', 'password.update'], true)) {
                return;
            }

            $limit = RateLimiter::limiter('reset-password')($event->request);

            if (RateLimiter::tooManyAttempts($limit->key, $limit->maxAttempts)) {
                throw new TooManyRequestsHttpException(RateLimiter::availableIn($limit->key));
            }

            RateLimiter::hit($limit->key, $limit->decaySeconds);
        });
    }
}
