<?php

use App\Providers\AppServiceProvider;

/**
 * Boots the application's provider again as production would.
 *
 * @param  array<string, mixed>  $config
 */
function bootAsProduction(array $config): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config(['database.default' => 'mariadb', 'provisioning.driver' => 'daemon', ...$config]);

    (new AppServiceProvider(app()))->boot();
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
