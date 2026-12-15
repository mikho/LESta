<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Proof of control for a mail domain. The domains that exist already keep working: they are
     * marked verified from their creation date, and a provider reviews them by hand.
     */
    public function up(): void
    {
        Schema::table('mail_domains', function (Blueprint $table) {
            $table->string('verification_token', 64)->nullable()->after('catchall_email');
            $table->timestamp('verified_at')->nullable()->after('verification_token');
        });

        DB::table('mail_domains')->update(['verified_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('mail_domains', function (Blueprint $table) {
            $table->dropColumn(['verification_token', 'verified_at']);
        });
    }
};
