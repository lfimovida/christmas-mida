<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * LF-1543 — prod (and DEV, a prod dump) still have general_settings as MyISAM,
 * and the VH Euribor revision (GeneralSetting::setValue + the dynamic-settings
 * proposal) refuses to run without a transactional table: it locks the row
 * FOR UPDATE and bumps vh_euribor_revision inside a transaction.
 *
 * Idempotent: a table that is already InnoDB (every fresh install) is left
 * untouched. The table has no FULLTEXT/SPATIAL index; its UNIQUE(`key`) is
 * MariaDB's long-unique HASH on MyISAM (1020 bytes > MyISAM's 1000), which
 * InnoDB stores as a normal BTREE unique — MariaDB does that on the ALTER.
 *
 * Fail-soft on purpose: the entrypoint runs `migrate` under `set -e`, so a
 * throw here would stop prod booting over a tiny optional conversion. If the
 * ALTER fails, the error goes to GlitchTip and the VH revision keeps refusing
 * (fail-closed), which is exactly today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $engine = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'general_settings')
            ->value('ENGINE');
        if ($engine === null || strcasecmp((string) $engine, 'InnoDB') === 0) {
            return;
        }

        $previousTimeout = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS t')->t;
        try {
            // Never hang the deploy behind a long reader: give up after 30 s.
            DB::statement('SET SESSION lock_wait_timeout = 30');
            DB::statement('ALTER TABLE `general_settings` ENGINE=InnoDB');
            Log::info('LF-1543: general_settings converted from '.$engine.' to InnoDB.');
        } catch (\Throwable $e) {
            report($e);
            Log::error('LF-1543: could not convert general_settings to InnoDB; the VH revision stays refused.', [
                'engine' => $engine,
                'error' => $e->getMessage(),
            ]);
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = '.(int) $previousTimeout);
        }
    }

    public function down(): void
    {
        // Deliberate no-op: going back to MyISAM would only re-break the VH
        // revision; InnoDB is correct for the old code as well.
    }
};
