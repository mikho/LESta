import { router, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasskeyItem from '@/components/passkey-item';
import PasskeyRegistration from '@/components/passkey-register';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
    canManageSignerPasskeys?: boolean;
    signerReachable?: boolean;
};

const EmptyState = () => {
    return (
        <div className="p-8 text-center">
            <div className="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-muted">
                <KeyRound className="h-7 w-7 text-muted-foreground" />
            </div>
            <p className="font-medium">No passkeys yet</p>
            <p className="mt-1 text-sm text-muted-foreground">
                Add a passkey to sign in without a password
            </p>
        </div>
    );
};

export default function ManagePasskeys(props: Props) {
    const passkeys = props.passkeys ?? [];
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const manageSigner = props.canManageSignerPasskeys ?? false;

    const handleDelete = (id: number, onError: () => void) => {
        router.delete(destroy.url(id), {
            preserveScroll: true,
            onError,
        });
    };

    const handleRegisterSuccess = () => {
        router.reload();
    };

    if (!(props.canManagePasskeys ?? false)) {
        return null;
    }

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title="Passkeys"
                description="Manage your passkeys for passwordless sign-in"
            />

            <div className="overflow-hidden rounded-lg border border-border">
                {passkeys.length > 0 ? (
                    passkeys.map((passkey) => (
                        <PasskeyItem
                            key={passkey.id}
                            passkey={passkey}
                            onDelete={handleDelete}
                            manageSigner={
                                manageSigner && (props.signerReachable ?? false)
                            }
                        />
                    ))
                ) : (
                    <EmptyState />
                )}
            </div>

            <InputError message={errors?.passkey} />

            {manageSigner &&
                (props.signerReachable ? (
                    !passkeys.some((passkey) => passkey.on_signer) && (
                        <p className="text-sm text-muted-foreground">
                            The operation signer accepts none of your passkeys.
                            The first one goes on from the panel server&apos;s
                            shell: run{' '}
                            <code>
                                php artisan lesta:passkey:export PASSKEY_ID
                            </code>{' '}
                            as the panel user and pass the file to{' '}
                            <code>lesta-signer passkey add FILE</code> as root.
                            Further ones can be added here, confirmed with one
                            the signer already accepts.
                        </p>
                    )
                ) : (
                    <InputError message="The operation signer is not reachable, so its passkeys cannot be shown or changed." />
                ))}

            <PasskeyRegistration onSuccess={handleRegisterSuccess} />
        </div>
    );
}
