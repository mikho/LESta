export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    pending_email: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    is_provider_admin: boolean;
    has_node_admin_grants: boolean;
    has_any_account_membership: boolean;
    can_use_api_tokens: boolean;
    can_view_audit_log: boolean;
    can_use_webhooks: boolean;
    impersonating: { admin_name: string } | null;
    two_factor_deadline: { at: string; passed: boolean } | null;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
    on_signer?: boolean | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
