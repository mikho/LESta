import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import NodeAgentUpgradeController from '@/actions/App/Http/Controllers/Nodes/NodeAgentUpgradeController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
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
import type { AgentUpgradeHistoryEntry, Node } from '@/types';

type Descriptor = {
    current_version: string | null;
    release: { version: string; sha256: string; commit: string } | null;
    upgradeable: boolean;
    reason: string | null;
};

const outcomeLabels: Record<string, string> = {
    pending: 'Waiting for confirmation',
    dispatched: 'Sent to the node',
    confirming: 'Waiting for the node to confirm',
    confirmed: 'Confirmed',
    rolled_back: 'Rolled back',
    rejected: 'Refused by the node',
    failed: 'Failed',
};

function UpgradeDialog({ node }: { node: Node }) {
    const [open, setOpen] = useState(false);
    const [descriptor, setDescriptor] = useState<Descriptor | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        if (!open) {
            return;
        }

        fetch(NodeAgentUpgradeController.show.url(node), {
            headers: { Accept: 'application/json' },
        })
            .then((response) =>
                response.ok
                    ? response.json()
                    : Promise.reject(new Error(`Status ${response.status}`)),
            )
            .then(setDescriptor)
            .catch((e: Error) => setLoadError(e.message));
    }, [open, node]);

    function submit() {
        if (descriptor?.release == null) {
            return;
        }

        setError(null);
        setProcessing(true);

        router.post(
            NodeAgentUpgradeController.store.url(node),
            {
                version: descriptor.release.version,
                sha256: descriptor.release.sha256,
            },
            {
                preserveScroll: true,
                onSuccess: () => setOpen(false),
                onError: (errors) =>
                    setError(errors.upgrade ?? Object.values(errors)[0]),
                onFinish: () => setProcessing(false),
            },
        );
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setDescriptor(null);
                setLoadError(null);
                setError(null);
            }}
        >
            <DialogTrigger asChild>
                <Button data-test="upgrade-agent-button">Upgrade agent</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Upgrade the agent on {node.name}</DialogTitle>
                <DialogDescription>
                    The node installs only a release signed with the offline
                    release key it pins, and only after you confirm the upgrade
                    with your passkey.
                </DialogDescription>

                {loadError && <InputError message={loadError} />}
                {!descriptor && !loadError && (
                    <p className="text-sm text-muted-foreground">Loading...</p>
                )}

                {descriptor && !descriptor.upgradeable && (
                    <InputError message={descriptor.reason ?? undefined} />
                )}

                {descriptor?.release && (
                    <dl className="space-y-1 text-sm">
                        <div className="flex gap-2">
                            <dt className="text-muted-foreground">Version</dt>
                            <dd>
                                {descriptor.current_version ?? 'unknown'} to{' '}
                                <strong>{descriptor.release.version}</strong>
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">Commit</dt>
                            <dd className="font-mono text-xs break-all">
                                {descriptor.release.commit}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">sha256</dt>
                            <dd className="font-mono text-xs break-all">
                                {descriptor.release.sha256}
                            </dd>
                        </div>
                    </dl>
                )}

                <InputError message={error ?? undefined} />

                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        disabled={!descriptor?.upgradeable || processing}
                        onClick={submit}
                        data-test="confirm-upgrade-button"
                    >
                        Upgrade
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function AgentUpgradeSection({
    node,
    upgradeHistory,
}: {
    node: Node;
    upgradeHistory: AgentUpgradeHistoryEntry[];
}) {
    return (
        <div className="space-y-4 rounded-lg border p-4">
            <Heading
                variant="small"
                title="Agent upgrade"
                description={`This node runs agent ${node.agent_version ?? 'unknown'}. It installs a newer release only when the release is signed with the offline release key it pins.`}
            />

            <UpgradeDialog node={node} />

            {upgradeHistory.length > 0 && (
                <div className="space-y-2 border-t pt-4">
                    <Heading
                        variant="small"
                        title="Upgrade history"
                        description="The latest upgrades requested for this node."
                    />
                    <ul className="divide-y rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                        {upgradeHistory.map((entry) => (
                            <li
                                key={entry.id}
                                className="flex flex-wrap items-center justify-between gap-3 px-4 py-2 text-sm"
                            >
                                <div className="min-w-0">
                                    <p className="font-medium">
                                        {entry.from_version ?? 'unknown'} to{' '}
                                        {entry.to_version}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {entry.requested_by ?? 'Unknown user'}
                                        {entry.requested_at
                                            ? `, ${new Date(entry.requested_at).toLocaleString()}`
                                            : ''}
                                    </p>
                                </div>
                                <span className="text-xs text-muted-foreground">
                                    {outcomeLabels[entry.status] ??
                                        entry.status}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
