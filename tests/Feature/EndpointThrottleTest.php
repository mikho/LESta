<?php

use App\Models\User;

/**
 * The endpoints that take a guess at a secret from someone who is not signed in stop answering
 * after their limit, whatever the guess was.
 */
test('an endpoint that takes a token or a code without a sign-in answers 429 past its limit', function (string $method, string $uri, int $limit) {
    foreach (range(1, $limit) as $ignored) {
        expect($this->json($method, $uri, ['token' => 'wrong'])->status())->not->toBe(429);
    }

    $this->json($method, $uri, ['token' => 'wrong'])->assertTooManyRequests();
})->with([
    'node enrollment' => ['POST', '/agent/v1/enroll', 5],
    'the database hand-off' => ['POST', '/internal/adminer-credentials', 30],
    'the webmail hand-off' => ['POST', '/internal/webmail-credentials', 30],
    'passkey sign-in options' => ['GET', '/passkeys/login/options', 10],
    'passkey sign-in' => ['POST', '/passkeys/login', 10],
]);

test('the two-factor challenge answers 429 after five wrong codes for one sign-in', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $ignored) {
        expect($this->withSession(['login.id' => $user->id])->post(route('two-factor.login.store'), ['code' => '000000'])->status())->not->toBe(429);
    }

    $this->withSession(['login.id' => $user->id])->post(route('two-factor.login.store'), ['code' => '000000'])->assertTooManyRequests();

    // Another sign-in has its own count.
    expect($this->withSession(['login.id' => User::factory()->create()->id])->post(route('two-factor.login.store'), ['code' => '000000'])->status())->not->toBe(429);
});
