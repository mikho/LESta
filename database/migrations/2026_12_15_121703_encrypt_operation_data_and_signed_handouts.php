<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a node read back (file contents, log lines) and a passkey-confirmed signature (which
     * carries the signed payload, restore keys included) were stored in clear. Both columns get the
     * `encrypted:array` cast; a JSON column cannot hold an encrypted string, so they become text.
     * Crypt::encryptString(), not encrypt(): the cast encrypts without serializing.
     */
    private const COLUMNS = ['provisioning_operations' => 'data', 'operation_handouts' => 'signed'];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->longText($column)->nullable()->change();
            });

            DB::table($table)->whereNotNull($column)->orderBy('id')->chunkById(200, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update([$column => Crypt::encryptString($row->{$column})]);
                }
            });
        }

        Schema::table('cron_job_executions', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('cron_job_executions', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        foreach (self::COLUMNS as $table => $column) {
            DB::table($table)->whereNotNull($column)->orderBy('id')->chunkById(200, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update([$column => Crypt::decryptString($row->{$column})]);
                }
            });

            Schema::table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->json($column)->nullable()->change();
            });
        }
    }
};
