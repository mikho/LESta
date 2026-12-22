<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Node admin grant holders must turn two-factor authentication on, like platform users
     * (App\Http\Middleware\EnforcesStaffSignIn). Those without it get the same grace as a new
     * one, from the day of this upgrade.
     */
    public function up(): void
    {
        DB::table('users')
            ->whereNull('two_factor_confirmed_at')
            ->whereNull('two_factor_grace_until')
            ->whereIn('id', DB::table('node_admin_grants')->select('user_id'))
            ->update(['two_factor_grace_until' => now()->addDays((int) config('auth.staff_two_factor_grace_days', 7))]);
    }

    public function down(): void
    {
        //
    }
};
