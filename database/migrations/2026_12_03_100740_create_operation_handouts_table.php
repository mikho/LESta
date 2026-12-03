<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every signed hand-out of an operation, by the operation ID the signer gave it. A signed result
     * names that ID, so a result counts only for the operation and node it was handed out for.
     */
    public function up(): void
    {
        Schema::create('operation_handouts', function (Blueprint $table) {
            $table->id();
            $table->char('operation_id', 32)->unique();
            $table->foreignId('provisioning_operation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_handouts');
    }
};
