<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An operation the signer signs only with an administrator's passkey confirmation waits until
     * one confirms it. The signature that confirmation produced is kept on its hand-out and handed
     * out as it is until it expires, since the signer will not sign the operation again without a
     * new confirmation.
     */
    public function up(): void
    {
        Schema::table('provisioning_operations', function (Blueprint $table) {
            $table->boolean('confirmation_required')->default(false);
        });

        Schema::table('operation_handouts', function (Blueprint $table) {
            $table->json('signed')->nullable();
            $table->string('confirmed_by', 32)->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operation_handouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmed_by_user_id');
            $table->dropColumn(['signed', 'confirmed_by', 'delivered_at']);
        });

        Schema::table('provisioning_operations', function (Blueprint $table) {
            $table->dropColumn('confirmation_required');
        });
    }
};
