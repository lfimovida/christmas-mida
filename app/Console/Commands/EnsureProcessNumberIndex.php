<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Makes sure `proposals.number` really carries its UNIQUE index — and says so
 * out loud, every day, while it does not.
 *
 * The index is not cosmetic. Since LF-100095 the number is the `[LF-n]` token in
 * the subject of every email to a bank, and it is what the reply will be matched
 * against. A repeated number means a bank's FINE resolves to two processes and
 * lands in the wrong client's file.
 *
 * The migration that introduces the index cannot create it when duplicates
 * already exist, and it must not throw — production migrates by hand on a live
 * system and the container migrates on every boot, so a throw is a crash loop.
 * But returning quietly made the migration count as *done*: the row was written,
 * no later boot retried, and the only trace that the guarantee was missing was a
 * single `Log::error` scrolling past on deploy day.
 *
 * This command is the retry. It is idempotent, safe to run at any time, and
 * scheduled daily, so the index appears by itself the day a human reconciles the
 * duplicates — and until then the problem is restated in the log every morning
 * instead of being forgotten.
 */
class EnsureProcessNumberIndex extends Command
{
    protected $signature = 'bancos:indice-numero-processo {--quiet-when-ok : Não escrever nada quando o índice já existe}';

    protected $description = 'Garante o índice único em proposals.number (o token [LF-n] depende dele) e avisa enquanto não for possível.';

    public const INDEX_NAME = 'proposals_number_unique';

    public function handle(): int
    {
        if (!Schema::hasTable('proposals') || !Schema::hasColumn('proposals', 'number')) {
            $this->warn('Tabela ou coluna ainda não existem — nada a fazer.');

            return self::SUCCESS;
        }

        if (self::indexExists()) {
            if (!$this->option('quiet-when-ok')) {
                $this->info('Índice único em proposals.number: presente.');
            }

            return self::SUCCESS;
        }

        // Same normalisation the migration does: '' is not a number to this
        // application, but it is a value to MySQL, so two blanks would block the
        // index while naming nothing.
        $blanks = DB::table('proposals')->where('number', '')->update(['number' => null]);
        if ($blanks > 0) {
            $this->line("Normalizados {$blanks} número(s) vazio(s) para NULL.");
        }

        $duplicates = DB::table('proposals')
            ->select('number', DB::raw('COUNT(*) as total'))
            ->whereNotNull('number')
            ->groupBy('number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('total', 'number');

        if ($duplicates->isNotEmpty()) {
            $message = 'proposals.number continua com duplicados, por isso o índice único NÃO existe. '
                . 'Enquanto assim for, o token [LF-n] de um email a um banco resolve para mais do que um '
                . 'processo e uma FINE recebida pode ser associada ao cliente errado. '
                . 'Números repetidos: ' . $duplicates->keys()->implode(', ');

            Log::error($message);
            $this->error($message);

            foreach ($duplicates as $number => $total) {
                $ids = DB::table('proposals')->where('number', $number)->pluck('id')->implode(', ');
                $this->line("  {$number} — {$total} processos (ids: {$ids})");
            }

            return self::FAILURE;
        }

        try {
            Schema::table('proposals', function ($table) {
                $table->unique('number');
            });
        } catch (\Throwable $e) {
            // A concurrent insert can still lose the race between the check and
            // the index. Report it and try again tomorrow; never take the
            // scheduler down for it.
            Log::error('Não foi possível criar o índice único em proposals.number: ' . $e->getMessage());
            $this->error('Não foi possível criar o índice: ' . $e->getMessage());

            return self::FAILURE;
        }

        $created = 'Índice único em proposals.number criado — o token [LF-n] volta a resolver para um só processo.';
        Log::info($created);
        $this->info($created);

        return self::SUCCESS;
    }

    public static function indexExists(): bool
    {
        foreach (Schema::getIndexes('proposals') as $index) {
            if (($index['columns'] ?? []) === ['number'] && ($index['unique'] ?? false)) {
                return true;
            }
        }

        return false;
    }
}
