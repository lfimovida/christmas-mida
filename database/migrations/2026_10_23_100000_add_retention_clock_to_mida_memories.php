<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('MIDA retention requires MySQL/MariaDB row triggers.');
        }
        // DDL is not transactional, including on MyISAM. Persist the original
        // deployment instant before ALTER/backfill so interrupted runs resume it.
        if (! Schema::hasTable('mida_memory_retention_state')) {
            Schema::create('mida_memory_retention_state', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->unsignedTinyInteger('id')->primary();
                $table->dateTime('deployed_at'); // UTC, independent of session timezone.
                $table->boolean('ready')->default(false);
            });
        }
        DB::table('mida_memory_retention_state')->insertOrIgnore([
            'id' => 1, 'deployed_at' => DB::raw('UTC_TIMESTAMP()'), 'ready' => false,
        ]);
        if (! Schema::hasColumn('mida_memories', 'retention_started_at')) {
            Schema::table('mida_memories', function (Blueprint $table): void {
                $table->dateTime('retention_started_at')->nullable()->comment('UTC: last content change or one-time legacy deploy origin');
            });
        }

        // Protect every writer, including Query Builder and pre-deploy workers.
        // Binary comparisons catch case/whitespace changes under CI collations.
        // Never drop/recreate an installed trigger: that opens a writer gap.
        $triggers = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())->pluck('TRIGGER_NAME')->all();
        if (! in_array('mida_memory_retention_insert', $triggers, true)) {
            DB::unprepared('CREATE TRIGGER mida_memory_retention_insert BEFORE INSERT ON mida_memories FOR EACH ROW
                SET NEW.retention_started_at = COALESCE(NEW.retention_started_at, UTC_TIMESTAMP())');
        }
        if (! in_array('mida_memory_retention_update', $triggers, true)) {
            DB::unprepared('CREATE TRIGGER mida_memory_retention_update BEFORE UPDATE ON mida_memories FOR EACH ROW
                BEGIN
                    IF NOT (OLD.user_id <=> NEW.user_id)
                        OR NOT (BINARY OLD.`key` <=> BINARY NEW.`key`)
                        OR NOT (BINARY OLD.`value` <=> BINARY NEW.`value`) THEN
                        SET NEW.retention_started_at = UTC_TIMESTAMP();
                    ELSE
                        SET NEW.retention_started_at = COALESCE(OLD.retention_started_at, NEW.retention_started_at);
                    END IF;
                END');
        }

        // Historic updated_at includes recalls; even equality with created_at
        // cannot prove content origin. Only an independent clock is preserved.
        DB::table('mida_memories')->whereNull('retention_started_at')->update([
            'retention_started_at' => DB::table('mida_memory_retention_state')->where('id', 1)->value('deployed_at'),
        ]);
        DB::table('mida_memory_retention_state')->where('id', 1)->update(['ready' => true]);
    }

    public function down(): void
    {
        // Application rollback keeps populated schema: re-running up must never
        // grant the same legacy rows another 90 days. Empty installations can
        // still complete the repository's migrate/rollback/migrate round trip.
        if (Schema::hasTable('mida_memories') && DB::table('mida_memories')->exists()) {
            throw new RuntimeException('Preserve MIDA retention origins and triggers; disable pruning before application rollback.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS mida_memory_retention_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS mida_memory_retention_update');
        if (Schema::hasColumn('mida_memories', 'retention_started_at')) {
            Schema::table('mida_memories', fn (Blueprint $table) => $table->dropColumn('retention_started_at'));
        }
        Schema::dropIfExists('mida_memory_retention_state');
    }
};
