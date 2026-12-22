<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A TEXT column holds 65,535 bytes, and the agent's capped output plus its truncation note
     * came to 65,553: one such row failed the node's whole history batch, again on every resend.
     */
    public function up(): void
    {
        Schema::table('cron_job_executions', function (Blueprint $table) {
            $table->mediumText('output')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cron_job_executions', function (Blueprint $table) {
            $table->text('output')->change();
        });
    }
};
