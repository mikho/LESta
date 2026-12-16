<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a certificate order stands between two runs of IssueAcmeCertificate, encrypted: the
     * job no longer waits inside a worker, it puts itself back in the queue and reads this.
     */
    public function up(): void
    {
        Schema::table('web_domains', function (Blueprint $table) {
            $table->text('acme_order_state')->nullable()->after('last_certificate_error');
        });
    }

    public function down(): void
    {
        Schema::table('web_domains', function (Blueprint $table) {
            $table->dropColumn('acme_order_state');
        });
    }
};
