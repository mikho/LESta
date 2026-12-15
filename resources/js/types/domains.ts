export type SslMode = 'none' | 'manual' | 'lets_encrypt';

export type WebServer = 'nginx' | 'apache';

export type PhpVersion = '8.1' | '8.2' | '8.3' | '8.4' | '8.5';

export type SuspensionSource = 'manual' | 'cascade' | 'reseller' | 'provider';

export type ProvisioningStatus =
    | 'pending'
    | 'dispatched'
    | 'applied'
    | 'already_applied'
    | 'rejected'
    | 'failed'
    | 'degraded';

export type WebDomainAlias = string;

export type WebDomain = {
    uuid: string;
    domain: string;
    aliases: WebDomainAlias[];
    web_template: string;
    web_server: WebServer;
    php_version: PhpVersion | null;
    php_versions: PhpVersion[];
    ssl_mode: SslMode;
    waf_mode: 'off' | 'detect' | 'block';
    waf_excluded_rules: number[];
    waf_preset:
        'none' | 'wordpress' | 'drupal' | 'nextcloud' | 'dokuwiki' | 'xenforo';
    hotlink_protection: boolean;
    hotlink_allowed_hosts: string[];
    certificate_issued_at: string | null;
    certificate_expires_at: string | null;
    last_certificate_error: string | null;
    suspended_at: string | null;
    suspension_source: SuspensionSource | null;
    provisioning_status: ProvisioningStatus | null;
    provisioning_error?: string | null;
    provisioning_updated_at?: string | null;
};

export type SftpAccess = {
    identityUuid: string | null;
    username: string;
    hasSshPublicKey: boolean;
};
