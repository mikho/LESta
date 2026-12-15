<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row that every audit write locks: `hash` is the newest event's hash (the next event's
     * parent), `anchor_hash` the hash of the last event removed by retention (the oldest remaining
     * event's parent; null while nothing has been removed).
     */
    public function up(): void
    {
        Schema::create('audit_chain_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('hash', 64)->nullable();
            $table->string('anchor_hash', 64)->nullable();
        });

        DB::table('audit_chain_head')->insert([
            'id' => 1,
            'hash' => DB::table('audit_events')->orderByDesc('id')->value('hash'),
            'anchor_hash' => DB::table('audit_events')->orderBy('id')->value('previous_hash'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_head');
    }
};
