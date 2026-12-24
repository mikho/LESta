<?php

namespace App\Actions\Support;

use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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
        $admin = User::query()->find((int) $impersonatorId);
        $membership = $membershipId !== null ? Membership::query()->find((int) $membershipId) : null;

        AuditEvent::create([
            'actor_type' => $admin?->getMorphClass(),
            'actor_id' => $admin?->getKey(),
            'auditable_type' => Membership::class,
            'auditable_id' => $membership?->getKey() ?? (int) $membershipId,
            'action' => 'impersonation.ended',
            'correlation_id' => (string) Str::uuid(),
            'metadata' => ['membership_id' => $membershipId],
        ]);

        // The administrator's login is gone, or they changed their password or signed out their
        // other sessions since this began (every other session of theirs ended then): this one
        // ends too, signed in as nobody.
        if ($admin === null || ! $this->markMatches($request, $admin)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return;
        }

        // Logged back in while the impersonation keys are still set, so RecordSignIn does not count
        // this as the admin signing in.
        Auth::loginUsingId($admin->id);
        $request->session()->forget(['impersonator_id', 'impersonated_membership_id', 'impersonation_started_at', 'impersonator_mark']);
        $request->session()->regenerate();
    }

    /**
     * Whether the administrator behind the session may still be signed in as the customer: their
     * login is the same as when it began, and they may still impersonate the membership.
     * LimitsImpersonation asks on every request, so a password change, "sign out everywhere else"
     * or a lost permission ends the impersonation at once, not only when it is stopped.
     */
    public function stillAllowed(Request $request): bool
    {
        $admin = User::query()->find((int) $request->session()->get('impersonator_id'));
        $membership = Membership::query()->find((int) $request->session()->get('impersonated_membership_id'));

        return $admin !== null
            && $membership !== null
            && $this->markMatches($request, $admin)
            && Gate::forUser($admin)->allows('impersonate', $membership);
    }

    /**
     * What the administrator's login was when the impersonation began: their password and their
     * remember token, which SecurityController::destroyOtherSessions replaces.
     */
    public static function markFor(User $admin): string
    {
        return hash('sha256', $admin->password.'|'.$admin->remember_token);
    }

    private function markMatches(Request $request, User $admin): bool
    {
        return hash_equals((string) $request->session()->get('impersonator_mark'), self::markFor($admin));
    }
}
