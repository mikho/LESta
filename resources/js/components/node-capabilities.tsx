import { Form } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import NodeCapabilityController from '@/actions/App/Http/Controllers/Nodes/NodeCapabilityController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { Node, NodeCapability } from '@/types';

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

export function CapabilityRow({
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

export function AddCapabilityForm({ node }: { node: Node }) {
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
