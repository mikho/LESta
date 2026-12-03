<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The public half of the key the node's appliers sign every result with (hex), sent at
     * enrollment. A node without one has every result dropped until it enrolls again.
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->char('result_public_key', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('result_public_key');
        });
    }
};
