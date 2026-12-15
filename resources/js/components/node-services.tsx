import { router } from '@inertiajs/react';
import { useState } from 'react';
import NodeServiceController from '@/actions/App/Http/Controllers/Nodes/NodeServiceController';
import { useConfirm } from '@/components/confirm-action-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { NodeDisks } from '@/components/node-disks';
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
import type { Node } from '@/types';

/**
 * The services the node last reported, with start, stop and restart for the ones the panel may
 * control (the customer-facing services; the node's own LESta units, ssh and the control plane's
 * database are only shown). The node's root applier runs the action; the state updates when the
 * node reports back.
 */
/** Disk usage per file system and the installed stack packages, from the node's last heartbeat. */
export function InventorySection({ node }: { node: Node }) {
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

export function ServicesSection({ node }: { node: Node }) {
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
export function SshAccessSection({ node }: { node: Node }) {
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

export function InstalledServicesSection({ node }: { node: Node }) {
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
