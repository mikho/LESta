import { Link, usePage } from '@inertiajs/react';
import { edit } from '@/routes/security';

/**
 * Shown to a platform user who has not turned two-factor authentication on yet
 * (App\Http\Middleware\EnforcesStaffSignIn): until the deadline as a reminder, after it on the
 * security page, which is then the only page they reach.
 */
export function TwoFactorDeadlineBanner() {
    const { auth } = usePage().props;

    if (!auth.two_factor_deadline) {
        return null;
    }

    return (
        <div
            className="flex flex-wrap items-center justify-between gap-2 bg-amber-100 px-4 py-2 text-sm text-amber-950"
            data-test="two-factor-deadline-banner"
        >
            <span>
                {auth.two_factor_deadline.passed
                    ? 'Administrators must use two-factor authentication. Turn it on to use the panel.'
                    : `Administrators must use two-factor authentication. Turn it on before ${new Date(auth.two_factor_deadline.at).toLocaleDateString()}; after that it is required to use the panel.`}
            </span>
            <Link href={edit()} className="font-medium underline">
                Security settings
            </Link>
        </div>
    );
}
