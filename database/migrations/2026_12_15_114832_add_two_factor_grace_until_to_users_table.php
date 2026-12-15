<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('two_factor_grace_until')->nullable()->after('two_factor_confirmed_at');
        });

        // Platform users without two-factor authentication get the same grace as a new one, from
        // the day of this upgrade (App\Http\Middleware\EnforcesStaffSignIn).
        DB::table('users')
            ->whereNull('two_factor_confirmed_at')
            ->whereIn('id', DB::table('memberships')->whereNull('account_id')->select('user_id'))
            ->update(['two_factor_grace_until' => now()->addDays((int) config('auth.staff_two_factor_grace_days', 7))]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_grace_until');
        });
    }
};
