import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

type Props = {
    routes: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label: string;
    variant?: 'default' | 'outline' | 'destructive';
    onSuccess?: () => void;
};

/**
 * A button that answers a challenge from the operation signer with a passkey. The browser asks
 * for the passkey on the click itself, since Safari only allows it in a user gesture.
 */
export default function PasskeyConfirm({
    routes,
    label,
    variant = 'default',
    onSuccess,
}: Props) {
    const { verify, isLoading, error, isSupported } = usePasskeyVerify({
        routes: {
            options: routes.options.url,
            submit: routes.submit.url,
        },
        onSuccess: (response) => {
            onSuccess?.();
            router.visit(response.redirect ?? window.location.href, {
                preserveScroll: true,
            });
        },
    });

    if (!isSupported) {
        return (
            <InputError message="This browser cannot use passkeys, so it cannot confirm this." />
        );
    }

    return (
        <div className="grid gap-2">
            <Button
                type="button"
                variant={variant}
                onClick={verify}
                disabled={isLoading}
            >
                {isLoading ? <Spinner /> : <KeyRound className="h-4 w-4" />}
                {label}
            </Button>
            {error && <InputError message={error} />}
        </div>
    );
}
