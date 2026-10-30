<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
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
 * While the ALTER waits for its metadata lock every new reader of the table
 * queues behind it, so each attempt waits at most 5 s, three times, and only
 * a lock-wait timeout (1205) is retried.
 *
 * Fail-soft in production only: the entrypoint runs `migrate` under `set -e`,
 * so a throw there would stop prod booting over a tiny optional conversion.
 * In production a failure goes to GlitchTip and the VH revision keeps refusing
 * (fail-closed, today's behaviour); everywhere else (tests, DEV, stagings) it
 * throws so the failure is seen. Recovery after a prod failure — down() is a
 * no-op, so this just re-runs up():
 *   php artisan migrate:refresh --path=database/migrations/2026_10_30_090000_convert_general_settings_to_innodb.php --force
 */
return new class extends Migration
{
    public string $table = 'general_settings';

    public int $lockWaitSeconds = 5;

    public int $maxAttempts = 3;

    public int $attempts = 0;

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $engine = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $this->table)
            ->value('ENGINE');
        if ($engine === null || strcasecmp((string) $engine, 'InnoDB') === 0) {
            return;
        }

        $previousTimeout = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS t')->t;
        try {
            DB::statement('SET SESSION lock_wait_timeout = '.$this->lockWaitSeconds);
            while (true) {
                $this->attempts++;
                try {
                    DB::statement('ALTER TABLE `'.$this->table.'` ENGINE=InnoDB');
                    break;
                } catch (QueryException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1205 || $this->attempts >= $this->maxAttempts) {
                        throw $e;
                    }
                }
            }
            Log::info('LF-1543: '.$this->table.' converted from '.$engine.' to InnoDB.');
        } catch (\Throwable $e) {
            if (! app()->isProduction()) {
                throw $e;
            }
            report($e);
            Log::error('LF-1543: could not convert '.$this->table.' to InnoDB; the VH revision stays refused.', [
                'engine' => $engine,
                'attempts' => $this->attempts,
                'error' => $e->getMessage(),
            ]);
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = '.(int) $previousTimeout);
        }
    }

    public function down(): void
    {
        // Deliberate no-op: going back to MyISAM would only re-break the VH
        // revision, and it lets `migrate:refresh --path=…` re-run up().
    }
};
