<?php

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/**
 * The host check is off while tests run; these run as production does.
 */
function asProductionOn(string $url): void
{
    config(['app.url' => $url]);
    app()->detectEnvironment(fn (): string => 'production');
}

// Symfony keeps the trusted hosts in a static; the next test must start without them.
afterEach(fn () => Request::setTrustedHosts([]));

test('a request for another host name is refused, so a reset link cannot point elsewhere', function () {
    Notification::fake();
    $user = User::factory()->create();
    asProductionOn('https://panel.example:8443');

    $this->post('https://evil.example/forgot-password', ['email' => $user->email])->assertBadRequest();
    $this->get('https://evil.example/login')->assertBadRequest();
    $this->get('https://sub.panel.example/login')->assertBadRequest();

    Notification::assertNothingSent();

    // The request forgery check is skipped only while the environment is "testing".
    $this->withoutMiddleware(PreventRequestForgery::class)
        ->post('https://panel.example:8443/forgot-password', ['email' => $user->email])->assertRedirect();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        return str_starts_with($notification->toMail($user)->actionUrl, 'https://panel.example:8443/');
    });
});

test('a host named in TRUSTED_HOSTS is answered too', function () {
    config(['app.trusted_hosts' => ['panel.internal']]);
    asProductionOn('https://panel.example');

    $this->get('https://panel.internal/login')->assertOk();
    $this->get('https://other.internal/login')->assertBadRequest();
});

test('no proxy is believed by default, and a forwarded host never is', function () {
    expect(config('app.trusted_proxies'))->toBe([]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.77', 'X-Forwarded-Host' => 'evil.example'])
        ->get('/dashboard');

    expect(request()->ip())->toBe('127.0.0.1');
    $response->assertRedirect(route('login'));
    expect($response->headers->get('Location'))->not->toContain('evil.example');

    TrustProxies::at(['127.0.0.1']);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.77', 'X-Forwarded-Host' => 'evil.example'])
        ->get('/dashboard');

    expect(request()->ip())->toBe('203.0.113.77')
        ->and($response->headers->get('Location'))->not->toContain('evil.example');

    TrustProxies::at(config('app.trusted_proxies'));
});

test('a forged forwarded address is not what the audit log records', function () {
    $user = User::factory()->create();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.77'])
        ->post('/login', ['email' => $user->email, 'password' => 'not-the-password']);

    expect(AuditEvent::query()->latest('id')->value('ip_address'))->toBe('198.51.100.9');
});
