import { Form, Link } from '@inertiajs/react';
import DnsZoneController from '@/actions/App/Http/Controllers/Dns/DnsZoneController';
import WebDomainController from '@/actions/App/Http/Controllers/Domains/WebDomainController';
import MailDomainController from '@/actions/App/Http/Controllers/Mail/MailDomainController';
import { ConfirmActionDialog } from '@/components/confirm-action-dialog';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { SftpAccess, WebDomain } from '@/types';

export function DomainConnectedSection({
    connected,
}: {
    connected: { dns_zone: string | null; mail_domain: string | null };
}) {
    return (
        <section
            aria-labelledby="connected-heading"
            className="space-y-3 rounded-lg border p-4"
        >
            <Heading
                variant="small"
                id="connected-heading"
                title="This domain here"
                description="A domain can have a website, DNS and mail on this server. Each is set up on its own."
            />
            <ul className="divide-y text-sm">
                <li className="flex items-center justify-between gap-3 py-2">
                    <span>Website</span>
                    <span className="text-muted-foreground">This page</span>
                </li>
                <li className="flex items-center justify-between gap-3 py-2">
                    <span>DNS</span>
                    {connected.dns_zone ? (
                        <Link
                            href={DnsZoneController.edit(connected.dns_zone)}
                            className="underline underline-offset-4"
                        >
                            Manage DNS zone
                        </Link>
                    ) : (
                        <Link
                            href={DnsZoneController.create()}
                            className="underline underline-offset-4"
                        >
                            Add DNS zone
                        </Link>
                    )}
                </li>
                <li className="flex items-center justify-between gap-3 py-2">
                    <span>Mail</span>
                    {connected.mail_domain ? (
                        <Link
                            href={MailDomainController.edit(
                                connected.mail_domain,
                            )}
                            className="underline underline-offset-4"
                        >
                            Manage mailboxes
                        </Link>
                    ) : (
                        <Link
                            href={MailDomainController.create()}
                            className="underline underline-offset-4"
                        >
                            Add mail domain
                        </Link>
                    )}
                </li>
            </ul>
        </section>
    );
}

export function DomainSftpSection({
    webDomain,
    sftp,
}: {
    webDomain: WebDomain;
    sftp: SftpAccess;
}) {
    return (
        <div id="sftp" className="scroll-mt-4 space-y-4 rounded-lg border p-4">
            <Heading
                variant="small"
                title="SFTP access"
                description={`Upload files over SFTP as ${sftp.username}, using your own SSH public key. No password login is offered.`}
            />

            <Form
                {...WebDomainController.updateSshKey.form(webDomain)}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="ssh_public_key">
                                SSH public key
                            </Label>

                            <Textarea
                                id="ssh_public_key"
                                name="ssh_public_key"
                                rows={3}
                                placeholder="ssh-ed25519 AAAA... you@example.com"
                            />

                            <p className="text-sm text-muted-foreground">
                                {sftp.hasSshPublicKey
                                    ? 'A key is already on file. Paste a new one to replace it, or submit an empty field to remove it.'
                                    : 'No key on file yet — SFTP is disabled for this account until one is added.'}
                            </p>

                            <InputError message={errors.ssh_public_key} />
                        </div>

                        <Button
                            disabled={processing}
                            data-test="update-ssh-key-button"
                        >
                            Save key
                        </Button>
                    </>
                )}
            </Form>
        </div>
    );
}

export function DomainDangerSection({ webDomain }: { webDomain: WebDomain }) {
    return (
        <section
            id="suspend-or-delete"
            aria-labelledby="danger-heading"
            className="scroll-mt-4 space-y-4 rounded-lg border border-red-200 p-4 dark:border-red-900"
        >
            <Heading
                variant="small"
                id="danger-heading"
                title="Suspend or delete"
                description="Suspending takes the site offline until you unsuspend it and keeps its files. Deleting removes the site, its files and its logs for good."
            />

            <div className="flex flex-wrap gap-2">
                {webDomain.suspended_at ? (
                    <ConfirmActionDialog
                        form={WebDomainController.unsuspend.form(webDomain)}
                        title={`Unsuspend ${webDomain.domain}?`}
                        description="The site will be reachable again."
                        confirmLabel="Unsuspend"
                        confirmTestId="confirm-toggle-suspend-domain-button"
                        trigger={
                            <Button data-test="toggle-suspend-domain-button">
                                Unsuspend domain
                            </Button>
                        }
                    />
                ) : (
                    <ConfirmActionDialog
                        form={WebDomainController.suspend.form(webDomain)}
                        title={`Suspend ${webDomain.domain}?`}
                        description="Visitors will get an error until you unsuspend it. Its files are kept."
                        confirmLabel="Suspend"
                        destructive
                        confirmTestId="confirm-toggle-suspend-domain-button"
                        trigger={
                            <Button
                                variant="outline"
                                data-test="toggle-suspend-domain-button"
                            >
                                Suspend domain
                            </Button>
                        }
                    />
                )}

                <ConfirmActionDialog
                    form={WebDomainController.destroy.form(webDomain)}
                    title={`Delete ${webDomain.domain}?`}
                    description="This cannot be undone. The site's files and logs are deleted from the server too; take a backup first if you need them."
                    confirmLabel="Delete domain"
                    destructive
                    confirmTestId="confirm-delete-domain-button"
                    trigger={
                        <Button
                            variant="destructive"
                            data-test="delete-domain-button"
                        >
                            Delete domain
                        </Button>
                    }
                />
            </div>
        </section>
    );
}
