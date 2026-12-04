import type { Auth } from '@/types/auth';
import type { GeneratedTenantDatabasePassword } from '@/types/tenant-databases';
import type {
    ConfirmOperation,
    FlashToast,
    LegalDetails,
    SidebarAccount,
} from '@/types/ui';

declare module 'react' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            legal: LegalDetails;
            auth: Auth;
            sidebarAccount: SidebarAccount | null;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: FlashToast;
            confirmOperation?: ConfirmOperation;
            generatedPassword?: GeneratedTenantDatabasePassword;
            enrollmentToken?: string;
            createdToken?: string;
            createdWebhookSecret?: string;
        };
    }
}
