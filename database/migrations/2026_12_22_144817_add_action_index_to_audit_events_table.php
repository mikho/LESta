<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The audit log's action filter (a prefix match, newest first) read the whole table (audit A-55).
     */
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->index(['action', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex(['action', 'id']);
        });
    }
};
