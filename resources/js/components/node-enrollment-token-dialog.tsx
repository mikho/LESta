import { Form, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import NodeController from '@/actions/App/Http/Controllers/Nodes/NodeController';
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
import type { Node } from '@/types';

export function IssueEnrollmentTokenDialog({ node }: { node: Node }) {
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [token, setToken] = useState<string | null>(null);

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const issuedToken = flash?.enrollmentToken as string | undefined;

            if (issuedToken) {
                setToken(issuedToken);
            }
        });
    }, []);

    return (
        <>
            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogTrigger asChild>
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="issue-enrollment-token-button"
                    >
                        {node.enrollment_status === 'enrolled'
                            ? 'Rotate credential'
                            : 'Issue enrollment token'}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>
                        {node.enrollment_status === 'enrolled'
                            ? `Rotate ${node.name}'s credential?`
                            : 'Issue a new enrollment token?'}
                    </DialogTitle>
                    <DialogDescription>
                        {node.enrollment_status === 'enrolled' ? (
                            <>
                                {node.name} will stop authenticating immediately
                                and will not be able to heartbeat or report
                                anything back until you re-run the installer on
                                the node with the new token below. Use this if
                                you suspect its current credential has been
                                exposed.
                            </>
                        ) : (
                            <>
                                Any previously issued, unused token for{' '}
                                {node.name} will be invalidated. The new token
                                is shown once and cannot be recovered
                                afterwards.
                            </>
                        )}
                    </DialogDescription>

                    <Form
                        {...NodeController.issueEnrollmentToken.form(node)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setConfirmOpen(false)}
                    >
                        {({ processing }) => (
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>

                                <Button disabled={processing} asChild>
                                    <button
                                        type="submit"
                                        data-test="confirm-issue-enrollment-token-button"
                                    >
                                        {node.enrollment_status === 'enrolled'
                                            ? 'Rotate credential'
                                            : 'Issue token'}
                                    </button>
                                </Button>
                            </DialogFooter>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={token !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setToken(null);
                    }
                }}
            >
                <DialogContent data-test="enrollment-token-dialog">
                    <DialogTitle>Enrollment token</DialogTitle>
                    <DialogDescription>
                        Copy this token now; it will not be shown again.
                    </DialogDescription>

                    <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs break-all whitespace-pre-wrap">
                        {token}
                    </pre>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button data-test="dismiss-enrollment-token-button">
                                Done
                            </Button>
                        </DialogClose>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
