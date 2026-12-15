import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AccountController from '@/actions/App/Http/Controllers/Accounts/AccountController';
import InvitationController from '@/actions/App/Http/Controllers/Memberships/InvitationController';
import MembershipController from '@/actions/App/Http/Controllers/Memberships/MembershipController';
import ImpersonationController from '@/actions/App/Http/Controllers/Support/ImpersonationController';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import accounts from '@/routes/accounts';
import usage from '@/routes/usage';
import type {
    Account,
    AccountInvitation,
    AccountMembership,
    AccountPackage,
} from '@/types';

/**
 * A real session swap (App\Actions\Support\StartImpersonation), not the read-only support view
 * that opening this page under ViewAccountAsSupport already produces -- so it always asks for a
 * reason, mirroring the delete-account dialog's own confirm-with-context pattern.
 */
function ImpersonateMemberDialog({
    membership,
}: {
    membership: AccountMembership;
}) {
    const { auth } = usePage().props;

    if (membership.user_id === auth.user.id) {
        return null;
    }

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-test="impersonate-member-button"
                >
                    Impersonate
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>
                    Impersonate {membership.user_name ?? membership.user_email}?
                </DialogTitle>
                <DialogDescription>
                    You will be signed in as this user until you return to your
                    own account. This is recorded in the audit log.
                </DialogDescription>

                <Form
                    {...ImpersonationController.store.form(membership)}
                    options={{ preserveScroll: true }}
                    className="grid gap-4"
                    // The sidebar prefetches pages while still the admin; those cached copies carry
                    // the admin's menu and no impersonation banner, so drop them on the identity swap.
                    onSuccess={() => router.flushAll()}
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="reason">Reason</Label>
                                <Textarea
                                    id="reason"
                                    name="reason"
                                    required
                                    maxLength={500}
                                    rows={5}
                                    className="min-h-32"
                                />
                                <InputError message={errors.reason} />
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    data-test="confirm-impersonate-button"
                                >
                                    Impersonate
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

type ResellerCandidate = { public_id: string; name: string };

/**
 * A raw-text input for reseller_account_public_id, augmented with a native
 * <datalist> of name-matching eligible candidates fetched from
 * AccountController::resellerCandidates as the operator types. Submits
 * whatever text is in the box either way -- picking a suggestion just fills
 * the box with that account's own public_id, matching the backend's
 * existing exists:accounts,public_id validation exactly; no new wire
 * contract. No combobox/command component exists anywhere in this app yet,
 * so a native datalist is the zero-new-dependency choice here rather than
 * introducing one for a single input.
 */
function ResellerAccountInput({ account }: { account: Account }) {
    const [query, setQuery] = useState('');
    const [candidates, setCandidates] = useState<ResellerCandidate[]>([]);

    // Rendered options are derived from both query and candidates below, so
    // a blank query simply renders no options -- no need to clear
    // candidates state itself just because the box emptied out.
    useEffect(() => {
        if (query.trim() === '') {
            return;
        }

        const controller = new AbortController();

        const timeout = setTimeout(() => {
            fetch(
                AccountController.resellerCandidates.url(account) +
                    `?q=${encodeURIComponent(query)}`,
                {
                    signal: controller.signal,
                    headers: { Accept: 'application/json' },
                },
            )
                .then((response) => response.json())
                .then((data: { candidates: ResellerCandidate[] }) =>
                    setCandidates(data.candidates),
                )
                .catch(() => {});
        }, 300);

        return () => {
            clearTimeout(timeout);
            controller.abort();
        };
    }, [query, account]);

    return (
        <>
            <Input
                id="reseller_account_public_id"
                name="reseller_account_public_id"
                list="reseller-account-candidates"
                autoComplete="off"
                required
                onChange={(e) => setQuery(e.target.value)}
            />
            <datalist id="reseller-account-candidates">
                {query.trim() !== '' &&
                    candidates.map((candidate) => (
                        <option
                            key={candidate.public_id}
                            value={candidate.public_id}
                        >
                            {candidate.name}
                        </option>
                    ))}
            </datalist>
        </>
    );
}

export default function Show({
    account,
    packages,
    canChangePackage,
    canManageReseller,
    canUpdateAccount,
    canSuspendAccount,
    canUnsuspendAccount,
    canDeleteAccount,
    canInviteMembers,
    invitations,
    canRemoveMembers,
    canImpersonate,
}: {
    account: Account;
    packages: AccountPackage[];
    canChangePackage: boolean;
    canManageReseller: boolean;
    canUpdateAccount: boolean;
    canSuspendAccount: boolean;
    canUnsuspendAccount: boolean;
    canDeleteAccount: boolean;
    canInviteMembers: boolean;
    invitations: AccountInvitation[];
    canRemoveMembers: boolean;
    canImpersonate: boolean;
}) {
    const { auth } = usePage().props;
    const ownMembership = account.memberships?.find(
        (membership) => membership.user_id === auth.user.id,
    );

    return (
        <>
            <Head title={account.name} />

            <div className="mx-auto w-full max-w-2xl space-y-6 p-4">
                <Heading
                    title={account.name}
                    description="View and manage this account"
                />

                {canUpdateAccount ? (
                    <Form
                        {...AccountController.update.form(account)}
                        options={{ preserveScroll: true }}
                        className="space-y-6"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>

                                    <Input
                                        id="name"
                                        name="name"
                                        required
                                        defaultValue={account.name}
                                    />

                                    <InputError message={errors.name} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="contact_email">
                                        Contact email
                                    </Label>

                                    <Input
                                        id="contact_email"
                                        name="contact_email"
                                        type="email"
                                        defaultValue={
                                            account.contact_email ?? ''
                                        }
                                    />

                                    <InputError
                                        message={errors.contact_email}
                                    />
                                </div>

                                {canChangePackage ? (
                                    <div className="grid gap-2">
                                        <Label htmlFor="package_id">
                                            Package
                                        </Label>

                                        <Select
                                            name="package_id"
                                            defaultValue={String(
                                                account.package_id,
                                            )}
                                        >
                                            <SelectTrigger id="package_id">
                                                <SelectValue placeholder="Select a package" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {packages.map((pkg) => (
                                                    <SelectItem
                                                        key={pkg.id}
                                                        value={String(pkg.id)}
                                                    >
                                                        {pkg.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>

                                        <InputError
                                            message={errors.package_id}
                                        />
                                    </div>
                                ) : (
                                    <div className="grid gap-1 text-sm">
                                        <span className="font-medium">
                                            Package
                                        </span>
                                        <span>
                                            {account.package_name ?? '—'}
                                        </span>
                                        <span className="text-muted-foreground">
                                            Your provider sets the package.
                                        </span>
                                    </div>
                                )}

                                <div className="flex items-center gap-4">
                                    <Button
                                        disabled={processing}
                                        data-test="update-account-button"
                                    >
                                        Save
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                ) : (
                    <dl className="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt className="text-muted-foreground">Name</dt>
                            <dd>{account.name}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Contact email
                            </dt>
                            <dd>{account.contact_email ?? '—'}</dd>
                        </div>
                    </dl>
                )}

                <div className="space-y-4 rounded-lg border p-4">
                    <div className="flex items-center justify-between gap-4">
                        <Heading variant="small" title="Resources" />

                        <Link
                            href={usage.index.url({
                                query: { account: account.public_id },
                            })}
                            className="text-sm underline"
                        >
                            View usage
                        </Link>
                    </div>

                    <dl className="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt className="text-muted-foreground">
                                Web domains
                            </dt>
                            <dd>{account.web_domains_count ?? 0}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Mail domains
                            </dt>
                            <dd>{account.mail_domains_count ?? 0}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Databases</dt>
                            <dd>{account.tenant_databases_count ?? 0}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Cron jobs</dt>
                            <dd>{account.cron_jobs_count ?? 0}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Created</dt>
                            <dd>
                                {account.created_at
                                    ? new Date(
                                          account.created_at,
                                      ).toLocaleDateString()
                                    : 'unknown'}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading
                        variant="small"
                        title="Members"
                        description="Users with a membership on this account"
                    />

                    <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        User
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Email
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Role
                                    </th>
                                    {(canRemoveMembers || canImpersonate) && (
                                        <th className="px-4 py-2 font-medium">
                                            Actions
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {(!account.memberships ||
                                    account.memberships.length === 0) && (
                                    <tr>
                                        <td
                                            colSpan={
                                                canRemoveMembers ||
                                                canImpersonate
                                                    ? 4
                                                    : 3
                                            }
                                            className="px-4 py-6 text-center text-muted-foreground"
                                        >
                                            No members yet.
                                        </td>
                                    </tr>
                                )}

                                {account.memberships?.map((membership) => (
                                    <tr
                                        key={membership.id}
                                        className="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border"
                                    >
                                        <td className="px-4 py-2 font-medium">
                                            {membership.user_name ?? '—'}
                                        </td>
                                        <td className="px-4 py-2 text-muted-foreground">
                                            {membership.user_email ?? '—'}
                                        </td>
                                        <td className="px-4 py-2 text-muted-foreground">
                                            {membership.role_name}
                                        </td>
                                        {(canRemoveMembers ||
                                            canImpersonate) && (
                                            <td className="px-4 py-2">
                                                <div className="flex items-center gap-2">
                                                    {canImpersonate && (
                                                        <ImpersonateMemberDialog
                                                            membership={
                                                                membership
                                                            }
                                                        />
                                                    )}

                                                    {canRemoveMembers && (
                                                        <Form
                                                            {...MembershipController.destroy.form(
                                                                [
                                                                    account,
                                                                    membership,
                                                                ],
                                                            )}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                        >
                                                            {({
                                                                processing,
                                                            }) => (
                                                                <Button
                                                                    type="submit"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                    data-test="remove-member-button"
                                                                >
                                                                    Remove
                                                                </Button>
                                                            )}
                                                        </Form>
                                                    )}
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {ownMembership && (
                        <ConfirmActionDialog
                            form={MembershipController.destroy.form([
                                account,
                                ownMembership,
                            ])}
                            title={`Leave ${account.name}?`}
                            description="You lose access to this account and everything in it. An owner can invite you again."
                            confirmLabel="Leave account"
                            confirmTestId="confirm-leave-account-button"
                            destructive
                            trigger={
                                <Button
                                    variant="outline"
                                    size="sm"
                                    data-test="leave-account-button"
                                >
                                    Leave this account
                                </Button>
                            }
                        />
                    )}

                    {invitations.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-sm font-medium">
                                Invitations not accepted yet
                            </p>
                            <ul className="divide-y rounded-xl border border-sidebar-border/70 text-sm dark:border-sidebar-border">
                                {invitations.map((invitation) => (
                                    <li
                                        key={invitation.id}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-2"
                                    >
                                        <span>
                                            {invitation.name}{' '}
                                            <span className="text-muted-foreground">
                                                {invitation.email},{' '}
                                                {invitation.role_name}, valid
                                                until{' '}
                                                {new Date(
                                                    invitation.expires_at,
                                                ).toLocaleDateString()}
                                            </span>
                                        </span>
                                        <Form
                                            {...InvitationController.destroy.form(
                                                [account, invitation],
                                            )}
                                            options={{ preserveScroll: true }}
                                        >
                                            {({ processing }) => (
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={processing}
                                                    data-test="withdraw-invitation-button"
                                                >
                                                    Withdraw
                                                </Button>
                                            )}
                                        </Form>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {canInviteMembers && (
                        <Form
                            {...MembershipController.store.form(account)}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="member_name">
                                            Name
                                        </Label>
                                        <Input
                                            id="member_name"
                                            name="name"
                                            required
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="member_email">
                                            Email
                                        </Label>
                                        <Input
                                            id="member_email"
                                            name="email"
                                            type="email"
                                            required
                                        />
                                        <InputError message={errors.email} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="member_role">
                                            Role
                                        </Label>
                                        <Select
                                            name="role"
                                            defaultValue="member"
                                        >
                                            <SelectTrigger id="member_role">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="member">
                                                    Member
                                                </SelectItem>
                                                <SelectItem value="owner">
                                                    Owner
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                        <InputError message={errors.role} />
                                    </div>

                                    <Button
                                        disabled={processing}
                                        data-test="invite-member-button"
                                    >
                                        Invite
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </div>

                {account.managed_accounts &&
                    account.managed_accounts.length > 0 && (
                        <div className="space-y-4 rounded-lg border p-4">
                            <Heading
                                variant="small"
                                title="Managed accounts"
                                description="Accounts this account resells and manages"
                            />

                            <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                        <tr>
                                            <th className="px-4 py-2 font-medium">
                                                Name
                                            </th>
                                            <th className="px-4 py-2 font-medium">
                                                Contact email
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {account.managed_accounts.map(
                                            (managed) => (
                                                <tr
                                                    key={managed.public_id}
                                                    className="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border"
                                                >
                                                    <td className="px-4 py-2 font-medium">
                                                        <Link
                                                            href={accounts.show(
                                                                managed,
                                                            )}
                                                            className="underline"
                                                        >
                                                            {managed.name}
                                                        </Link>
                                                    </td>
                                                    <td className="px-4 py-2 text-muted-foreground">
                                                        {managed.contact_email ??
                                                            '—'}
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                {canManageReseller && (
                    <div className="space-y-4 rounded-lg border p-4">
                        <Heading
                            variant="small"
                            title="Reseller"
                            description="The reseller account, if any, that manages this account"
                        />

                        {account.reseller_account_public_id ? (
                            <div className="flex items-center justify-between gap-4">
                                <p className="text-sm">
                                    Managed by{' '}
                                    <span className="font-medium">
                                        {account.reseller_account_name}
                                    </span>
                                </p>

                                <Form
                                    {...AccountController.unassignReseller.form(
                                        account,
                                    )}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            disabled={processing}
                                        >
                                            Unassign
                                        </Button>
                                    )}
                                </Form>
                            </div>
                        ) : (
                            <Form
                                {...AccountController.assignReseller.form(
                                    account,
                                )}
                                options={{ preserveScroll: true }}
                                className="flex items-end gap-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <div className="grid flex-1 gap-2">
                                            <Label htmlFor="reseller_account_public_id">
                                                Reseller account
                                            </Label>

                                            <ResellerAccountInput
                                                account={account}
                                            />

                                            <InputError
                                                message={
                                                    errors.reseller_account_public_id
                                                }
                                            />
                                        </div>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Assign
                                        </Button>
                                    </>
                                )}
                            </Form>
                        )}
                    </div>
                )}

                {(account.suspended_at
                    ? canUnsuspendAccount
                    : canSuspendAccount) && (
                    <div className="space-y-4 rounded-lg border p-4">
                        <Heading
                            variant="small"
                            title={
                                account.suspended_at
                                    ? 'Unsuspend account'
                                    : 'Suspend account'
                            }
                            description={
                                account.suspended_at
                                    ? 'Resume this account and its non-manually-suspended resources.'
                                    : 'Stop this account and cascade-suspend its web, mail, database, and cron resources until it is unsuspended.'
                            }
                        />

                        {account.suspended_at ? (
                            <Form
                                {...AccountController.unsuspend.form(account)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        disabled={processing}
                                        data-test="toggle-suspend-account-button"
                                    >
                                        Unsuspend
                                    </Button>
                                )}
                            </Form>
                        ) : (
                            <ConfirmActionDialog
                                form={AccountController.suspend.form(account)}
                                title={`Suspend ${account.name}?`}
                                description="Its sites, mail, databases and cron jobs stop until the account is unsuspended."
                                confirmLabel="Suspend account"
                                confirmTestId="confirm-suspend-account-button"
                                destructive
                                trigger={
                                    <Button
                                        variant="outline"
                                        data-test="toggle-suspend-account-button"
                                    >
                                        Suspend
                                    </Button>
                                }
                            />
                        )}
                    </div>
                )}

                {canDeleteAccount && (
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title="Delete account"
                            description="Delete this account"
                        />
                        <div className="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10">
                            <div className="relative space-y-0.5 text-red-600 dark:text-red-100">
                                <p className="font-medium">Warning</p>
                                <p className="text-sm">
                                    Please proceed with caution, this cannot be
                                    undone.
                                </p>
                            </div>

                            <Dialog>
                                <DialogTrigger asChild>
                                    <Button
                                        variant="destructive"
                                        data-test="delete-account-button"
                                    >
                                        Delete account
                                    </Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <DialogTitle>
                                        Are you sure you want to delete{' '}
                                        {account.name}?
                                    </DialogTitle>
                                    <DialogDescription>
                                        This deletes the account and every
                                        website, mail domain, database and cron
                                        job it owns.
                                    </DialogDescription>

                                    <Form
                                        {...AccountController.destroy.form(
                                            account,
                                        )}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="confirm_name">
                                                        Type the account name,{' '}
                                                        {account.name}
                                                    </Label>
                                                    <Input
                                                        id="confirm_name"
                                                        name="confirm_name"
                                                        autoComplete="off"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.confirm_name
                                                        }
                                                    />
                                                </div>

                                                <div className="my-4 grid gap-2">
                                                    <Label htmlFor="delete_password">
                                                        Your password
                                                    </Label>
                                                    <PasswordInput
                                                        id="delete_password"
                                                        name="password"
                                                        autoComplete="current-password"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.password
                                                        }
                                                    />
                                                </div>

                                                <InputError
                                                    message={errors.account}
                                                />

                                                <DialogFooter className="gap-2">
                                                    <DialogClose asChild>
                                                        <Button variant="secondary">
                                                            Cancel
                                                        </Button>
                                                    </DialogClose>

                                                    <Button
                                                        variant="destructive"
                                                        disabled={processing}
                                                        asChild
                                                    >
                                                        <button
                                                            type="submit"
                                                            data-test="confirm-delete-account-button"
                                                        >
                                                            Delete account
                                                        </button>
                                                    </Button>
                                                </DialogFooter>
                                            </>
                                        )}
                                    </Form>
                                </DialogContent>
                            </Dialog>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

Show.layout = {
    breadcrumbs: [
        {
            title: 'Accounts',
            href: accounts.index(),
        },
    ],
};
