<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a domain whose certificate order failed may be tried again. The wait was measured from
     * updated_at, which any save moves; a domain changed every few hours never renewed.
     * Domains with an error now wait as long as they would have from their last save.
     */
    public function up(): void
    {
        Schema::table('web_domains', function (Blueprint $table) {
            $table->timestamp('certificate_retry_at')->nullable()->after('last_certificate_error');
        });

        DB::table('web_domains')
            ->whereNotNull('last_certificate_error')
            ->whereNotNull('updated_at')
            ->orderBy('id')
            ->each(fn (object $domain) => DB::table('web_domains')->where('id', $domain->id)->update([
                'certificate_retry_at' => Carbon::parse($domain->updated_at)->addHours((int) config('acme.retry_after_hours', 6)),
            ]));
    }

    public function down(): void
    {
        Schema::table('web_domains', function (Blueprint $table) {
            $table->dropColumn('certificate_retry_at');
        });
    }
};
