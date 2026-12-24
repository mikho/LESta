import { Form, Head } from '@inertiajs/react';
import NodeController from '@/actions/App/Http/Controllers/Nodes/NodeController';
import OperationConfirmationController from '@/actions/App/Http/Controllers/Nodes/OperationConfirmationController';
import { AgentUpgradeSection } from '@/components/agent-upgrade-section';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import {
    AddCapabilityForm,
    CapabilityRow,
} from '@/components/node-capabilities';
import { IssueEnrollmentTokenDialog } from '@/components/node-enrollment-token-dialog';
import {
    InstalledServicesSection,
    InventorySection,
    ServicesSection,
    SshAccessSection,
} from '@/components/node-services';
import { ToolsAddress } from '@/components/node-tools-address';
import { operationLabel } from '@/components/operation-confirmation';
import PasskeyConfirm from '@/components/passkey-confirm';
import { ProvisioningBadge } from '@/components/provisioning-badge';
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
import nodes from '@/routes/nodes';
import type {
    AgentUpgradeHistoryEntry,
    Node,
    NodeAdminGrant,
    NodeProvisioningOperation,
    OrphanedAccountNodeIdentity,
} from '@/types';
import type { ConfirmOperation } from '@/types/ui';

function OperationRow({ operation }: { operation: NodeProvisioningOperation }) {
    return (
        <details className="rounded-lg border p-3">
            <summary className="flex cursor-pointer flex-wrap items-center justify-between gap-2">
                <span className="text-sm">
                    {operation.capability} · {operation.operation}
                </span>
                <ProvisioningBadge status={operation.status} />
            </summary>

            <div className="mt-2 space-y-1 text-xs text-muted-foreground">
                <p>Issued {new Date(operation.issued_at).toLocaleString()}</p>
                {operation.completed_at && (
                    <p>
                        Completed{' '}
                        {new Date(operation.completed_at).toLocaleString()}
                    </p>
                )}
            </div>
        </details>
    );
}

function OrphanedIdentityRow({
    node,
    identity,
}: {
    node: Node;
    identity: OrphanedAccountNodeIdentity;
}) {
    return (
        <tr className="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border">
            <td className="px-4 py-2 font-medium">
                {identity.account_name ?? `Account #${identity.account_id}`}
            </td>
            <td className="px-4 py-2 font-mono text-xs">
                {identity.system_username}
            </td>
            <td className="px-4 py-2">
                <Dialog>
                    <DialogTrigger asChild>
                        <Button
                            variant="destructive"
                            size="sm"
                            data-test={`delete-identity-${identity.uuid}-button`}
                        >
                            Delete
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogTitle>
                            Delete the identity {identity.system_username}?
                        </DialogTitle>
                        <DialogDescription>
                            This account has no remaining cron jobs on this
                            node. Deleting this identity queues removal of its
                            underlying system user on the node.
                        </DialogDescription>

                        <Form
                            {...nodes.identities.destroy.form([node, identity])}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <InputError message={errors.identity} />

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
                                                data-test={`confirm-delete-identity-${identity.uuid}-button`}
                                            >
                                                Delete identity
                                            </button>
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            </td>
        </tr>
    );
}

function AdminGrantRow({ node, grant }: { node: Node; grant: NodeAdminGrant }) {
    return (
        <tr className="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border">
            <td className="px-4 py-2 font-medium">{grant.user_name}</td>
            <td className="px-4 py-2 text-muted-foreground">
                {grant.user_email}
            </td>
            <td className="px-4 py-2">
                <Form
                    {...nodes.adminGrants.destroy.form([node, grant])}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="destructive"
                            size="sm"
                            disabled={processing}
                            asChild
                        >
                            <button type="submit">Revoke</button>
                        </Button>
                    )}
                </Form>
            </td>
        </tr>
    );
}

export default function Edit({
    node,
    canManageAdminGrants,
    can,
    upgradeHistory,
    signerUnreachableSince,
    awaitingConfirmation,
}: {
    node: Node;
    canManageAdminGrants: boolean;
    can: { enroll: boolean; changeHostname: boolean; unsuspend: boolean };
    upgradeHistory: AgentUpgradeHistoryEntry[];
    signerUnreachableSince: string | null;
    awaitingConfirmation: ConfirmOperation[];
}) {
    const capabilities = node.capabilities ?? [];
    const operations = node.recent_operations ?? [];
    const orphanedIdentities = node.orphaned_identities ?? [];
    const adminGrants = node.admin_grants ?? [];

    return (
        <>
            <Head title={`Manage ${node.name}`} />

            <div className="mx-auto w-full max-w-3xl space-y-8 p-4">
                <Heading
                    title="Manage node"
                    description="Update this node's configuration and lifecycle"
                />

                {signerUnreachableSince && (
                    <p
                        role="alert"
                        className="rounded-md bg-red-100 p-3 text-sm text-red-700 dark:bg-red-900/40 dark:text-red-300"
                    >
                        Signer not reachable since{' '}
                        {new Date(signerUnreachableSince).toLocaleString()}. No
                        operation is sent to any node until the operation signer
                        (lesta-signer) answers again.
                    </p>
                )}

                {awaitingConfirmation.length > 0 && (
                    <div className="space-y-3 rounded-md border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/40">
                        <p className="text-sm font-medium">
                            Waiting for a passkey confirmation
                        </p>
                        <p className="text-sm text-muted-foreground">
                            The operation signer signs these only once an
                            administrator confirms them with a passkey it
                            accepts. Unconfirmed ones fail after 30 minutes.
                        </p>
                        {awaitingConfirmation.map((operation) => (
                            <div
                                key={operation.key}
                                className="flex flex-wrap items-center justify-between gap-3"
                            >
                                <span className="font-mono text-sm">
                                    {operationLabel(operation)}
                                    {operation.issued_at && (
                                        <span className="ml-2 text-muted-foreground">
                                            {new Date(
                                                operation.issued_at,
                                            ).toLocaleString()}
                                        </span>
                                    )}
                                </span>
                                <PasskeyConfirm
                                    routes={{
                                        options:
                                            OperationConfirmationController.options(
                                                operation.key,
                                            ),
                                        submit: OperationConfirmationController.store(
                                            operation.key,
                                        ),
                                    }}
                                    label="Confirm"
                                    variant="outline"
                                />
                            </div>
                        ))}
                    </div>
                )}

                <Form
                    {...NodeController.update.form(node)}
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
                                    defaultValue={node.name}
                                />

                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="hostname">Hostname</Label>

                                <Input
                                    id="hostname"
                                    name="hostname"
                                    required
                                    readOnly={!can.changeHostname}
                                    defaultValue={node.hostname}
                                />

                                <p className="text-sm text-muted-foreground">
                                    Webmail and Adminer open at this hostname,
                                    so it needs a web domain on this node with
                                    an issued certificate.
                                </p>

                                <InputError message={errors.hostname} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="mail_hostname">
                                    Mail hostname
                                </Label>

                                <Input
                                    id="mail_hostname"
                                    name="mail_hostname"
                                    placeholder="mail.example.com"
                                    readOnly={!can.changeHostname}
                                    defaultValue={node.mail_hostname ?? ''}
                                />

                                <p className="text-sm text-muted-foreground">
                                    The hostname this node's mail stack was
                                    installed with (--mail-hostname). Leave
                                    empty if this node has no mail service.
                                    Webmail and Adminer do not use it: they open
                                    on the node hostname above.
                                </p>

                                <InputError message={errors.mail_hostname} />
                            </div>

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-node-button"
                                >
                                    Save
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading variant="small" title="Enrollment" />

                    {!node.agent_reachable && (
                        <p
                            className="text-sm font-medium text-red-600 dark:text-red-400"
                            data-test="agent-unreachable-warning"
                        >
                            {node.enrollment_status === 'pending' &&
                                'Agent has not enrolled on this node yet.'}
                            {node.enrollment_status === 'revoked' &&
                                "This node's credential was revoked. Re-run the installer on the node with the new enrollment token above to reconnect it."}
                            {node.enrollment_status === 'enrolled' &&
                                'Agent is not reachable (no heartbeat received recently). Capability statuses shown below may be out of date.'}
                        </p>
                    )}

                    <dl className="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt className="text-muted-foreground">Status</dt>
                            <dd>{node.enrollment_status}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Last seen</dt>
                            <dd>
                                {node.last_seen_at
                                    ? new Date(
                                          node.last_seen_at,
                                      ).toLocaleString()
                                    : 'never'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Protocol version
                            </dt>
                            <dd>{node.protocol_version ?? 'unknown'}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Agent version
                            </dt>
                            <dd>{node.agent_version ?? 'unknown'}</dd>
                        </div>
                    </dl>

                    {can.enroll && <IssueEnrollmentTokenDialog node={node} />}
                </div>

                <ToolsAddress node={node} />

                <ServicesSection node={node} />

                <InventorySection node={node} />

                <SshAccessSection node={node} />

                <InstalledServicesSection node={node} />

                <div className="space-y-4 rounded-lg border p-4">
                    <div className="flex items-center justify-between gap-4">
                        <Heading variant="small" title="Capabilities" />
                    </div>

                    <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Capability
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {capabilities.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={3}
                                            className="px-4 py-6 text-center text-muted-foreground"
                                        >
                                            No capabilities yet.
                                        </td>
                                    </tr>
                                )}

                                {capabilities.map((capability) => (
                                    <CapabilityRow
                                        key={capability.id}
                                        node={node}
                                        capability={capability}
                                    />
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <AddCapabilityForm node={node} />
                </div>

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading
                        variant="small"
                        title="Recent provisioning operations"
                        description="The most recent operations dispatched to this node"
                    />

                    {operations.length > 0 ? (
                        <div className="space-y-2">
                            {operations.map((operation, index) => (
                                <OperationRow
                                    key={`${operation.capability}-${operation.issued_at}-${index}`}
                                    operation={operation}
                                />
                            ))}
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No provisioning operations yet.
                        </p>
                    )}
                </div>

                {canManageAdminGrants && (
                    <div className="space-y-4 rounded-lg border p-4">
                        <Heading
                            variant="small"
                            title="Node admins"
                            description="Users delegated full admin of this one node (infrastructure only -- never a tenant's own web/mail/database resources hosted here), without a platform-wide admin role."
                        />

                        <Form
                            {...nodes.adminGrants.store.form(node)}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="flex items-start gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="flex-1 space-y-1">
                                        <Label htmlFor="email">
                                            User email
                                        </Label>
                                        <Input
                                            id="email"
                                            name="email"
                                            type="email"
                                            required
                                        />
                                        <InputError message={errors.email} />
                                    </div>

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="mt-6"
                                    >
                                        Grant access
                                    </Button>
                                </>
                            )}
                        </Form>

                        <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                    <tr>
                                        <th className="px-4 py-2 font-medium">
                                            Name
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Email
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {adminGrants.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="px-4 py-6 text-center text-muted-foreground"
                                            >
                                                No delegated node admins.
                                            </td>
                                        </tr>
                                    )}

                                    {adminGrants.map((grant) => (
                                        <AdminGrantRow
                                            key={grant.uuid}
                                            node={node}
                                            grant={grant}
                                        />
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading
                        variant="small"
                        title="Orphaned account identities"
                        description="Accounts with no remaining cron jobs on this node, but whose dedicated system user has not been removed"
                    />

                    <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Account
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        System user
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {orphanedIdentities.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={3}
                                            className="px-4 py-6 text-center text-muted-foreground"
                                        >
                                            No orphaned identities.
                                        </td>
                                    </tr>
                                )}

                                {orphanedIdentities.map((identity) => (
                                    <OrphanedIdentityRow
                                        key={identity.uuid}
                                        node={node}
                                        identity={identity}
                                    />
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading
                        variant="small"
                        title={
                            node.suspended_at
                                ? 'Unsuspend node'
                                : 'Suspend node'
                        }
                        description={
                            node.suspended_at
                                ? 'Resume this node and its non-manually-suspended capabilities.'
                                : 'Stop this node and cascade-suspend its active capabilities until it is unsuspended.'
                        }
                    />

                    {node.suspended_at && !can.unsuspend ? (
                        <p className="text-sm text-muted-foreground">
                            Only the provider can unsuspend this node.
                        </p>
                    ) : node.suspended_at ? (
                        <Form
                            {...NodeController.unsuspend.form(node)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    disabled={processing}
                                    data-test="toggle-suspend-node-button"
                                >
                                    Unsuspend
                                </Button>
                            )}
                        </Form>
                    ) : (
                        <ConfirmActionDialog
                            form={NodeController.suspend.form(node)}
                            title={`Suspend ${node.name}?`}
                            description="Its capabilities are suspended with it: nothing is provisioned on this node until it is unsuspended."
                            confirmLabel="Suspend node"
                            confirmTestId="confirm-suspend-node-button"
                            destructive
                            trigger={
                                <Button
                                    variant="outline"
                                    data-test="toggle-suspend-node-button"
                                >
                                    Suspend
                                </Button>
                            }
                        />
                    )}
                </div>

                <AgentUpgradeSection
                    node={node}
                    upgradeHistory={upgradeHistory}
                />

                <div className="space-y-4 rounded-lg border p-4">
                    <Heading
                        variant="small"
                        title={
                            node.backups_scheduled
                                ? 'Scheduled backups: on'
                                : 'Scheduled backups: off'
                        }
                        description="When on, a new backup is dispatched for this node every day. Requires an active backup.encrypted-artifacts.v1 capability."
                    />

                    <Form
                        {...(node.backups_scheduled
                            ? NodeController.disableScheduledBackups.form(node)
                            : NodeController.enableScheduledBackups.form(node))}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                variant={
                                    node.backups_scheduled
                                        ? 'outline'
                                        : 'default'
                                }
                                disabled={processing}
                                data-test="toggle-scheduled-backups-button"
                            >
                                {node.backups_scheduled
                                    ? 'Turn off'
                                    : 'Turn on'}
                            </Button>
                        )}
                    </Form>
                </div>

                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title="Delete node"
                        description="Delete this node"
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
                                    data-test="delete-node-button"
                                >
                                    Delete node
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogTitle>
                                    Are you sure you want to delete {node.name}?
                                </DialogTitle>
                                <DialogDescription>
                                    A node with dependent resources (domains,
                                    DNS zones, databases, cron jobs, or
                                    provisioning history) cannot be deleted.
                                </DialogDescription>

                                <Form
                                    {...NodeController.destroy.form(node)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <InputError message={errors.node} />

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
                                                        data-test="confirm-delete-node-button"
                                                    >
                                                        Delete node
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
            </div>
        </>
    );
}

Edit.layout = {
    breadcrumbs: [
        {
            title: 'Nodes',
            href: nodes.index(),
        },
    ],
};
