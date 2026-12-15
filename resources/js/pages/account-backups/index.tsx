import { Form, Head, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AccountBackupController from '@/actions/App/Http/Controllers/Backups/AccountBackupController';
import AccountBackupDownloadController from '@/actions/App/Http/Controllers/Backups/AccountBackupDownloadController';
import { ImportSection } from '@/components/account-backup-import';
import { PART_LABELS, PartChecklist } from '@/components/account-backup-parts';
import {
    BackUpNow,
    ScheduleSection,
} from '@/components/account-backup-schedule';
import { StorageSection } from '@/components/account-backup-storage';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { NoAccountNotice } from '@/components/no-account-notice';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { formatBytes } from '@/lib/format';
import type {
    Backup,
    Destination,
    NodeInfo,
    Part,
    Schedule,
} from '@/types/account-backups';

type Props = {
    backups: Backup[] | null;
    destination: Destination | null;
    nodes: NodeInfo[];
    keep: {
        manual: number;
        scheduled: number;
        before_restore: number;
        imported: number;
    };
    schedule: Schedule | null;
    can_manage?: boolean;
};

function RestoreDialog({
    backup,
    onClose,
}: {
    backup: Backup;
    onClose: () => void;
}) {
    const [parts, setParts] = useState<Part[]>(
        backup.parts.filter((part) => part !== 'mail'),
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Restore this backup</DialogTitle>
                    <DialogDescription>
                        Choose what to put back. A backup of what is there now
                        is taken first, so the restore can be undone.
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...AccountBackupController.restore.form(backup.uuid)}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    transform={(data) => ({ ...data, parts })}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <PartChecklist
                                available={backup.parts}
                                selected={parts}
                                onChange={setParts}
                                idPrefix={`restore_${backup.uuid}`}
                            />
                            <InputError message={errors.parts} />

                            <p className="text-sm text-muted-foreground">
                                Files and mail are copied over what is there:
                                something you changed or deleted since the
                                backup goes back to how it was, and something
                                you added since stays. A database is loaded
                                again from its backup. Mail is not ticked by
                                default, because it can bring back messages you
                                deleted.
                            </p>

                            <div className="flex items-start gap-2">
                                <Checkbox
                                    id={`confirm_${backup.uuid}`}
                                    name="confirm"
                                    value="1"
                                />
                                <Label htmlFor={`confirm_${backup.uuid}`}>
                                    I understand this overwrites the current
                                    data
                                </Label>
                            </div>
                            <InputError message={errors.confirm} />
                            <InputError message={errors.backup} />

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={onClose}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    disabled={processing || parts.length === 0}
                                    data-test="confirm-restore-button"
                                >
                                    Restore
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export default function Index({
    backups,
    destination,
    nodes,
    keep,
    schedule,
    can_manage = true,
}: Props) {
    const [restoring, setRestoring] = useState<Backup | null>(null);

    const busy =
        backups?.some(
            (backup) =>
                backup.status === 'running' ||
                backup.restore?.status === 'running' ||
                backup.download?.status === 'pending' ||
                backup.remote?.status === 'copying',
        ) ?? false;

    // While something is running on a server, look again every few seconds.
    useEffect(() => {
        if (!busy) {
            return;
        }

        const timer = setInterval(() => {
            router.reload({ only: ['backups'] });
        }, 4000);

        return () => clearInterval(timer);
    }, [busy]);

    if (backups === null) {
        return (
            <>
                <Head title="Backups" />
                <div className="space-y-6 p-4">
                    <NoAccountNotice />
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Backups" />

            <div className="mx-auto w-full max-w-3xl space-y-6 p-4">
                <Heading
                    title="Backups"
                    description="Snapshots of your websites, databases and mailboxes, kept on the server and encrypted"
                />

                <p className="text-sm text-muted-foreground">
                    The last {keep.manual} backups you make, {keep.scheduled}{' '}
                    automatic ones, {keep.before_restore} safety backups taken
                    before a restore and {keep.imported} imported ones are kept
                    per server; older ones are removed. A backup is stored on
                    the same server as your data, so it protects against a
                    mistake, such as a deleted file or a broken update, but not
                    against losing the whole server.
                </p>

                {can_manage && nodes.length > 0 && (
                    <section className="space-y-3">
                        <h2 className="text-sm font-medium">Back up now</h2>
                        {nodes.map((node) => (
                            <BackUpNow key={node.uuid} node={node} />
                        ))}
                    </section>
                )}

                {can_manage && schedule && nodes.length > 0 && (
                    <ScheduleSection schedule={schedule} />
                )}

                {can_manage && nodes.length > 0 && (
                    <StorageSection destination={destination} />
                )}

                {can_manage && nodes.length > 0 && (
                    <ImportSection nodes={nodes} destination={destination} />
                )}

                {nodes.length === 0 && (
                    <p
                        className="text-sm text-muted-foreground"
                        data-test="nothing-to-back-up"
                    >
                        You have no websites, databases or mailboxes to back up
                        yet.
                    </p>
                )}

                <section className="space-y-3">
                    <h2 className="text-sm font-medium">Your backups</h2>

                    {backups.length === 0 ? (
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="no-backups"
                        >
                            No backups yet.
                        </p>
                    ) : (
                        <ul className="space-y-3">
                            {backups.map((backup) => (
                                <li
                                    key={backup.uuid}
                                    className="space-y-2 rounded-lg border p-4"
                                    data-test="backup-row"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="text-sm font-medium">
                                                {backup.created_at
                                                    ? new Date(
                                                          backup.created_at,
                                                      ).toLocaleString()
                                                    : ''}{' '}
                                                on {backup.node}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {backup.kind === 'scheduled'
                                                    ? 'Automatic. '
                                                    : ''}
                                                {backup.kind === 'imported' &&
                                                !backup.label
                                                    ? 'Imported. '
                                                    : ''}
                                                {backup.label &&
                                                backup.kind !== 'scheduled'
                                                    ? `${backup.label}. `
                                                    : ''}
                                                {backup.parts
                                                    .map(
                                                        (part) =>
                                                            PART_LABELS[part],
                                                    )
                                                    .join(', ')}
                                                {backup.size_bytes !== null
                                                    ? `, ${formatBytes(backup.size_bytes)}`
                                                    : ''}
                                            </p>
                                        </div>

                                        {can_manage && (
                                            <div className="flex gap-2">
                                                {destination?.enabled &&
                                                    backup.status === 'ready' &&
                                                    backup.remote === null && (
                                                        <Form
                                                            {...AccountBackupController.copy.form(
                                                                backup.uuid,
                                                            )}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                        >
                                                            {({
                                                                processing,
                                                            }) => (
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                    aria-label={`Copy the backup from ${backup.created_at} to your storage`}
                                                                >
                                                                    Copy to my
                                                                    storage
                                                                </Button>
                                                            )}
                                                        </Form>
                                                    )}
                                                <Form
                                                    {...AccountBackupDownloadController.store.form(
                                                        backup.uuid,
                                                    )}
                                                    options={{
                                                        preserveScroll: true,
                                                    }}
                                                >
                                                    {({ processing }) => (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={
                                                                processing ||
                                                                backup.status !==
                                                                    'ready' ||
                                                                backup.download
                                                                    ?.status ===
                                                                    'pending'
                                                            }
                                                            aria-label={`Prepare a download of the backup from ${backup.created_at}`}
                                                        >
                                                            Download
                                                        </Button>
                                                    )}
                                                </Form>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={
                                                        backup.status !==
                                                            'ready' ||
                                                        backup.restore
                                                            ?.status ===
                                                            'running'
                                                    }
                                                    onClick={() =>
                                                        setRestoring(backup)
                                                    }
                                                    aria-label={`Restore the backup from ${backup.created_at}`}
                                                >
                                                    Restore
                                                </Button>
                                                <Form
                                                    {...AccountBackupController.destroy.form(
                                                        backup.uuid,
                                                    )}
                                                    options={{
                                                        preserveScroll: true,
                                                    }}
                                                >
                                                    {({ processing }) => (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={
                                                                processing ||
                                                                backup.status ===
                                                                    'running' ||
                                                                backup.restore
                                                                    ?.status ===
                                                                    'running'
                                                            }
                                                            aria-label={`Delete the backup from ${backup.created_at}`}
                                                        >
                                                            Delete
                                                        </Button>
                                                    )}
                                                </Form>
                                            </div>
                                        )}
                                    </div>

                                    <p
                                        className="text-sm"
                                        aria-live="polite"
                                        data-test="backup-status"
                                    >
                                        {backup.status === 'running' &&
                                            'Backing up… this can take a few minutes.'}
                                        {backup.status === 'ready' && 'Ready.'}
                                        {backup.status === 'failed' && (
                                            <span className="text-red-600 dark:text-red-400">
                                                Failed:{' '}
                                                {backup.error ??
                                                    'the server reported an error.'}
                                            </span>
                                        )}
                                    </p>

                                    {backup.skipped.length > 0 && (
                                        <p className="text-xs text-muted-foreground">
                                            {backup.skipped.length} item
                                            {backup.skipped.length === 1
                                                ? ' was'
                                                : 's were'}{' '}
                                            left out (links that point outside
                                            your folders or files that changed
                                            while backing up).
                                        </p>
                                    )}

                                    {backup.remote && (
                                        <p
                                            className="text-sm"
                                            data-test="remote-status"
                                            aria-live="polite"
                                        >
                                            {backup.remote.status ===
                                                'copying' &&
                                                'Copying to your storage…'}
                                            {backup.remote.status ===
                                                'copied' &&
                                                `Copied to your storage${backup.remote.at ? ` at ${new Date(backup.remote.at).toLocaleString()}` : ''}${backup.remote.key ? ` as ${backup.remote.key}` : ''}.`}
                                            {backup.remote.status ===
                                                'failed' && (
                                                <span className="text-red-600 dark:text-red-400">
                                                    The copy to your storage
                                                    failed:{' '}
                                                    {backup.remote.error}
                                                </span>
                                            )}
                                            {backup.remote.status ===
                                                'failed' &&
                                                can_manage && (
                                                    <Form
                                                        {...AccountBackupController.copy.form(
                                                            backup.uuid,
                                                        )}
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                        className="mt-1"
                                                    >
                                                        {({ processing }) => (
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                Try again
                                                            </Button>
                                                        )}
                                                    </Form>
                                                )}
                                        </p>
                                    )}

                                    {backup.download && (
                                        <p
                                            className="text-sm"
                                            data-test="download-status"
                                            aria-live="polite"
                                        >
                                            {backup.download.status ===
                                                'pending' &&
                                                'Preparing the download… this can take a few minutes for a large backup.'}
                                            {backup.download.status ===
                                                'ready' &&
                                                backup.download.url && (
                                                    <>
                                                        <a
                                                            href={
                                                                backup.download
                                                                    .url
                                                            }
                                                            className="font-medium underline"
                                                            download
                                                        >
                                                            Download the backup
                                                            (
                                                            {formatBytes(
                                                                backup.download
                                                                    .size_bytes,
                                                            )}
                                                            )
                                                        </a>
                                                        <span className="text-muted-foreground">
                                                            {' '}
                                                            A standard .tar.gz
                                                            with your files,
                                                            database dumps and
                                                            mailboxes. Available
                                                            until{' '}
                                                            {new Date(
                                                                backup.download
                                                                    .expires_at,
                                                            ).toLocaleTimeString()}
                                                            .
                                                        </span>
                                                    </>
                                                )}
                                            {backup.download.status ===
                                                'failed' && (
                                                <span className="text-red-600 dark:text-red-400">
                                                    The download could not be
                                                    prepared:{' '}
                                                    {backup.download.error}
                                                </span>
                                            )}
                                        </p>
                                    )}

                                    {backup.restore && (
                                        <p
                                            className="text-sm"
                                            data-test="restore-status"
                                        >
                                            {backup.restore.status ===
                                                'running' &&
                                                'Restoring… a backup of the current data is taken first.'}
                                            {backup.restore.status ===
                                                'applied' &&
                                                `Restored ${backup.restore.restored
                                                    .map((p) => PART_LABELS[p])
                                                    .join(', ')}${
                                                    backup.restore.at
                                                        ? ` at ${new Date(backup.restore.at).toLocaleString()}`
                                                        : ''
                                                }.`}
                                            {backup.restore.status ===
                                                'failed' && (
                                                <span className="text-red-600 dark:text-red-400">
                                                    Restore failed:{' '}
                                                    {backup.restore.error}
                                                </span>
                                            )}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            {restoring && (
                <RestoreDialog
                    backup={restoring}
                    onClose={() => setRestoring(null)}
                />
            )}
        </>
    );
}
