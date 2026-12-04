import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import OperationConfirmationController from '@/actions/App/Http/Controllers/Nodes/OperationConfirmationController';
import PasskeyConfirm from '@/components/passkey-confirm';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import type { ConfirmOperation } from '@/types/ui';

export function operationLabel(operation: ConfirmOperation): string {
    return `${operation.capability} ${operation.operation}`;
}

/**
 * Opens when the panel records an operation the operation signer signs only after a passkey
 * confirmation (flash confirmOperation). Closing it leaves the operation waiting on the node page.
 */
export default function OperationConfirmation() {
    const [operation, setOperation] = useState<ConfirmOperation | null>(null);

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const data = flash?.confirmOperation as
                ConfirmOperation | undefined;

            if (data) {
                setOperation(data);
            }
        });
    }, []);

    return (
        <Dialog
            open={operation !== null}
            onOpenChange={(open) => !open && setOperation(null)}
        >
            <DialogContent>
                <DialogTitle>Confirm with a passkey</DialogTitle>
                <DialogDescription>
                    {operation && (
                        <>
                            The operation signer signs{' '}
                            <span className="font-mono">
                                {operationLabel(operation)}
                            </span>{' '}
                            only once an administrator confirms it with a
                            passkey it accepts. Until then it waits on the node
                            page.
                        </>
                    )}
                </DialogDescription>
                {operation && (
                    <PasskeyConfirm
                        routes={{
                            options: OperationConfirmationController.options(
                                operation.key,
                            ),
                            submit: OperationConfirmationController.store(
                                operation.key,
                            ),
                        }}
                        label="Confirm with a passkey"
                        onSuccess={() => setOperation(null)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
