<?php

use App\Models\AdminerAccessToken;
use App\Models\Node;
use App\Models\TenantDatabase;
use Illuminate\Support\Facades\Process;

/**
 * Runs the node's real Adminer entry point (.install/services/adminer/vendor/adminer-lesta-login.php
 * with the vendored adminer.php) in a PHP process of its own, with the given request.
 *
 * @param  array{method?: string, get?: array<string, string>, post?: array<string, mixed>, cookie?: array<string, string>}  $request
 */
function runAdminerEntryPoint(array $request): string
{
    $harness = tempnam(sys_get_temp_dir(), 'lesta-adminer-');
    file_put_contents($harness, '<?php
        $request = json_decode(getenv("LESTA_TEST_REQUEST"), true);
        $_SERVER["REQUEST_METHOD"] = $request["method"] ?? "GET";
        $_SERVER["REQUEST_URI"] = "/__lesta-adminer__";
        $_SERVER["SCRIPT_NAME"] = "/__lesta-adminer__";
        $_SERVER["HTTP_HOST"] = "node1.example.test";
        $_SERVER["REMOTE_ADDR"] = "203.0.113.9";
        $_GET = $request["get"] ?? [];
        $_POST = $request["post"] ?? [];
        $_COOKIE = $request["cookie"] ?? [];
        require getenv("LESTA_TEST_ENTRY_POINT");
    ');

    try {
        $result = Process::env([
            'LESTA_TEST_REQUEST' => json_encode($request),
            'LESTA_TEST_ENTRY_POINT' => base_path('.install/services/adminer/vendor/adminer-lesta-login.php'),
        ])->run([PHP_BINARY, $harness]);
    } finally {
        unlink($harness);
    }

    return $result->output();
}

test('a login form posted without a panel token is refused, never connected', function () {
    $output = runAdminerEntryPoint([
        'method' => 'POST',
        'post' => ['auth' => ['driver' => 'server', 'server' => '127.0.0.1:65000', 'username' => 'x', 'password' => 'y', 'db' => '']],
    ]);

    expect($output)->toContain('LESta Adminer: sign in from the LESta panel.')
        ->not->toContain('Connection refused');
});

test('a remember-me cookie naming another server never makes the node connect to it', function () {
    $key = implode('-', array_map(base64_encode(...), ['server', '127.0.0.1:65000', 'x', '']));

    $output = runAdminerEntryPoint([
        'get' => ['server' => '127.0.0.1:65000', 'username' => 'x'],
        'cookie' => ['adminer_permanent' => $key.':'],
    ]);

    expect($output)->not->toContain('Connection refused')
        ->toContain('Open Adminer from the LESta panel');
});

test('the page offers no login form of Adminer\'s own', function () {
    expect(runAdminerEntryPoint([]))
        ->toContain('Open Adminer from the LESta panel')
        ->not->toContain('auth[server]');
});

test('a malformed panel token is refused', function () {
    expect(runAdminerEntryPoint(['method' => 'POST', 'post' => ['lesta_token' => 'not a token!']]))
        ->toContain('LESta Adminer: this link is invalid, expired, or already used.');
});

test('the entry point admits exactly the database server the panel hands out', function () {
    $tenantDatabase = TenantDatabase::factory()->for(Node::factory())->create();
    $raw = 'test-token-'.bin2hex(random_bytes(16));
    AdminerAccessToken::create([
        'token_hash' => hash('sha256', $raw),
        'tenant_database_id' => $tenantDatabase->id,
        'expires_at' => now()->addSeconds(60),
    ]);

    $credentials = $this->withToken($raw)->postJson('/internal/adminer-credentials')->assertOk()->json();

    $entryPoint = file_get_contents(base_path('.install/services/adminer/vendor/adminer-lesta-login.php'));
    preg_match("/const LESTA_ADMINER_DATABASE_SERVER = '([^']+)';/", $entryPoint, $pinned);

    expect($pinned[1] ?? null)->toBe($credentials['host'].':'.$credentials['port']);
});
