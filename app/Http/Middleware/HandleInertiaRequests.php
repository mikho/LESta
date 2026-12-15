<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'legal' => config('legal'),
            // Closures, so a partial reload (a page polling one prop) runs none of these queries.
            'auth' => fn (): array => [
                // Only the fields the pages read, never the whole model.
                'user' => $this->user($request),
                'is_provider_admin' => $request->user()?->isProviderAdmin() ?? false,
                // A user with no platform role can still be a delegated admin of one or more
                // nodes (see App\Models\NodeAdminGrant); the sidebar's own Nodes section stays
                // visible for them, scoped to just their own granted node(s), not the full fleet.
                'has_node_admin_grants' => $request->user()?->nodeAdminGrants()->exists() ?? false,
                // Real self-service account visibility: a user with at least one real membership
                // (owner or member) sees a "My account" nav entry pointing at their own account(s),
                // independent of any admin/node-admin capacity they may also hold.
                'has_any_account_membership' => $request->user()?->memberships()->whereNotNull('account_id')->exists() ?? false,
                // Set by App\Actions\Support\StartImpersonation (a real session swap, not the
                // separate read-only support view) for the persistent "you are impersonating X"
                // banner every page needs while it's active, and the admin's own name to return
                // to via App\Actions\Support\StopImpersonation.
                'impersonating' => $this->impersonating($request),
                // When a platform user without two-factor authentication must have turned it on
                // (EnforcesStaffSignIn); null for everyone else.
                'two_factor_deadline' => $request->user() !== null && EnforcesStaffSignIn::mustSetUp($request->user())
                    ? [
                        'at' => ($request->user()->two_factor_grace_until ?? now())->toIso8601String(),
                        'passed' => ! $request->user()->two_factor_grace_until?->isFuture(),
                    ]
                    : null,
                // Account owners and platform users may create API tokens (ApiTokenPolicy).
                'can_use_api_tokens' => $request->user()?->can('create', ApiToken::class) ?? false,
                // Account owners and webhooks.manage holders may manage webhooks (WebhookPolicy).
                'can_use_webhooks' => $request->user()?->can('viewAny', Webhook::class) ?? false,
                // The audit log: the platform-wide one, or the user's own accounts' (AuditEventPolicy).
                'can_view_audit_log' => $request->user() !== null && ($request->user()->hasPermission('audit_events.view_any') || $request->user()->memberships()->whereNotNull('account_id')->exists()),
            ],
            // The small account overview in the sidebar, on every page.
            'sidebarAccount' => fn (): ?array => $this->sidebarAccount($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * @return array{id: int, name: string, email: string, avatar: string|null, email_verified_at: string|null, pending_email: string|null, created_at: string|null, updated_at: string|null}|null
     */
    private function user(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->getAttribute('avatar'),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'pending_email' => $user->pending_email,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{name: string, package: string, primary_domain: string|null, previous_sign_in: string|null}|null
     */
    private function sidebarAccount(Request $request): ?array
    {
        $account = $request->user()?->memberships()->whereNotNull('account_id')->with('account.package')->first()?->account;

        if ($account === null) {
            return null;
        }

        return [
            'name' => $account->name,
            'package' => $account->package->name,
            'primary_domain' => $account->webDomains()->orderBy('id')->value('domain'),
            'previous_sign_in' => $request->user()->previous_login_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{admin_name: string}|null
     */
    private function impersonating(Request $request): ?array
    {
        $adminId = $request->session()->get('impersonator_id');

        if ($adminId === null) {
            return null;
        }

        $admin = User::query()->find((int) $adminId);

        return $admin === null ? null : ['admin_name' => $admin->name];
    }
}
