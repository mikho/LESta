<?php

namespace App\Http\Controllers\Domains;

use App\Actions\AccountNodeIdentities\UpdateSshPublicKey;
use App\Actions\Domains\CreateWebDomain;
use App\Actions\Domains\DeleteWebDomain;
use App\Actions\Domains\SuspendWebDomain;
use App\Actions\Domains\UnsuspendWebDomain;
use App\Actions\Domains\UpdateWebDomain;
use App\Actions\Provisioning\EnsuresAccountNodeIdentity;
use App\Actions\Provisioning\ResolvesWebCapableNode;
use App\Concerns\ListsCustomerResources;
use App\Concerns\PresentsProvisioningStatus;
use App\Concerns\ResolvesCurrentAccount;
use App\Enums\NodeCapabilityType;
use App\Enums\PhpVersion;
use App\Exceptions\NoWebCapableNodeAvailableException;
use App\Exceptions\ResourceQuotaExceededException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Domains\StoreWebDomainRequest;
use App\Http\Requests\Domains\UpdateSshPublicKeyRequest;
use App\Http\Requests\Domains\UpdateWebDomainRequest;
use App\Models\AccountNodeIdentity;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\Node;
use App\Models\WebDomain;
use App\Models\WebDomainProtectedDir;
use App\Models\WebDomainProtectedDirUser;
use App\Models\WebDomainRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WebDomainController extends Controller
{
    use ListsCustomerResources;
    use PresentsProvisioningStatus;
    use ResolvesCurrentAccount;

    /**
     * Show the account's web domain list.
     */
    public function index(Request $request): Response
    {
        if ($request->user()->can('viewAnyAcrossAccounts', WebDomain::class)) {
            return Inertia::render('domains/index', [
                'webDomains' => null,
                'search' => '',
                'customers' => $this->customerListing(
                    $request,
                    WebDomain::query()->with(['aliases', 'latestProvisioningOperation']),
                    fn (WebDomain $item): array => $this->present($item),
                    'domain',
                    ['domain' => 'web_domains.domain'],
                ),
            ]);
        }

        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return Inertia::render('domains/index', ['webDomains' => null, 'search' => '']);
        }

        Gate::authorize('viewAny', [WebDomain::class, $account]);

        $search = trim((string) $request->string('search'));

        $webDomains = $account->webDomains()
            ->with(['aliases', 'latestProvisioningOperation'])
            ->when($search !== '', fn ($query) => $query->where('domain', 'like', '%'.$search.'%'))
            ->orderBy('domain')
            ->paginate(15)
            ->withQueryString();

        $webDomains->through(fn (WebDomain $webDomain): array => $this->present($webDomain));

        return Inertia::render('domains/index', [
            'webDomains' => $webDomains,
            'search' => $search,
        ]);
    }

    /**
     * Show the form for creating a new web domain. No account -> nothing sensible to render;
     * back to the index, which shows the same real "no hosting account" notice.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('domains.index');
        }

        Gate::authorize('create', [WebDomain::class, $account]);

        // What the server a new domain lands on can do, so the form offers PHP and automatic
        // HTTPS by default where they work and explains where they do not.
        try {
            [$node] = app(ResolvesWebCapableNode::class)->resolve();
        } catch (NoWebCapableNodeAvailableException) {
            $node = null;
        }

        return Inertia::render('domains/create', [
            'offers' => [
                'php' => $node?->hasCapability(NodeCapabilityType::WebPhpFpm) ?? false,
                'automatic_https' => $node?->hasCapability(NodeCapabilityType::TlsAcme) ?? false,
                'apache' => Node::query()->whereNull('suspended_at')
                    ->whereHas('capabilities', fn ($query) => $query->where('capability', NodeCapabilityType::WebApache->value)->whereNull('suspended_at'))
                    ->exists(),
                'php_versions' => $node?->availablePhpVersions() ?? array_column(PhpVersion::cases(), 'value'),
            ],
        ]);
    }

    /**
     * Store a newly created web domain.
     */
    public function store(StoreWebDomainRequest $request): RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('domains.index');
        }

        try {
            app(CreateWebDomain::class)->handle($request->user(), $account, $request->validated());
        } catch (ResourceQuotaExceededException $e) {
            throw ValidationException::withMessages(['domain' => $e->getMessage()]);
        } catch (NoWebCapableNodeAvailableException) {
            throw ValidationException::withMessages(['domain' => __('No server can take this right now. Try again later or contact your provider.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Web domain created.')]);

        return to_route('domains.index');
    }

    /**
     * Show the form for editing a web domain.
     */
    public function edit(Request $request, WebDomain $webDomain): Response
    {
        Gate::authorize('update', $webDomain);

        // Reads the identity, never creates it: a GET changes nothing. A web domain from before
        // identities existed has none until its key is saved (updateSshKey creates it) or the
        // next change to the domain; its username is known already, it follows from the account.
        $looked = false;
        $found = null;
        $identity = function () use (&$looked, &$found, $webDomain): ?AccountNodeIdentity {
            if (! $looked) {
                $found = app(EnsuresAccountNodeIdentity::class)->find($webDomain->account, $webDomain->node);
                $looked = true;
            }

            return $found;
        };

        // Every prop is a closure: the page polls 'webDomain' alone while a change is being
        // applied, and that reload must not run the queries of the others.
        return Inertia::render('domains/edit', [
            'webDomain' => fn (): array => $this->present($webDomain->load(['aliases', 'latestProvisioningOperation', 'node'])),
            'redirects' => fn (): array => $webDomain->redirects()->orderBy('id')->get()->map(fn (WebDomainRedirect $redirect): array => [
                'uuid' => $redirect->uuid,
                'source' => $redirect->source,
                'target' => $redirect->target,
                'status' => $redirect->status,
                'prefix' => $redirect->prefix,
            ])->all(),
            'protectedDirs' => fn (): array => $webDomain->protectedDirs()->with('users')->orderBy('id')->get()->map(fn (WebDomainProtectedDir $directory): array => [
                'uuid' => $directory->uuid,
                'path' => $directory->path,
                'realm' => $directory->realm,
                'users' => $directory->users->sortBy('id')->map(fn (WebDomainProtectedDirUser $user): array => ['uuid' => $user->uuid, 'username' => $user->username])->values()->all(),
            ])->all(),
            'sftp' => fn (): array => [
                'identityUuid' => $identity()?->uuid,
                'username' => $identity()->system_username ?? app(EnsuresAccountNodeIdentity::class)->deterministicUsername($webDomain->account),
                'hasSshPublicKey' => $identity()?->ssh_public_key !== null,
            ],
            // The same domain's DNS zone and mail domain in this account, if it has them, so the
            // page can show how the pieces of one domain fit together and link between them.
            'connected' => fn (): array => [
                'dns_zone' => DnsZone::query()->where('account_id', $webDomain->account_id)
                    ->where('domain', WebDomain::normalizeDomain($webDomain->domain))->value('uuid'),
                'mail_domain' => MailDomain::query()->where('account_id', $webDomain->account_id)
                    ->where('domain', WebDomain::normalizeDomain($webDomain->domain))->value('uuid'),
            ],
        ]);
    }

    /**
     * Set or clear the tenant's own SFTP login key for this web domain's node.
     */
    public function updateSshKey(UpdateSshPublicKeyRequest $request, WebDomain $webDomain): RedirectResponse
    {
        // Authorized before the identity is backfilled, so a caller who may not change the key
        // never causes the identity to be created.
        Gate::authorize('update', $webDomain);

        // Creates the identity when a web domain from before identities existed has none; any
        // newer one has it from CreateWebDomain.
        $identity = app(EnsuresAccountNodeIdentity::class)->handle($webDomain->account, $webDomain->node);

        app(UpdateSshPublicKey::class)->handle($request->user(), $identity, $request->validated('ssh_public_key'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('SFTP key updated.')]);

        return to_route('domains.edit', $webDomain);
    }

    /**
     * Update the given web domain.
     */
    public function update(UpdateWebDomainRequest $request, WebDomain $webDomain): RedirectResponse
    {
        app(UpdateWebDomain::class)->handle($request->user(), $webDomain, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Web domain updated.')]);

        return to_route('domains.edit', $webDomain);
    }

    /**
     * Suspend the given web domain.
     */
    public function suspend(Request $request, WebDomain $webDomain): RedirectResponse
    {
        app(SuspendWebDomain::class)->handle($request->user(), $webDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Web domain suspended.')]);

        return back();
    }

    /**
     * Unsuspend the given web domain.
     */
    public function unsuspend(Request $request, WebDomain $webDomain): RedirectResponse
    {
        app(UnsuspendWebDomain::class)->handle($request->user(), $webDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Web domain unsuspended.')]);

        return back();
    }

    /**
     * Delete the given web domain.
     */
    public function destroy(Request $request, WebDomain $webDomain): RedirectResponse
    {
        app(DeleteWebDomain::class)->handle($request->user(), $webDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Web domain deleted.')]);

        return to_route('domains.index');
    }

    /**
     * Shape a web domain for the frontend. Panel pages shape their props inline;
     * App\Http\Resources\Api is the public API's.
     *
     * @return array<string, mixed>
     */
    private function present(WebDomain $webDomain): array
    {
        return [
            'uuid' => $webDomain->uuid,
            'domain' => $webDomain->domain,
            'aliases' => $webDomain->aliases->pluck('alias')->all(),
            'web_template' => $webDomain->web_template,
            'web_server' => $webDomain->web_server->value,
            'php_version' => $webDomain->php_version?->value,
            'php_versions' => $webDomain->node?->availablePhpVersions() ?? array_column(PhpVersion::cases(), 'value'),
            'ssl_mode' => $webDomain->ssl_mode->value,
            'waf_mode' => $webDomain->waf_mode,
            'waf_preset' => $webDomain->waf_preset,
            'hotlink_protection' => $webDomain->hotlink_protection,
            'hotlink_allowed_hosts' => ($webDomain->hotlink_allowed_hosts ?? []),
            'waf_excluded_rules' => ($webDomain->waf_excluded_rules ?? []),
            'certificate_issued_at' => $webDomain->certificate_issued_at?->toIso8601String(),
            'certificate_expires_at' => $webDomain->certificate_expires_at?->toIso8601String(),
            'last_certificate_error' => $webDomain->last_certificate_error,
            ...$webDomain->suspensionProps(),
            ...$this->provisioningProps($webDomain->latestProvisioningOperation),
        ];
    }
}
