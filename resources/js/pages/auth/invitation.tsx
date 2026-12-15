import { Form, Head, Link } from '@inertiajs/react';
import InvitationController from '@/actions/App/Http/Controllers/Memberships/InvitationController';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login, logout } from '@/routes';

type Props = {
    token: string;
    state: 'invalid' | 'accept' | 'wrong_user' | 'sign_in' | 'register';
    invitation: {
        account_name: string;
        role_name: string;
        inviter_name: string | null;
        name: string;
        email: string;
        expires_at: string;
    } | null;
    passwordRules: string;
};

export default function Invitation({
    token,
    state,
    invitation,
    passwordRules,
}: Props) {
    if (state === 'invalid' || invitation === null) {
        return (
            <>
                <Head title="Invitation" />
                <p
                    className="text-center text-sm text-muted-foreground"
                    data-test="invitation-invalid"
                >
                    This invitation is no longer valid. It may have been
                    accepted, withdrawn or have expired. Ask the person who
                    invited you for a new one.
                </p>
            </>
        );
    }

    return (
        <>
            <Head title="Invitation" />

            <div className="grid gap-6">
                <p className="text-center text-sm">
                    {invitation.inviter_name ?? 'An administrator'} invites{' '}
                    <span className="font-medium">{invitation.email}</span> to
                    the hosting account{' '}
                    <span className="font-medium">
                        {invitation.account_name}
                    </span>{' '}
                    as {invitation.role_name}. The invitation is valid until{' '}
                    {new Date(invitation.expires_at).toLocaleDateString()}.
                </p>

                {state === 'accept' && (
                    <Form {...InvitationController.accept.form(token)}>
                        {({ processing, errors }) => (
                            <div className="grid gap-2">
                                <Button
                                    type="submit"
                                    className="w-full"
                                    disabled={processing}
                                    data-test="accept-invitation-button"
                                >
                                    {processing && <Spinner />}
                                    Accept and join
                                </Button>
                                <InputError message={errors.invitation} />
                            </div>
                        )}
                    </Form>
                )}

                {state === 'wrong_user' && (
                    <div className="grid gap-4 text-center text-sm text-muted-foreground">
                        <p data-test="invitation-wrong-user">
                            You are signed in with another address. Sign out and
                            open the link again to accept as {invitation.email}.
                        </p>
                        <Button variant="outline" asChild>
                            <Link href={logout()} as="button">
                                Sign out
                            </Link>
                        </Button>
                    </div>
                )}

                {state === 'sign_in' && (
                    <Button asChild data-test="invitation-sign-in">
                        <Link href={login()}>Sign in to accept</Link>
                    </Button>
                )}

                {state === 'register' && (
                    <Form
                        {...InvitationController.accept.form(token)}
                        resetOnError={['password', 'password_confirmation']}
                    >
                        {({ processing, errors }) => (
                            <div className="grid gap-6">
                                <p className="text-sm text-muted-foreground">
                                    Choose a password to create your login and
                                    join the account.
                                </p>

                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        autoComplete="name"
                                        required
                                        defaultValue={invitation.name}
                                    />
                                    <InputError message={errors.name} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password">Password</Label>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        autoComplete="new-password"
                                        required
                                        passwordrules={passwordRules}
                                    />
                                    <InputError message={errors.password} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password_confirmation">
                                        Confirm password
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        autoComplete="new-password"
                                        required
                                        passwordrules={passwordRules}
                                    />
                                    <InputError message={errors.invitation} />
                                </div>

                                <Button
                                    type="submit"
                                    className="w-full"
                                    disabled={processing}
                                    data-test="accept-invitation-button"
                                >
                                    {processing && <Spinner />}
                                    Create login and join
                                </Button>
                            </div>
                        )}
                    </Form>
                )}
            </div>
        </>
    );
}

Invitation.layout = {
    title: 'You are invited',
    description: 'Join a hosting account',
};
