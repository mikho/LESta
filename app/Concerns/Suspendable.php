<?php

namespace App\Concerns;

use App\Enums\SuspensionSource;
use Illuminate\Database\Eloquent\Builder;

trait Suspendable
{
    public function suspend(SuspensionSource $source = SuspensionSource::Manual): void
    {
        $this->forceFill(['suspended_at' => now(), 'suspension_source' => $source])->save();
    }

    public function unsuspend(): void
    {
        $this->forceFill(['suspended_at' => null, 'suspension_source' => null])->save();
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Records a higher authority on a suspension that is already in place: a provider or reseller
     * suspending something its owner had already suspended must not leave the owner's own,
     * liftable suspension. Returns whether the source changed.
     */
    public function raiseSuspensionTo(SuspensionSource $source): bool
    {
        if (! $this->isSuspended() || $source->rank() <= ($this->suspension_source?->rank() ?? 0)) {
            return false;
        }

        $this->forceFill(['suspension_source' => $source])->save();

        return true;
    }

    /**
     * The two suspension fields as every page receives them.
     *
     * @return array{suspended_at: string|null, suspension_source: string|null}
     */
    public function suspensionProps(): array
    {
        return [
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'suspension_source' => $this->suspension_source?->value,
        ];
    }

    /**
     * Only what was suspended because its parent was (an account, a zone, a mail domain, a node),
     * which is what lifting the parent's suspension brings back.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSuspendedByCascade(Builder $query): void
    {
        $query->where('suspension_source', SuspensionSource::Cascade);
    }
}
