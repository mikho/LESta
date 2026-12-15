import { Head, Link } from '@inertiajs/react';
import {
    DomainConnectedSection,
    DomainDangerSection,
    DomainSftpSection,
} from '@/components/domain-access-sections';
import { DomainProtectedFoldersSection } from '@/components/domain-protected-folders-section';
import { DomainRedirectsSection } from '@/components/domain-redirects-section';
import { DomainSettingsForm } from '@/components/domain-settings-form';
import Heading from '@/components/heading';
import { ProvisioningPanel } from '@/components/provisioning-badge';
import { Button } from '@/components/ui/button';
import { isApplying, usePollWhile } from '@/hooks/use-poll-while';
import domains from '@/routes/domains';
import type { SftpAccess, WebDomain } from '@/types';
import type { ProtectedDir, Redirect } from '@/types/web-domain-edit';

export default function Edit({
    webDomain,
    sftp,
    redirects,
    protectedDirs,
    connected,
}: {
    webDomain: WebDomain;
    sftp: SftpAccess;
    redirects: Redirect[];
    protectedDirs: ProtectedDir[];
    connected: { dns_zone: string | null; mail_domain: string | null };
}) {
    usePollWhile(isApplying(webDomain.provisioning_status), ['webDomain']);

    return (
        <>
            <Head title={webDomain.domain} />

            <div className="mx-auto w-full max-w-2xl space-y-8 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        level={1}
                        title={webDomain.domain}
                        description="Website settings for this domain"
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" asChild>
                            <a
                                href={`${webDomain.ssl_mode === 'none' ? 'http' : 'https'}://${webDomain.domain}`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                Open site
                            </a>
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <Link href={domains.files.index(webDomain)}>
                                Files
                            </Link>
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <Link href={domains.logs.index(webDomain)}>
                                Logs and traffic
                            </Link>
                        </Button>
                    </div>
                </div>

                <ProvisioningPanel
                    status={webDomain.provisioning_status}
                    reason={webDomain.provisioning_error}
                    updatedAt={webDomain.provisioning_updated_at}
                />

                <DomainConnectedSection connected={connected} />

                <nav
                    aria-label="On this page"
                    className="flex flex-wrap gap-x-4 gap-y-1 text-sm"
                >
                    {[
                        ['#settings', 'Settings'],
                        ['#redirects', 'Redirects'],
                        ['#protected-folders', 'Protected folders'],
                        ['#sftp', 'SFTP'],
                        ['#suspend-or-delete', 'Suspend or delete'],
                    ].map(([href, label]) => (
                        <a
                            key={href}
                            href={href}
                            className="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        >
                            {label}
                        </a>
                    ))}
                </nav>

                <DomainSettingsForm webDomain={webDomain} />

                <DomainRedirectsSection
                    webDomain={webDomain}
                    redirects={redirects}
                />

                <DomainProtectedFoldersSection
                    webDomain={webDomain}
                    protectedDirs={protectedDirs}
                />

                <DomainSftpSection webDomain={webDomain} sftp={sftp} />

                <DomainDangerSection webDomain={webDomain} />
            </div>
        </>
    );
}

Edit.layout = {
    breadcrumbs: [
        {
            title: 'Domains',
            href: domains.index(),
        },
    ],
};
