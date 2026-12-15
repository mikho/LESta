import type { Handoff } from '@/lib/handoff';
import type { ProvisioningStatus, SuspensionSource } from './domains';

export type MailAccount = {
    uuid: string;
    local_part: string;
    quota_mb: number | null;
    forward_to: string | null;
    forward_only: boolean;
    autoreply_enabled: boolean;
    autoreply_message: string | null;
    spam_sensitivity: 'off' | 'low' | 'medium' | 'high';
    spam_allow: string[];
    spam_block: string[];
    suspended_at: string | null;
    suspension_source: SuspensionSource | null;
};

export type MailDomain = {
    uuid: string;
    domain: string;
    antivirus_enabled: boolean;
    antispam_enabled: boolean;
    /** Whether the domain's server has the scanner; both are optional on a server. */
    antivirus_available: boolean;
    antispam_available: boolean;
    dkim_enabled: boolean;
    dkim_selector?: string;
    dkim_selector_activated_at?: string | null;
    catchall_email?: string | null;
    /** False until the account has shown it controls the name; mail is off until then. */
    verified: boolean;
    /** The TXT record to add, on the edit page of an unverified domain. */
    verification_record?: { name: string; value: string } | null;
    suspended_at: string | null;
    suspension_source: SuspensionSource | null;
    provisioning_status: ProvisioningStatus | null;
    provisioning_error?: string | null;
    provisioning_updated_at?: string | null;
    accounts_count?: number;
    accounts?: MailAccount[];
};

/**
 * The response shape of MailAccountController::openWebmail(), a plain JSON endpoint (never an
 * Inertia visit): the destination is the node's own mail hostname, an origin entirely outside
 * this app's own Inertia protocol.
 */
export type WebmailSessionResponse = Handoff;
