<?php

use App\Models\User;
use Illuminate\Http\Middleware\TrustProxies;
use Inertia\Testing\AssertableInertia as Assert;

test('every page carries the browser security headers', function () {
    $response = $this->get(route('login'));

    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()')
        ->and(file_get_contents(public_path('robots.txt')))->toContain("Disallow: /\n");
});

test('page history is encrypted, and signing out clears it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->component('dashboard'));
    expect($this->actingAs($user)->get(route('dashboard'))->viewData('page')['encryptHistory'] ?? false)->toBeTrue();

    $this->actingAs($user)->post(route('logout'))->assertSessionHas('inertia.clear_history', true);
});

test('the content security policy only allows this site and the nonce of the inline script', function () {
    $response = $this->get(route('login'));
    $policy = $response->headers->get('Content-Security-Policy');

    expect($policy)->toContain("default-src 'self'")
        ->and($policy)->toContain("object-src 'none'")
        ->and($policy)->toContain("frame-ancestors 'none'")
        ->and($policy)->toContain("base-uri 'self'")
        ->and($policy)->not->toContain('unsafe-eval')
        ->and($policy)->not->toContain("script-src 'self' 'unsafe-inline'");

    preg_match("/script-src 'self' 'nonce-([A-Za-z0-9+\/=_-]+)'/", $policy, $matches);

    expect($matches)->toHaveCount(2);

    // The appearance script and the build's script tags carry exactly that nonce.
    $response->assertSee('<script nonce="'.$matches[1].'">', false);
});

test('each response gets its own nonce', function () {
    $nonce = fn () => preg_match("/'nonce-([^']+)'/", $this->get(route('login'))->headers->get('Content-Security-Policy'), $m) ? $m[1] : null;

    expect($nonce())->not->toBe($nonce());
});

test('strict transport security is sent only over https', function () {
    $this->get(route('login'))->assertHeaderMissing('Strict-Transport-Security');

    // A forwarded protocol from a proxy nobody named changes nothing.
    $this->get(route('login'), ['X-Forwarded-Proto' => 'https'])->assertHeaderMissing('Strict-Transport-Security');

    // nginx hands the request over by FastCGI with the HTTPS flag set.
    $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

    // Behind a TLS-terminating proxy the app was told to trust, the forwarded protocol marks it secure.
    TrustProxies::at(['127.0.0.1']);
    $this->get(route('login'), ['X-Forwarded-Proto' => 'https'])->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    TrustProxies::at(config('app.trusted_proxies'));
});

test('the headers are also on an API answer, the health address and a page that does not exist', function (string $path) {
    $this->get($path)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
})->with(['/api/v1/accounts', '/up', '/no-such-page']);

test('an appearance cookie with anything but a known value is ignored', function (string $cookie, string $shown) {
    $this->withUnencryptedCookie('appearance', $cookie)->get(route('login'))
        ->assertSee("const appearance = '".$shown."';", false);
})->with([
    'a known value' => ['dark', 'dark'],
    'script text' => ["';alert(1);//", 'system'],
]);
