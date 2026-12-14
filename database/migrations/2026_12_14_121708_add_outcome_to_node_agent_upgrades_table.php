<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agent upgrade stays only when the new version confirms itself by accepting the panel's signed
 * probe; otherwise the node rolls it back. These record the probe and how the upgrade ended.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('node_agent_upgrades', function (Blueprint $table) {
            $table->timestamp('probe_requested_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('node_agent_upgrades', function (Blueprint $table) {
            $table->dropColumn(['probe_requested_at', 'confirmed_at', 'rolled_back_at']);
        });
    }
};
