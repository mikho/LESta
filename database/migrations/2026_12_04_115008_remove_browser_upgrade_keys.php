<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent upgrades are verified with an offline release key the node pins from the repository and
 * confirmed with a passkey, so the per-administrator upgrade keys the browser signed with go.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('node_agent_upgrades', function (Blueprint $table) {
            $table->dropConstrainedForeignId('next_key_id');
        });

        Schema::table('nodes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('upgrade_key_id');
        });

        Schema::dropIfExists('agent_upgrade_keys');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('agent_upgrade_keys', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 100);
            $table->string('public_key', 64)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('nodes', function (Blueprint $table) {
            $table->foreignId('upgrade_key_id')->nullable()->constrained('agent_upgrade_keys')->nullOnDelete();
        });

        Schema::table('node_agent_upgrades', function (Blueprint $table) {
            $table->foreignId('next_key_id')->nullable()->constrained('agent_upgrade_keys')->nullOnDelete();
        });
    }
};
