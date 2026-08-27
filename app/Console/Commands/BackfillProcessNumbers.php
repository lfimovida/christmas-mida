<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use Illuminate\Console\Command;

/**
 * LF-349. The migration 2026_08_23_090000_fix_credit_process_numbers already
 * runs this once on deploy; the command exists so the result can be previewed
 * before the deploy (--dry-run) and so any credit process that later turns up
 * without a number can be fixed without writing a second migration.
 */
class BackfillProcessNumbers extends Command
{
    protected $signature = 'credit:backfill-numbers {--dry-run : Mostra o que seria atribuído, sem gravar}';

    protected $description = 'Atribui número de processo aos processos de crédito que estão sem número.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $assigned = Proposal::backfillMissingNumbers($dryRun);

        if (empty($assigned)) {
            $this->info('Todos os processos de crédito já têm número. Nada a fazer.');

            return self::SUCCESS;
        }

        $this->table(
            ['Processo (id)', 'Número atribuído'],
            array_map(fn (array $row) => [$row['id'], $row['number']], $assigned)
        );

        $this->info(($dryRun ? 'DRY-RUN — seriam atribuídos ' : 'Atribuídos ') . count($assigned) . ' número(s).');

        return self::SUCCESS;
    }
}
