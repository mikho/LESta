<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\UniformPasswordResetLinkController;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('an unknown address is answered like a known one', function () {
    Notification::fake();
    $user = User::factory()->create();

    $known = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);
    $unknown = $this->from(route('password.request'))->post(route('password.email'), ['email' => 'nobody@example.com']);

    $unknown->assertSessionHasNoErrors()->assertRedirect($known->headers->get('Location'));
    expect($unknown->getSession()->get('status'))->toBe($known->getSession()->get('status'));
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

test('a new password for an unknown address fails as a wrong token does (scan F12)', function () {
    $user = User::factory()->create();
    $attempt = fn (string $email) => $this->postJson(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ])->assertUnprocessable()->json('errors.email');

    expect($attempt('nobody@example.com'))->toBe($attempt($user->email));
});

test('the forgot-password form answers no sooner for an unknown address than for a known one (scan F38)', function () {
    Notification::fake();
    $user = User::factory()->create();

    $started = hrtime(true);
    $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertRedirect();
    $unknownMicroseconds = (hrtime(true) - $started) / 1000;

    $this->post(route('password.email'), ['email' => $user->email])->assertRedirect();

    expect($unknownMicroseconds)->toBeGreaterThanOrEqual(UniformPasswordResetLinkController::MINIMUM_MICROSECONDS);
    Notification::assertSentTo($user, ResetPassword::class);
});

test('requesting a reset link is rate limited', function () {
    Notification::fake();

    // A different, nonexistent address each time: Laravel's own password-broker cooldown
    // (config/auth.php's "throttle") only ever engages for a real user it just emailed, so
    // reusing one real address would trip that unrelated 60-second cooldown on request 2,
    // before this test ever reaches the "reset-password" limiter under test here -- also a more
    // realistic shape for the actual threat (flooding many different target addresses from one
    // IP), not repeatedly emailing the same one.
    for ($i = 0; $i < 3; $i++) {
        $this->post(route('password.email'), ['email' => "nonexistent-{$i}@example.com"])->assertStatus(302);
    }

    $this->post(route('password.email'), ['email' => 'nonexistent-4@example.com'])->assertStatus(429);
});

test('submitting a reset is rate limited', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 3; $i++) {
        $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertSessionHasErrors('email');
    }

    $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ])->assertStatus(429);
});

test('a password reset revokes the API tokens made before it', function () {
    $user = User::factory()->create();
    ApiToken::factory()->for($user)->create();

    app(ResetUserPassword::class)->reset($user, ['password' => 'a-new-password-1', 'password_confirmation' => 'a-new-password-1']);

    expect($user->apiTokens()->count())->toBe(0);
});
