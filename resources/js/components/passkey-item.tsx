import { KeyRound, Trash2 } from 'lucide-react';
import { useState } from 'react';
import SignerPasskeyController from '@/actions/App/Http/Controllers/Settings/SignerPasskeyController';
import PasskeyConfirm from '@/components/passkey-confirm';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import type { Passkey } from '@/types/auth';

type Props = {
    passkey: Passkey;
    onDelete: (id: number, onError: () => void) => void;
    manageSigner?: boolean;
};

export default function PasskeyItem({
    passkey,
    onDelete,
    manageSigner = false,
}: Props) {
    const change = passkey.on_signer ? 'remove' : 'add';
    const [isDeleting, setIsDeleting] = useState(false);

    const handleDelete = () => {
        setIsDeleting(true);
        onDelete(passkey.id, () => setIsDeleting(false));
    };

    return (
        <div className="flex items-center justify-between border-b p-4 last:border-b-0">
            <div className="flex items-center gap-4">
                <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-muted">
                    <KeyRound className="h-5 w-5 text-muted-foreground" />
                </div>
                <div className="space-y-1">
                    <div className="flex items-center gap-2.5">
                        <p className="font-medium tracking-tight">
                            {passkey.name}
                        </p>
                        {passkey.authenticator && (
                            <span className="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-0.5 text-xs font-medium tracking-wide text-muted-foreground uppercase ring-1 ring-border ring-inset">
                                {passkey.authenticator}
                            </span>
                        )}
                        {passkey.on_signer && (
                            <span className="inline-flex items-center rounded-md bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">
                                Confirms operations
                            </span>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Added {passkey.created_at_diff}
                        {passkey.last_used_at_diff && (
                            <>
                                <span className="mx-1 text-muted-foreground/50">
                                    /
                                </span>
                                Last used {passkey.last_used_at_diff}
                            </>
                        )}
                    </p>
                </div>
            </div>

            <div className="flex items-center gap-2">
                {manageSigner && (
                    <Dialog>
                        <DialogTrigger asChild>
                            <Button variant="outline" size="sm">
                                {passkey.on_signer
                                    ? 'Remove from signer'
                                    : 'Add to signer'}
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogTitle>
                                {passkey.on_signer
                                    ? 'Remove from the operation signer'
                                    : 'Add to the operation signer'}
                            </DialogTitle>
                            <DialogDescription>
                                {passkey.on_signer
                                    ? `The operation signer will no longer accept "${passkey.name}" to confirm operations.`
                                    : `The operation signer will accept "${passkey.name}" to confirm operations.`}{' '}
                                Confirm the change with a passkey it already
                                accepts.
                            </DialogDescription>
                            <PasskeyConfirm
                                routes={{
                                    options: SignerPasskeyController.options({
                                        passkey: passkey.id,
                                        change,
                                    }),
                                    submit: SignerPasskeyController.store({
                                        passkey: passkey.id,
                                        change,
                                    }),
                                }}
                                label="Confirm with a passkey"
                                variant={
                                    passkey.on_signer
                                        ? 'destructive'
                                        : 'default'
                                }
                            />
                        </DialogContent>
                    </Dialog>
                )}
                <Dialog>
                    <DialogTrigger asChild>
                        <Button
                            variant="ghost"
                            size="sm"
                            className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                        >
                            <Trash2 className="h-4 w-4" />
                            <span className="sr-only">Remove</span>
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogTitle>Remove passkey</DialogTitle>
                        <DialogDescription>
                            Are you sure you want to remove the "{passkey.name}"
                            passkey? You will no longer be able to use it to
                            sign in.
                        </DialogDescription>
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="secondary">Cancel</Button>
                            </DialogClose>
                            <Button
                                variant="destructive"
                                onClick={handleDelete}
                                disabled={isDeleting}
                            >
                                {isDeleting ? 'Removing...' : 'Remove passkey'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>
        </div>
    );
}
