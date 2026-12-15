export type Part = 'files' | 'databases' | 'mail';

export type Backup = {
    uuid: string;
    label: string | null;
    kind: 'manual' | 'scheduled' | 'before_restore' | 'imported';
    node: string;
    status: 'running' | 'ready' | 'failed';
    error: string | null;
    parts: Part[];
    size_bytes: number | null;
    skipped: string[];
    download: {
        status: 'pending' | 'ready' | 'failed';
        size_bytes: number;
        expires_at: string;
        error: string | null;
        url: string | null;
    } | null;
    remote: {
        status: 'copying' | 'copied' | 'failed';
        key: string | null;
        at: string | null;
        error: string | null;
    } | null;
    created_at: string | null;
    restore: {
        status: 'running' | 'applied' | 'failed';
        at: string | null;
        restored: Part[];
        skipped: string[];
        error: string | null;
    } | null;
};

export type NodeInfo = {
    uuid: string;
    name: string;
    parts: Part[];
    counts: Record<Part, number>;
    can_back_up: boolean;
};

export type Schedule = {
    frequency: 'off' | 'daily' | 'weekly';
    parts: Part[];
    next_run_at: string | null;
    last_run_at: string | null;
    last_message: string | null;
};

export type Destination = {
    enabled: boolean;
    endpoint: string;
    region: string;
    bucket: string;
    prefix: string;
    has_keys: boolean;
};
