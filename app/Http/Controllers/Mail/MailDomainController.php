<?php

namespace App\Http\Controllers\Mail;

use App\Actions\Mail\CreateMailDomain;
use App\Actions\Mail\DeleteMailDomain;
use App\Actions\Mail\SuspendMailDomain;
use App\Actions\Mail\UnsuspendMailDomain;
use App\Actions\Mail\UpdateMailDomain;
use App\Actions\Mail\VerifyMailDomain;
use App\Concerns\ListsCustomerResources;
use App\Concerns\PresentsProvisioningStatus;
use App\Concerns\ResolvesCurrentAccount;
use App\Enums\NodeCapabilityType;
use App\Exceptions\NoMailCapableNodeAvailableException;
use App\Exceptions\ResourceQuotaExceededException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mail\StoreMailDomainRequest;
use App\Http\Requests\Mail\UpdateMailDomainRequest;
use App\Models\MailAccount;
use App\Models\MailDomain;
use App\Models\Node;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MailDomainController extends Controller
{
    use ListsCustomerResources;
    use PresentsProvisioningStatus;
    use ResolvesCurrentAccount;

    /**
     * Show the account's mail domain list.
     */
    public function index(Request $request): Response
    {
        if ($request->user()->can('viewAnyAcrossAccounts', MailDomain::class)) {
            return Inertia::render('mail/index', [
                'mailDomains' => null,
                'search' => '',
                'customers' => $this->customerListing(
                    $request,
                    MailDomain::query()->withCount('accounts')->with(['latestProvisioningOperation', 'node.capabilities']),
                    fn (MailDomain $item): array => $this->presentForIndex($item),
                    'domain',
                    ['domain' => 'mail_domains.domain', 'mailboxes' => 'accounts_count'],
                    fn (Builder $w) => $w->orWhere('mail_domains.antivirus_enabled', false)->orWhere('mail_domains.antispam_enabled', false),
                ),
            ]);
        }

        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return Inertia::render('mail/index', ['mailDomains' => null, 'search' => '']);
        }

        Gate::authorize('viewAny', [MailDomain::class, $account]);

        $search = trim((string) $request->string('search'));

        $mailDomains = $account->mailDomains()
            ->withCount('accounts')
            ->with(['latestProvisioningOperation', 'node.capabilities'])
            ->when($search !== '', fn ($query) => $query->where('domain', 'like', '%'.$search.'%'))
            ->orderBy('domain')
            ->paginate(15)
            ->withQueryString();

        $mailDomains->through(fn (MailDomain $mailDomain): array => $this->presentForIndex($mailDomain));

        return Inertia::render('mail/index', [
            'mailDomains' => $mailDomains,
            'search' => $search,
        ]);
    }

    /**
     * Show the form for creating a new mail domain. No account -> nothing sensible to render;
     * back to the index, which shows the same real "no hosting account" notice.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('mail.index');
        }

        Gate::authorize('create', [MailDomain::class, $account]);

        $node = Node::firstWithActiveCapability(NodeCapabilityType::MailSmtpImap);

        return Inertia::render('mail/create', [
            'antivirusAvailable' => $node?->hasCapability(NodeCapabilityType::MailAntivirus) ?? false,
            'antispamAvailable' => $node?->hasCapability(NodeCapabilityType::MailAntispam) ?? false,
        ]);
    }

    /**
     * Store a newly created mail domain.
     */
    public function store(StoreMailDomainRequest $request): RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('mail.index');
        }

        try {
            app(CreateMailDomain::class)->handle($request->user(), $account, $request->validated());
        } catch (ResourceQuotaExceededException $e) {
            throw ValidationException::withMessages(['domain' => $e->getMessage()]);
        } catch (NoMailCapableNodeAvailableException) {
            throw ValidationException::withMessages(['domain' => __('No server can take this right now. Try again later or contact your provider.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail domain created.')]);

        return to_route('mail.index');
    }

    /**
     * Show the form for editing a mail domain.
     */
    public function edit(Request $request, MailDomain $mailDomain): Response
    {
        Gate::authorize('update', $mailDomain);

        $mailDomain->load(['accounts', 'latestProvisioningOperation', 'node.capabilities']);

        return Inertia::render('mail/edit', [
            'mailDomain' => $this->presentForEdit($mailDomain),
            'webmailAvailable' => $mailDomain->node->hasWebmailAvailable(),
        ]);
    }

    /**
     * Update the given mail domain.
     */
    public function update(UpdateMailDomainRequest $request, MailDomain $mailDomain): RedirectResponse
    {
        app(UpdateMailDomain::class)->handle($request->user(), $mailDomain, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail domain updated.')]);

        return to_route('mail.edit', $mailDomain);
    }

    /**
     * Look for the domain's proof-of-control TXT record now, without waiting for the scheduler.
     */
    public function verify(Request $request, MailDomain $mailDomain): RedirectResponse
    {
        Gate::authorize('update', $mailDomain);

        $verified = app(VerifyMailDomain::class)->check($mailDomain);

        Inertia::flash('toast', $verified
            ? ['type' => 'success', 'message' => __('Domain verified. Mail is being switched on.')]
            : ['type' => 'error', 'message' => __('The TXT record was not found yet. A new record can take a while to show.')]);

        return back();
    }

    /**
     * Suspend the given mail domain.
     */
    public function suspend(Request $request, MailDomain $mailDomain): RedirectResponse
    {
        app(SuspendMailDomain::class)->handle($request->user(), $mailDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail domain suspended.')]);

        return back();
    }

    /**
     * Unsuspend the given mail domain.
     */
    public function unsuspend(Request $request, MailDomain $mailDomain): RedirectResponse
    {
        app(UnsuspendMailDomain::class)->handle($request->user(), $mailDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail domain unsuspended.')]);

        return back();
    }

    /**
     * Delete the given mail domain.
     */
    public function destroy(Request $request, MailDomain $mailDomain): RedirectResponse
    {
        app(DeleteMailDomain::class)->handle($request->user(), $mailDomain);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mail domain deleted.')]);

        return to_route('mail.index');
    }

    /**
     * Shape a mail domain for the index listing. Panel pages shape their props inline;
     * App\Http\Resources\Api is the public API's.
     *
     * @return array<string, mixed>
     */
    private function presentForIndex(MailDomain $mailDomain): array
    {
        return [
            'uuid' => $mailDomain->uuid,
            'domain' => $mailDomain->domain,
            'antivirus_enabled' => $mailDomain->antivirus_enabled,
            'antispam_enabled' => $mailDomain->antispam_enabled,
            'antivirus_available' => $mailDomain->scannerAvailable(NodeCapabilityType::MailAntivirus),
            'antispam_available' => $mailDomain->scannerAvailable(NodeCapabilityType::MailAntispam),
            'dkim_enabled' => $mailDomain->dkim_enabled,
            'verified' => $mailDomain->isVerified(),
            ...$mailDomain->suspensionProps(),
            ...$this->provisioningProps($mailDomain->latestProvisioningOperation),
            'accounts_count' => $mailDomain->accounts_count,
        ];
    }

    /**
     * Shape a mail domain, with its accounts, for the edit page.
     *
     * @return array<string, mixed>
     */
    private function presentForEdit(MailDomain $mailDomain): array
    {
        return [
            'uuid' => $mailDomain->uuid,
            'domain' => $mailDomain->domain,
            'antivirus_enabled' => $mailDomain->antivirus_enabled,
            'antispam_enabled' => $mailDomain->antispam_enabled,
            'antivirus_available' => $mailDomain->scannerAvailable(NodeCapabilityType::MailAntivirus),
            'antispam_available' => $mailDomain->scannerAvailable(NodeCapabilityType::MailAntispam),
            'dkim_enabled' => $mailDomain->dkim_enabled,
            'dkim_selector' => $mailDomain->dkim_selector,
            'dkim_selector_activated_at' => $mailDomain->dkim_selector_activated_at?->toIso8601String(),
            'catchall_email' => $mailDomain->catchall_email,
            'verified' => $mailDomain->isVerified(),
            'verification_record' => $mailDomain->isVerified() ? null : ['name' => $mailDomain->verificationRecordName(), 'value' => $mailDomain->verificationRecordValue()],
            ...$mailDomain->suspensionProps(),
            ...$this->provisioningProps($mailDomain->latestProvisioningOperation),
            'accounts' => $mailDomain->accounts->map(fn (MailAccount $account): array => $this->presentAccount($account))->all(),
        ];
    }

    /**
     * Shape a mail account for the frontend. Never includes the password: MailAccount::password
     * is only ever handed back once, from store()/rotatePassword(), via a dedicated flash key.
     *
     * @return array<string, mixed>
     */
    private function presentAccount(MailAccount $account): array
    {
        return [
            'uuid' => $account->uuid,
            'local_part' => $account->local_part,
            'quota_mb' => $account->quota_mb,
            'forward_to' => $account->forward_to,
            'forward_only' => $account->forward_only,
            'autoreply_enabled' => $account->autoreply_enabled,
            'autoreply_message' => $account->autoreply_message,
            'spam_sensitivity' => $account->spam_sensitivity,
            'spam_allow' => $account->spam_allow ?? [],
            'spam_block' => $account->spam_block ?? [],
            ...$account->suspensionProps(),
        ];
    }
}
