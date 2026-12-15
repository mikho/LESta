export type Redirect = {
    uuid: string;
    source: string;
    target: string;
    status: 301 | 302;
    prefix: boolean;
};

export type ProtectedDir = {
    uuid: string;
    path: string;
    realm: string;
    users: { uuid: string; username: string }[];
};
