<?php

use App\Providers\AppServiceProvider;

/**
 * Boots the application's provider again as production would, as the given artisan command.
 *
 * @param  array<string, mixed>  $config
 */
function bootAsProduction(array $config, string $command = 'queue:work'): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.debug' => false, 'database.default' => 'mariadb', 'provisioning.driver' => 'daemon', ...$config]);

    $argv = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['artisan', $command];

    try {
        (new AppServiceProvider(app()))->boot();
    } finally {
        $_SERVER['argv'] = $argv;
    }
}

test('production refuses to start on SQLite', function () {
    $connection = config('database.default');

    expect(fn () => bootAsProduction(['database.default' => 'sqlite']))->toThrow(RuntimeException::class, 'SQLite');

    config(['database.default' => $connection]);
});

test('production refuses to start with the fake provisioning driver', function () {
    bootAsProduction(['provisioning.driver' => 'fake']);
})->throws(RuntimeException::class, 'PROVISIONING_DRIVER=fake');

test('production starts on MariaDB with the daemon driver', function () {
    bootAsProduction([]);

    expect(app()->isProduction())->toBeTrue();
});

test('install-time commands run before .env sets a safe driver', function () {
    bootAsProduction(['provisioning.driver' => 'fake'], 'package:discover');

    expect(app()->isProduction())->toBeTrue();
});
