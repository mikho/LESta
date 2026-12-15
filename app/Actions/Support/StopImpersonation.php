<?php

namespace App\Actions\Support;

use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class StopImpersonation
{
    public function handle(Request $request): void
    {
        $impersonatorId = $request->session()->get('impersonator_id');

        if ($impersonatorId === null) {
            return;
        }

        $membershipId = $request->session()->get('impersonated_membership_id');
        $admin = User::query()->findOrFail((int) $impersonatorId);
        $membership = $membershipId !== null ? Membership::query()->find((int) $membershipId) : null;

        AuditEvent::create([
            'actor_type' => $admin->getMorphClass(),
            'actor_id' => $admin->getKey(),
            'auditable_type' => Membership::class,
            'auditable_id' => $membership?->getKey() ?? (int) $membershipId,
            'action' => 'impersonation.ended',
            'correlation_id' => (string) Str::uuid(),
            'metadata' => ['membership_id' => $membershipId],
        ]);

        // The administrator changed their password since this began (every other session of theirs
        // ended then): this one ends too, signed in as nobody.
        if (! hash_equals((string) $request->session()->get('impersonator_password_mark'), hash('sha256', (string) $admin->password))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return;
        }

        // Logged back in while the impersonation keys are still set, so RecordSignIn does not count
        // this as the admin signing in.
        Auth::loginUsingId($admin->id);
        $request->session()->forget(['impersonator_id', 'impersonated_membership_id', 'impersonation_started_at', 'impersonator_password_mark']);
        $request->session()->regenerate();
    }
}
