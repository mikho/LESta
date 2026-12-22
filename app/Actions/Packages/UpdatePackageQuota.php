<?php

namespace App\Actions\Packages;

use App\Exceptions\PackageQuotaExceededException;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Package;
use App\Models\PackageLimit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UpdatePackageQuota
{
    public function handle(User $actor, Package $package, string $resourceType, ?int $limitValue): PackageLimit
    {
        Gate::forUser($actor)->authorize('update', $package);

        return DB::transaction(function () use ($actor, $package, $resourceType, $limitValue): PackageLimit {
            if ($resourceType === 'memberships' && $limitValue !== null) {
                $violates = Account::query()
                    ->where('package_id', $package->id)
                    ->whereHas('memberships', operator: '>', count: $limitValue)
                    ->exists();

                if ($violates) {
                    throw new PackageQuotaExceededException($resourceType, $limitValue);
                }
            }

            $previous = PackageLimit::query()->where('package_id', $package->id)->where('resource_type', $resourceType)->first();

            $limit = PackageLimit::query()->updateOrCreate(
                ['package_id' => $package->id, 'resource_type' => $resourceType],
                ['limit_value' => $limitValue],
            );

            AuditEvent::record($package, 'package.limit_updated', $actor, null, [
                'resource_type' => $resourceType,
                'from' => $previous === null ? 'none' : $previous->limit_value,
                'to' => $limitValue,
            ]);

            return $limit;
        });
    }
}
