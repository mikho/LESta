<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UniformSignInTime;
use App\Http\Controllers\Auth\UniformPasswordResetLinkController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;
use Laravel\Fortify\Http\Responses\LogoutResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // An unknown address, or one asked for too often, is answered like a sent link: the form
        // never tells which addresses have a user.
        $this->app->bind(
            FailedPasswordResetLinkRequestResponse::class,
            fn () => new SuccessfulPasswordResetLinkRequestResponse(PasswordBroker::RESET_LINK_SENT),
        );
        $this->app->bind(PasswordResetLinkController::class, UniformPasswordResetLinkController::class);

        // Setting a new password with an unknown address fails as a wrong token does, not with
        // "We can't find a user with that email address".
        $this->app->bind(
            FailedPasswordResetResponseContract::class,
            fn ($app, array $parameters) => new FailedPasswordResetResponse(
                $parameters['status'] === PasswordBroker::INVALID_USER ? PasswordBroker::INVALID_TOKEN : $parameters['status'],
            ),
        );

        // Signing out clears the encrypted page history (config/inertia.php), so going back
        // shows nothing the signed-out user saw.
        $this->app->singleton(LogoutResponseContract::class, fn () => new class extends LogoutResponse
        {
            public function toResponse($request)
            {
                Inertia::clearHistory();

                return parent::toResponse($request);
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Fortify's own login pipeline with one step added: an unknown address is answered as
        // slowly as a wrong password.
        Fortify::authenticateThrough(fn (Request $request): array => array_filter([
            config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
            config('fortify.lowercase_usernames') ? CanonicalizeUsername::class : null,
            UniformSignInTime::class,
            Features::enabled(Features::twoFactorAuthentication()) ? RedirectsIfTwoFactorAuthenticatable::class : null,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ]));
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        // Five guesses a minute alone is 7200 a day against a six-digit code: the hourly limit
        // makes that 480.
        RateLimiter::for('two-factor', function (Request $request) {
            $login = (string) $request->session()->get('login.id');

            return [Limit::perMinute(5)->by($login), Limit::perHour(20)->by('hour|'.$login)];
        });

        // By address and client, by address alone, and by client alone: guesses spread over many
        // clients, or one client trying many addresses, still meet a limit. Sixty an hour is far
        // above what a person mistypes.
        RateLimiter::for('login', function (Request $request) {
            $email = Str::transliterate(Str::lower((string) $request->input(Fortify::username())));

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perHour(60)->by('email|'.$email),
                Limit::perMinute(20)->by('client|'.$request->ip()),
            ];
        });

        // Fortify's e-mail verification routes, six a minute as Fortify's default, under a name of
        // their own so they are not counted with the user's other throttled routes.
        RateLimiter::for('verification', fn (Request $request) => Limit::perMinute(6)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // By client address only: nothing the caller sends chooses the key.
        RateLimiter::for('passkeys', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));
    }
}
