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
            throw new RuntimeException('Create the MIDA lifecycle schema before receipt revocation tombstones.');
        }
        if (! Schema::hasColumn('mida_process_lifecycles', 'revoked_receipts')) {
            Schema::table('mida_process_lifecycles', function (Blueprint $table): void {
                // Hashes of randomized ciphertext, never hashes of client names/queries.
                // No FK to any legacy/MyISAM table; stale provider turns need this fence.
                $table->longText('revoked_receipts')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('mida_process_lifecycles') || ! Schema::hasColumn('mida_process_lifecycles', 'revoked_receipts')) {
            return;
        }
        if (DB::table('mida_process_lifecycles')->whereNotNull('revoked_receipts')->where('revoked_receipts', '!=', '[]')->exists()) {
            throw new RuntimeException('Preserve MIDA receipt revocation tombstones; schema rollback would authorize stale receipts.');
        }
        Schema::table('mida_process_lifecycles', function (Blueprint $table): void {
            $table->dropColumn('revoked_receipts');
        });
    }
};
