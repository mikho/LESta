<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The node credential is looked up on every agent request; the three logs are pruned and
     * listed by age.
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->index('node_credential_hash');
        });

        foreach (['operation_handouts', 'webhook_deliveries', 'audit_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropIndex(['node_credential_hash']);
        });

        foreach (['operation_handouts', 'webhook_deliveries', 'audit_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['created_at']);
            });
        }
    }
};
