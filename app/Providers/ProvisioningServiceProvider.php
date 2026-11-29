<?php

namespace App\Providers;

use App\Contracts\OperationSigner;
use App\Contracts\Provisioner;
use App\Services\Provisioning\DaemonProvisioner;
use App\Services\Provisioning\FakeOperationSigner;
use App\Services\Provisioning\FakeProvisioner;
use App\Services\Provisioning\UnixSocketOperationSigner;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class ProvisioningServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Provisioner::class, function (): Provisioner {
            /** @var string $driver */
            $driver = config('provisioning.driver');

            return match ($driver) {
                'fake' => new FakeProvisioner,
                'daemon' => new DaemonProvisioner,
                default => throw new InvalidArgumentException("Unsupported provisioning driver [{$driver}]."),
            };
        });

        // A singleton, so a test can reach the fake it was given and change how it behaves.
        $this->app->singleton(OperationSigner::class, function (): OperationSigner {
            /** @var string $driver */
            $driver = config('provisioning.signer.driver');

            return match ($driver) {
                'fake' => new FakeOperationSigner,
                'socket' => new UnixSocketOperationSigner((string) config('provisioning.signer.socket')),
                default => throw new InvalidArgumentException("Unsupported operation signer driver [{$driver}]."),
            };
        });
    }
}
