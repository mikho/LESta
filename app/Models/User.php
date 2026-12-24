<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $pending_email
 * @property Carbon|null $two_factor_grace_until
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property Carbon|null $previous_login_at
 * @property string|null $previous_login_ip
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Per-instance memoization cache for isProviderAdmin()/hasPermission()/hasAccountRole()/
     * hasAnyAccountMembership()/hasNodeAdminGrant() below -- see rememberAuthorizationCheck()'s
     * own doc comment for why this is safe here.
     *
     * @var array<string, bool>
     */
    private array $authorizationCheckCache = [];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_grace_until' => 'datetime',
            'last_login_at' => 'datetime',
            'previous_login_at' => 'datetime',
        ];
    }

    /**
     * The reset mail goes out after the response, so sending it does not make the forgot-password
     * form answer a known address later than an unknown one (UniformPasswordResetLinkController).
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        defer(fn () => $this->notify(new ResetPassword($token)));
    }

    /**
     * @return HasMany<ApiToken, $this>
     */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    /**
     * A deleted user's sessions go with them, on every device (the sessions table has no foreign
     * key to users).
     */
    protected static function booted(): void
    {
        static::deleting(function (self $user): void {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        });
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return HasMany<NodeAdminGrant, $this>
     */
    public function nodeAdminGrants(): HasMany
    {
        return $this->hasMany(NodeAdminGrant::class);
    }

    public function isPlatformUser(): bool
    {
        return $this->rememberAuthorizationCheck('isPlatformUser', fn (): bool => $this->memberships()->whereNull('account_id')->exists());
    }

    /**
     * Whether two-factor authentication is mandatory for this user: a platform user or a node
     * admin grant holder (App\Http\Middleware\EnforcesStaffSignIn). One query for both.
     */
    public function isStaffOrNodeAdmin(): bool
    {
        return $this->rememberAuthorizationCheck('isStaffOrNodeAdmin', fn (): bool => static::query()
            ->whereKey($this->getKey())
            ->where(fn ($query) => $query
                ->whereHas('memberships', fn ($memberships) => $memberships->whereNull('account_id'))
                ->orWhereHas('nodeAdminGrants'))
            ->exists());
    }

    /**
     * Whether this user is the owner of at least one account through a direct membership.
     */
    public function ownsAnyAccount(): bool
    {
        return $this->rememberAuthorizationCheck('ownsAnyAccount', fn (): bool => $this->memberships()->whereNotNull('account_id')
            ->whereHas('role', fn ($query) => $query->where('name', 'owner'))->exists());
    }

    public function isProviderAdmin(): bool
    {
        return $this->rememberAuthorizationCheck('isProviderAdmin', fn (): bool => $this->memberships()->whereNull('account_id')
            ->whereHas('role', fn ($query) => $query->where('name', 'provider_admin'))->exists());
    }

    /**
     * True for a direct membership on $account with role $roleName, or (see Account::
     * resellerAccount's own doc comment) the exact same role on the reseller account that
     * manages $account, if any -- a reseller-account owner is indistinguishable from a direct
     * owner everywhere this method is already the authorization boundary, with zero changes
     * needed to any individual resource policy. Bounded to one real hop: AssignAccountToReseller
     * refuses to make a reseller account itself reseller-managed, so this can never loop.
     */
    public function hasAccountRole(Account $account, string $roleName): bool
    {
        return $this->rememberAuthorizationCheck("hasAccountRole:{$account->id}:{$roleName}", function () use ($account, $roleName): bool {
            if ($this->memberships()->where('account_id', $account->id)
                ->whereHas('role', fn ($query) => $query->where('name', $roleName))->exists()) {
                return true;
            }

            if ($account->reseller_account_id === null) {
                return false;
            }

            return $this->hasAccountRole($account->resellerAccount, $roleName);
        });
    }

    /**
     * True for any direct membership on $account (any role), or the same reseller-account
     * fallback as hasAccountRole() above. This exists because view/viewAny abilities across this
     * app's own resource policies check membership existence directly rather than going through
     * hasAccountRole() (there is no single "any role" role name to check) -- see e.g.
     * WebDomainPolicy::viewAny.
     */
    public function hasAnyAccountMembership(Account $account): bool
    {
        return $this->rememberAuthorizationCheck("hasAnyAccountMembership:{$account->id}", function () use ($account): bool {
            if ($this->memberships()->where('account_id', $account->id)->exists()) {
                return true;
            }

            if ($account->reseller_account_id === null) {
                return false;
            }

            return $this->hasAnyAccountMembership($account->resellerAccount);
        });
    }

    /**
     * Whether this user's platform-scope membership's role carries $name (a
     * Permission::CATALOG entry), via the real permission_role grant --
     * never a role-name check. Mirrors isProviderAdmin()'s own
     * whereNull('account_id') scoping: a permission is always a platform-
     * wide grant, never derived from any one account-scoped membership.
     */
    public function hasPermission(string $name): bool
    {
        return $this->rememberAuthorizationCheck("hasPermission:{$name}", fn (): bool => $this->memberships()->whereNull('account_id')
            ->whereHas('role.permissions', fn ($query) => $query->where('name', $name))->exists());
    }

    /**
     * Whether this user has been delegated full admin of $node specifically (see
     * App\Models\NodeAdminGrant's own doc comment): infrastructure-only, never a path to any
     * tenant resource hosted on that node. A full provider_admin always passes too, so callers
     * never need to check isProviderAdmin() separately alongside this.
     */
    public function hasNodeAdminGrant(Node $node): bool
    {
        return $this->rememberAuthorizationCheck("hasNodeAdminGrant:{$node->id}", fn (): bool => $this->isProviderAdmin()
            || $this->nodeAdminGrants()->where('node_id', $node->id)->exists());
    }

    /**
     * Every method above ran a fresh DB query on every single call, with several of them called
     * repeatedly within one request (HandleInertiaRequests::share() alone calls three of them on
     * every page load, before any controller even runs). Memoized per instance, keyed by method
     * name plus arguments (a single flag per method would be wrong, not just stale:
     * hasAccountRole()/hasAnyAccountMembership() recurse onto the SAME instance with a DIFFERENT
     * $account argument for a reseller fallback). Safe for the lifetime of one instance because
     * this app has no Octane/long-lived worker reusing a User instance across requests, and
     * nothing in this codebase mutates a membership/role/grant and then re-checks the same check
     * on the same already-loaded User instance expecting a fresh answer within one request
     * (confirmed directly before adding this, not assumed) -- every real caller either checks
     * once per request or checks a freshly-loaded actor.
     */
    private function rememberAuthorizationCheck(string $key, Closure $resolve): bool
    {
        return $this->authorizationCheckCache[$key] ??= $resolve();
    }
}
