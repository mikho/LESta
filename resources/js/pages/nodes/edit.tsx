import { Form, Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import NodeCapabilityController from '@/actions/App/Http/Controllers/Nodes/NodeCapabilityController';
import NodeController from '@/actions/App/Http/Controllers/Nodes/NodeController';
import NodeServiceController from '@/actions/App/Http/Controllers/Nodes/NodeServiceController';
import OperationConfirmationController from '@/actions/App/Http/Controllers/Nodes/OperationConfirmationController';
import { AgentUpgradeSection } from '@/components/agent-upgrade-section';
import {
    ConfirmActionDialog,
    useConfirm,
} from '@/components/confirm-action-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { NodeDisks } from '@/components/node-disks';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import customerResources from '@/routes/customer-resources';
import nodes from '@/routes/nodes';
import type {
    AgentUpgradeHistoryEntry,
    Node,
    NodeAdminGrant,
    NodeCapability,
    NodeProvisioningOperation,
    OrphanedAccountNodeIdentity,
} from '@/types';
import type { ConfirmOperation } from '@/types/ui';

const capabilityOptions = [
    'web.nginx.v1',
    'dns.bind9.v1',
    'web.apache.v1',
    'web.php-fpm.v1',
    'tls.acme.v1',
    'database.tenant.v1',
    'scheduler.account-cron.v1',
    'mail.smtp-imap.v1',
    'backup.encrypted-artifacts.v1',
    'metrics.usage.v1',
    'files.manager.v1',
    'tools.adminer.v1',
    'mail.webmail.v1',
    'mail.antivirus.v1',
    'mail.antispam.v1',
] as const;

const capabilityDisplayStatusBadgeClasses: Record<string, string> = {
    not_installed:
        'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300',
    running:
        'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
    stopped:
        'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
    suspended: 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
    unknown:
        'bg-neutral-100 text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400',
};

const capabilityDisplayStatusLabels: Record<string, string> = {
    not_installed: 'Not installed',
    running: 'Running',
    stopped: 'Stopped',
    suspended: 'Suspended',
    unknown: 'Unknown',
};

const manualCapabilityStatusOptions: {
    value: 'stopped' | 'not_installed';
    label: string;
}[] = [
    { value: 'stopped', label: 'Mark as stopped' },
    { value: 'not_installed', label: 'Reset to not installed' },
];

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

function IssueEnrollmentTokenDialog({ node }: { node: Node }) {
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [token, setToken] = useState<string | null>(null);

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const issuedToken = flash?.enrollmentToken as string | undefined;

            if (issuedToken) {
                setToken(issuedToken);
            }
        });
    }, []);

    return (
        <>
            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogTrigger asChild>
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="issue-enrollment-token-button"
                    >
                        {node.enrollment_status === 'enrolled'
                            ? 'Rotate credential'
                            : 'Issue enrollment token'}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>
                        {node.enrollment_status === 'enrolled'
                            ? `Rotate ${node.name}'s credential?`
                            : 'Issue a new enrollment token?'}
                    </DialogTitle>
                    <DialogDescription>
                        {node.enrollment_status === 'enrolled' ? (
                            <>
                                {node.name} will stop authenticating immediately
                                and will not be able to heartbeat or report
                                anything back until you re-run the installer on
                                the node with the new token below. Use this if
                                you suspect its current credential has been
                                exposed.
                            </>
                        ) : (
                            <>
                                Any previously issued, unused token for{' '}
                                {node.name} will be invalidated. The new token
                                is shown once and cannot be recovered
                                afterwards.
                            </>
                        )}
                    </DialogDescription>

                    <Form
                        {...NodeController.issueEnrollmentToken.form(node)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setConfirmOpen(false)}
                    >
                        {({ processing }) => (
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>

                                <Button disabled={processing} asChild>
                                    <button
                                        type="submit"
                                        data-test="confirm-issue-enrollment-token-button"
                                    >
                                        {node.enrollment_status === 'enrolled'
                                            ? 'Rotate credential'
                                            : 'Issue token'}
                                    </button>
                                </Button>
                            </DialogFooter>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={token !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setToken(null);
                    }
                }}
            >
                <DialogContent data-test="enrollment-token-dialog">
                    <DialogTitle>Enrollment token</DialogTitle>
                    <DialogDescription>
                        Copy this token now; it will not be shown again.
                    </DialogDescription>

                    <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs break-all whitespace-pre-wrap">
                        {token}
                    </pre>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button data-test="dismiss-enrollment-token-button">
                                Done
                            </Button>
                        </DialogClose>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function ManualStatusControl({
    node,
    capability,
}: {
    node: Node;
    capability: NodeCapability;
}) {
    const options = manualCapabilityStatusOptions.filter(
        (option) => option.value !== capability.status,
    );

    const [target, setTarget] = useState<string>(options[0]?.value ?? '');

    // Derived at render time (matching AddCapabilityForm's own established
    // pattern in this file), not synced via an effect: once the capability's
    // own status changes after a successful update, this falls back to
    // whatever's still a legal target without a setState-in-effect cascade.
    const selectedTarget = options.some((option) => option.value === target)
        ? target
        : (options[0]?.value ?? '');

    if (options.length === 0) {
        return null;
    }

    return (
        <Form
            {...NodeCapabilityController.updateStatus.form([node, capability])}
            options={{ preserveScroll: true }}
            className="flex items-center gap-2"
        >
            {({ processing }) => (
                <>
                    <Select
                        name="status"
                        value={selectedTarget}
                        onValueChange={setTarget}
                    >
                        <SelectTrigger className="h-8 w-44 text-xs">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {options.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={processing}
                        data-test="update-capability-status-button"
                    >
                        Set
                    </Button>
                </>
            )}
        </Form>
    );
}

function CapabilityRow({
    node,
    capability,
}: {
    node: Node;
    capability: NodeCapability;
}) {
    const label =
        capability.display_status === 'suspended' &&
        capability.suspension_source === 'cascade'
            ? 'Suspended (node)'
            : (capabilityDisplayStatusLabels[capability.display_status] ??
              capability.display_status);

    return (
        <tr className="border-b border-sidebar-border/70 last:border-0 dark:border-sidebar-border">
            <td className="px-4 py-2 font-medium">{capability.capability}</td>
            <td className="px-4 py-2">
                {capability.supports_status_tracking ? (
                    <span
                        className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ${capabilityDisplayStatusBadgeClasses[capability.display_status] ?? ''}`}
                    >
                        {label}
                    </span>
                ) : (
                    <span className="text-xs text-muted-foreground">
                        Not tracked
                    </span>
                )}
            </td>
            <td className="px-4 py-2">
                <div className="flex flex-wrap items-center gap-2">
                    <Form
                        {...(capability.suspended_at
                            ? NodeCapabilityController.unsuspend.form([
                                  node,
                                  capability,
                              ])
                            : NodeCapabilityController.suspend.form([
                                  node,
                                  capability,
                              ]))}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={processing}
                            >
                                {capability.suspended_at
                                    ? 'Unsuspend'
                                    : 'Suspend'}
                            </Button>
                        )}
                    </Form>

                    {capability.supports_status_tracking &&
                        !capability.suspended_at && (
                            <ManualStatusControl
                                node={node}
                                capability={capability}
                            />
                        )}
                </div>
            </td>
        </tr>
    );
}

function AddCapabilityForm({ node }: { node: Node }) {
    // Already-declared capabilities (suspended or not -- the backend rejects
    // a duplicate outright regardless of suspension state) are dropped from
    // the list, so adding several capabilities in a row never means
    // re-scanning past ones already added.
    const availableOptions = useMemo<string[]>(() => {
        const existing = new Set(
            (node.capabilities ?? []).map((c) => c.capability),
        );

        return (capabilityOptions as readonly string[]).filter(
            (option) => !existing.has(option),
        );
    }, [node.capabilities]);

    const [capability, setCapability] = useState<string>(
        availableOptions[0] ?? '',
    );

    // Derived at render time rather than synced via an effect: once a
    // capability is added and drops out of availableOptions, this falls
    // back to whatever's next without ever needing a setState-in-effect
    // cascade.
    const selectedCapability = availableOptions.includes(capability)
        ? capability
        : (availableOptions[0] ?? '');

    if (availableOptions.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Every capability has already been declared for this node.
            </p>
        );
    }

    return (
        <Form
            {...NodeCapabilityController.store.form(node)}
            options={{ preserveScroll: true }}
            className="flex flex-wrap items-end gap-2"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="capability">Capability</Label>

                        <Select
                            name="capability"
                            value={selectedCapability}
                            onValueChange={setCapability}
                        >
                            <SelectTrigger id="capability" className="w-64">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {availableOptions.map((option) => (
                                    <SelectItem key={option} value={option}>
                                        {option}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <InputError message={errors.capability} />
                    </div>

                    <Button
                        disabled={processing}
                        data-test="add-capability-button"
                    >
                        Add capability
                    </Button>
                </>
            )}
        </Form>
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

function ToolState({
    label,
    tool,
    certified,
}: {
    label: string;
    tool: { declared: boolean; available: boolean };
    certified: boolean;
}) {
    const state = tool.available
        ? 'Available'
        : !tool.declared
          ? 'Not enabled on this node. Declare its capability below once it is installed.'
          : certified
            ? 'Enabled, applying to the web server'
            : 'Enabled, waiting for the certificate';

    return (
        <li className="flex flex-wrap gap-x-2 text-sm">
            <span className="font-medium">{label}</span>
            <span
                className={
                    tool.available
                        ? 'text-green-700 dark:text-green-400'
                        : 'text-muted-foreground'
                }
            >
                {state}
            </span>
        </li>
    );
}

/**
 * Webmail and Adminer both open on the node's own hostname, so that hostname needs a web domain
 * with an issued certificate. This creates the domain (owned by the hidden platform account) and,
 * for a certificate installed by hand, records that the files are in place.
 */
function ToolsAddress({ node }: { node: Node }) {
    const tools = node.tools;
    const [sslMode, setSslMode] = useState<'lets_encrypt' | 'manual'>(
        'lets_encrypt',
    );

    if (!tools) {
        return null;
    }

    const domain = tools.domain;
    const certified = domain?.certificate_issued_at != null;

    return (
        <div
            className="space-y-4 rounded-lg border p-4"
            data-test="node-tools-address"
        >
            <Heading
                variant="small"
                title="Webmail and Adminer address"
                description={`Both open at https://${tools.hostname}/. That hostname needs a web domain on this node with an issued certificate.`}
            />

            <ul className="space-y-1">
                <ToolState
                    label="Webmail"
                    tool={tools.webmail}
                    certified={certified}
                />
                <ToolState
                    label="Adminer"
                    tool={tools.adminer}
                    certified={certified}
                />
            </ul>

            {domain === null && (
                <Form
                    {...NodeController.createToolsDomain.form(node)}
                    options={{ preserveScroll: true }}
                    className="flex flex-wrap items-end gap-3"
                >
                    {({ processing }) => (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="tools-ssl-mode">
                                    Certificate
                                </Label>
                                <Select
                                    name="ssl_mode"
                                    value={sslMode}
                                    onValueChange={(value) =>
                                        setSslMode(
                                            value as 'lets_encrypt' | 'manual',
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="tools-ssl-mode"
                                        className="w-72"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="lets_encrypt">
                                            Let's Encrypt (automatic)
                                        </SelectItem>
                                        <SelectItem value="manual">
                                            I will install the certificate
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                            <Button
                                disabled={processing}
                                data-test="create-tools-domain-button"
                            >
                                Create web domain for {tools.hostname}
                            </Button>
                        </>
                    )}
                </Form>
            )}

            {domain !== null && !certified && domain.ssl_mode === 'manual' && (
                <div className="space-y-3 text-sm">
                    <p className="text-muted-foreground">
                        Put the certificate chain at{' '}
                        <code>{domain.certificate_path}/fullchain.pem</code> and
                        its key at{' '}
                        <code>{domain.certificate_path}/privkey.pem</code> on
                        the node (the key readable by root only), then confirm.
                        If the files are missing the web server keeps its
                        previous configuration and the failure shows on the
                        domain's operations.
                    </p>
                    <Form
                        {...NodeController.confirmToolsCertificate.form(node)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                disabled={processing}
                                data-test="confirm-tools-certificate-button"
                            >
                                The certificate files are in place
                            </Button>
                        )}
                    </Form>
                </div>
            )}

            {domain !== null && !certified && domain.ssl_mode !== 'manual' && (
                <p className="text-sm text-muted-foreground">
                    Waiting for Let's Encrypt to issue the certificate.
                    {domain.last_certificate_error
                        ? ` Last error: ${domain.last_certificate_error}`
                        : ''}
                </p>
            )}

            {domain !== null && certified && (
                <p className="text-sm text-muted-foreground">
                    Certificate issued
                    {domain.certificate_expires_at
                        ? `, expires ${new Date(domain.certificate_expires_at).toLocaleDateString()}`
                        : ''}
                    .{' '}
                    <Link
                        href={customerResources.show({
                            type: 'domains',
                            uuid: domain.uuid,
                        })}
                        className="underline"
                    >
                        View the web domain
                    </Link>
                </p>
            )}
        </div>
    );
}

/**
 * The services the node last reported, with start, stop and restart for the ones the panel may
 * control (the customer-facing services; the node's own LESta units, ssh and the control plane's
 * database are only shown). The node's root applier runs the action; the state updates when the
 * node reports back.
 */
/** Disk usage per file system and the installed stack packages, from the node's last heartbeat. */
function InventorySection({ node }: { node: Node }) {
    const filesystems = node.filesystems ?? [];
    const packages = node.packages ?? [];

    return (
        <div className="space-y-4 rounded-lg border p-4">
            <Heading
                variant="small"
                title="Disks and packages"
                description={
                    node.inventory_reported_at
                        ? `As the node reported them ${new Date(node.inventory_reported_at).toLocaleString()}.`
                        : 'As the node last reported them.'
                }
            />

            {node.inventory_reported_at === null ||
            node.inventory_reported_at === undefined ? (
                <p className="text-sm text-muted-foreground">
                    The node has not reported its disks and packages yet (an
                    agent older than 1.0.96 does not).
                </p>
            ) : (
                <>
                    {filesystems.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No disks reported.
                        </p>
                    ) : (
                        <NodeDisks filesystems={filesystems} />
                    )}

                    {packages.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No LESta stack packages reported.
                        </p>
                    ) : (
                        <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-1 text-sm">
                            {packages.map((installed) => (
                                <div key={installed.name} className="contents">
                                    <dt className="font-mono">
                                        {installed.name}
                                    </dt>
                                    <dd className="font-mono break-all text-muted-foreground">
                                        {installed.version}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    )}
                </>
            )}
        </div>
    );
}

function ServicesSection({ node }: { node: Node }) {
    const services = node.services ?? [];
    const [busy, setBusy] = useState<string | null>(null);
    const [confirm, confirmDialog] = useConfirm();

    async function control(
        service: NonNullable<Node['services']>[number],
        action: 'start' | 'stop' | 'restart',
    ) {
        if (action === 'stop') {
            const impact = service.dependents
                ? ` ${service.dependents} on this node will stop working until it is started again.`
                : '';

            if (
                !(await confirm({
                    title: `Stop ${service.name} on ${node.name}?`,
                    description: `It stays stopped until it is started again.${impact}`,
                    confirmLabel: `Stop ${service.name}`,
                    destructive: true,
                }))
            ) {
                return;
            }
        }

        setBusy(service.name);
        router.post(
            NodeServiceController.store.url({
                node: node.uuid,
                unit: service.name,
                action,
            }),
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
            },
        );
    }

    return (
        <div className="space-y-4 rounded-lg border p-4">
            {confirmDialog}
            <Heading
                variant="small"
                title="Services"
                description="As the node last reported them. Starting, stopping and restarting is done on the node by its root applier."
            />

            {services.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    The node has not reported its services yet.
                </p>
            ) : (
                <ul className="divide-y rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                    {services.map((service) => {
                        const up = service.state === 'active';
                        const pending =
                            service.pending_action !== null ||
                            busy === service.name;

                        return (
                            <li
                                key={service.name}
                                className="flex flex-wrap items-center justify-between gap-3 px-4 py-2"
                            >
                                <div className="flex min-w-0 items-center gap-2 text-sm">
                                    <span
                                        aria-hidden
                                        className={`inline-block size-2 shrink-0 rounded-full ${up ? 'bg-green-500' : 'bg-red-500'}`}
                                    />
                                    <span className="font-medium">
                                        {service.name}
                                    </span>
                                    <span
                                        className={
                                            up
                                                ? 'text-muted-foreground'
                                                : 'text-red-600 dark:text-red-400'
                                        }
                                    >
                                        {service.state}
                                    </span>
                                    {service.pending_action && (
                                        <span className="text-xs text-muted-foreground">
                                            ({service.pending_action} requested)
                                        </span>
                                    )}
                                </div>

                                {service.controllable ? (
                                    <div className="flex gap-2">
                                        {!up && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={pending}
                                                onClick={() =>
                                                    control(service, 'start')
                                                }
                                            >
                                                Start
                                            </Button>
                                        )}
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={pending}
                                            onClick={() =>
                                                control(service, 'restart')
                                            }
                                        >
                                            Restart
                                        </Button>
                                        {up && (
                                            <Button
                                                size="sm"
                                                variant="destructive"
                                                disabled={pending}
                                                onClick={() =>
                                                    control(service, 'stop')
                                                }
                                            >
                                                Stop
                                            </Button>
                                        )}
                                    </div>
                                ) : (
                                    <span className="text-xs text-muted-foreground">
                                        Not controlled from the panel
                                    </span>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

/**
 * The node's ssh port. It is open on every node, as recovery access; closing it also stops SFTP for
 * every account on the node. Sessions already open are left alone, and the node polls the panel, so
 * the panel can always open the port again.
 */
function SshAccessSection({ node }: { node: Node }) {
    const open = node.ssh_open ?? true;
    const [busy, setBusy] = useState(false);
    const [confirm, confirmDialog] = useConfirm();

    async function change(nextOpen: boolean) {
        if (
            !nextOpen &&
            !(await confirm({
                title: `Close ssh on ${node.name}?`,
                description:
                    'Nobody can connect to port 22 on this node until it is opened here again, and SFTP stops for every account on it. Sessions that are already open stay open.',
                confirmLabel: 'Close ssh',
                destructive: true,
            }))
        ) {
            return;
        }

        setBusy(true);
        router.put(
            NodeServiceController.updateSsh.url({ node: node.uuid }),
            { open: nextOpen },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    }

    return (
        <div className="space-y-4 rounded-lg border p-4">
            {confirmDialog}
            <Heading
                variant="small"
                title="SSH access"
                description="Port 22 is open on every node as recovery access. The node changes its own firewall, and the page shows the port as the node last reported it."
            />

            <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                <div className="flex items-center gap-2">
                    <span
                        aria-hidden
                        className={`inline-block size-2 shrink-0 rounded-full ${open ? 'bg-green-500' : 'bg-red-500'}`}
                    />
                    <span className="font-medium">
                        Port 22 is {open ? 'open' : 'closed'}
                    </span>
                </div>

                <Button
                    size="sm"
                    variant={open ? 'destructive' : 'outline'}
                    disabled={busy}
                    onClick={() => change(!open)}
                >
                    {open ? 'Close ssh' : 'Open ssh'}
                </Button>
            </div>
        </div>
    );
}

/**
 * Removing one LESta service from the node (owner's decision: refused while customer resources on
 * the node use it or another installed service needs it). The node's maintenance applier runs the
 * installer's remove mode; a stateful service's data is moved aside on the node, never deleted.
 */
function UninstallServiceDialog({
    node,
    service,
}: {
    node: Node;
    service: NonNullable<Node['installed_services']>[number];
}) {
    const [open, setOpen] = useState(false);
    const [confirm, setConfirm] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    function submit() {
        setProcessing(true);
        router.delete(
            NodeServiceController.destroy.url({
                node: node.uuid,
                service: service.name,
            }),
            {
                data: { confirm },
                preserveScroll: true,
                onSuccess: () => setOpen(false),
                onError: (errors) =>
                    setError(errors.confirm ?? errors.service ?? null),
                onFinish: () => setProcessing(false),
            },
        );
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setConfirm('');
                setError(null);
            }}
        >
            <DialogTrigger asChild>
                <Button size="sm" variant="destructive">
                    Uninstall
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>
                    Uninstall {service.name} from {node.name}?
                </DialogTitle>
                <DialogDescription>
                    Its services are stopped, its packages purged and its
                    configuration deleted on the node.
                    {service.stateful &&
                        ' Its data is moved aside on the node, not deleted, so it can be recovered by hand.'}{' '}
                    Type the node name to confirm.
                </DialogDescription>
                <Input
                    value={confirm}
                    onChange={(event) => setConfirm(event.target.value)}
                    placeholder={node.name}
                    aria-label="Node name"
                />
                <InputError message={error ?? undefined} />
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        disabled={confirm !== node.name || processing}
                        onClick={submit}
                    >
                        Uninstall {service.name}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function InstalledServicesSection({ node }: { node: Node }) {
    const services = node.installed_services ?? [];

    if (services.length === 0) {
        return null;
    }

    return (
        <div className="space-y-4 rounded-lg border p-4">
            <Heading
                variant="small"
                title="Installed services"
                description="Remove a service from this node. It can only go once nothing on the node uses it."
            />

            <ul className="divide-y rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                {services.map((service) => (
                    <li
                        key={service.name}
                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-2"
                    >
                        <div className="min-w-0 text-sm">
                            <p className="font-medium">{service.name}</p>
                            {service.removing && (
                                <p className="text-xs text-muted-foreground">
                                    Being removed...
                                </p>
                            )}
                            {!service.removing &&
                                service.blockers.length > 0 && (
                                    <p className="text-xs text-muted-foreground">
                                        Cannot be removed:{' '}
                                        {service.blockers.join('; ')}
                                    </p>
                                )}
                            {service.last_error && (
                                <p className="text-xs text-red-600 dark:text-red-400">
                                    Last removal failed: {service.last_error}
                                </p>
                            )}
                        </div>

                        {!service.removing && service.blockers.length === 0 && (
                            <UninstallServiceDialog
                                node={node}
                                service={service}
                            />
                        )}
                    </li>
                ))}
            </ul>
        </div>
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
