import { Link, usePage } from '@inertiajs/react';
import LegalLayout, { Controller } from '@/layouts/legal-layout';
import { edit } from '@/routes/profile';

type Retention = {
    audit_events_days: number;
    operations_days: number;
    operation_data_hours: number;
    cron_executions_days: number;
};

export default function Privacy({ retention }: { retention: Retention }) {
    const { legal } = usePage().props;

    return (
        <LegalLayout title="Privacy policy">
            <Controller />

            <h2>What we collect and why</h2>
            <table>
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Purpose</th>
                        <th scope="col">Basis</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>
                            Name, email address, password (stored hashed),
                            two-factor and passkey credentials
                        </td>
                        <td>Creating and securing your sign-in</td>
                        <td>Contract</td>
                    </tr>
                    <tr>
                        <td>Time and IP address of your latest sign-ins</td>
                        <td>
                            Showing you recent activity so you can spot misuse
                        </td>
                        <td>Legitimate interest (security)</td>
                    </tr>
                    <tr>
                        <td>
                            Audit records: who did what, when, from which IP
                            address and browser, including sign-ins, failed
                            sign-ins and security changes
                        </td>
                        <td>Security, accountability and fault finding</td>
                        <td>Legitimate interest (security)</td>
                    </tr>
                    <tr>
                        <td>
                            Hosting data you create: domains, DNS, mail,
                            databases, files, backups, usage figures
                        </td>
                        <td>Providing the hosting service</td>
                        <td>Contract</td>
                    </tr>
                    <tr>
                        <td>Session cookie and your cookie choice</td>
                        <td>
                            Keeping you signed in and remembering your choice
                        </td>
                        <td>Strictly necessary</td>
                    </tr>
                    <tr>
                        <td>Theme and sidebar preference</td>
                        <td>Remembering your display choices</td>
                        <td>Consent</td>
                    </tr>
                </tbody>
            </table>
            <p>
                We do not collect anything else. We do not use analytics,
                advertising or tracking services, and the panel loads no
                third-party scripts, fonts or images.
            </p>

            <h2>Sharing</h2>
            <p>
                Data is processed on the servers that run your hosting. Your
                hosting provider (the reseller or administrator of your account)
                can see your account data. We do not sell personal data.
                Transactional emails (sign-in verification, password reset,
                invitations, notices of security changes) are sent through the
                mail service configured for this panel.
            </p>

            <h2>How long we keep it</h2>
            <p>
                Hosting data is kept while the hosting account exists. When a
                hosting account is deleted, its domains, mailboxes, databases,
                files and backups on our servers are deleted with it, and so is
                the login of every member who has no other account here. When
                you delete your own login, your sessions, passkeys and API
                tokens go with it.
            </p>
            <p>
                Some records are kept for a fixed time and then removed
                automatically: audit records (who did what, when, from which IP
                address and browser, including sign-ins) for{' '}
                {retention.audit_events_days} days; the record of each change
                sent to a server for {retention.operations_days} days; file
                contents and log lines you opened in the panel for{' '}
                {retention.operation_data_hours} hours; the output of scheduled
                jobs for {retention.cron_executions_days} days. Audit records
                can remain after a login is deleted; they then identify the
                person by an internal number, and by the email address where an
                event recorded one (an invitation, a removed member, a changed
                address). Backups of whole servers expire according to the
                provider's own retention.
            </p>

            <h2>Your rights</h2>
            <p>
                You can ask for access to, correction or deletion of your data,
                object to processing, and complain to your data protection
                authority. You can delete your account yourself on your{' '}
                <Link href={edit()} className="underline underline-offset-4">
                    profile page
                </Link>
                , or write to{' '}
                {legal.privacy_email ? (
                    <a
                        href={`mailto:${legal.privacy_email}`}
                        className="underline underline-offset-4"
                    >
                        {legal.privacy_email}
                    </a>
                ) : (
                    'the contact address (not configured)'
                )}{' '}
                to make a request.
            </p>

            <h2>Children</h2>
            <p>
                The panel is for adults only. Accounts are created by
                administrators and invitations, and we do not knowingly collect
                data from anyone under 18. If you believe a child has an
                account, contact us and we will delete it.
            </p>
        </LegalLayout>
    );
}
