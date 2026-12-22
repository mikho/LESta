<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Null for an event hashed with plain SHA-256 before 2026-12-22; 2 for one keyed with
     * AuditEvent::chainKeys(), covering its time and account as well (audit A-20).
     */
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->unsignedTinyInteger('chain_version')->nullable()->after('hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropColumn('chain_version');
        });
    }
};
