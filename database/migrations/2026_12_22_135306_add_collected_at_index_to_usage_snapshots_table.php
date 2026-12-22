<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * metrics:rollup reads one month of readings at a time and metrics:prune deletes the oldest,
     * both by collected_at alone; the other indexes lead with the account or the resource.
     */
    public function up(): void
    {
        Schema::table('usage_snapshots', function (Blueprint $table) {
            $table->index('collected_at');
        });
    }

    public function down(): void
    {
        Schema::table('usage_snapshots', function (Blueprint $table) {
            $table->dropIndex(['collected_at']);
        });
    }
};
