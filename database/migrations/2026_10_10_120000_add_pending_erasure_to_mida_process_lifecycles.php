<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_process_lifecycles')) {
            throw new RuntimeException('Create the MIDA lifecycle schema before adding pending erasures.');
        }
        if (Schema::hasColumn('mida_process_lifecycles', 'pending_erasure')) {
            return;
        }
        Schema::table('mida_process_lifecycles', function (Blueprint $table) {
            // Only technical IDs, versions and a source fingerprint; never source text.
            $table->longText('pending_erasure')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('mida_process_lifecycles') || ! Schema::hasColumn('mida_process_lifecycles', 'pending_erasure')) {
            return;
        }
        if (DB::table('mida_process_lifecycles')->whereNotNull('pending_erasure')->exists()) {
            throw new RuntimeException('Resolve pending MIDA erasures before schema rollback.');
        }
        Schema::table('mida_process_lifecycles', function (Blueprint $table) {
            $table->dropColumn('pending_erasure');
        });
    }
};
