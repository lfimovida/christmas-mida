<?php

namespace App\Console\Commands;

use App\Jobs\ImportPortalRobotResult;
use App\Models\Proposal;
use App\Services\PortalRobot\PortalRobotImportService;
use App\Services\PortalRobot\PortalRobotRefused;
use Illuminate\Console\Command;

/**
 * LF-1560 (fatia 1) — arquiva nos documentos de um titular o que o robô dos
 * portais deixou numa pasta (`node tools/portal-robot/run.mjs … --out <dir>`).
 *
 * Sem endpoint público ainda: a fatia 2 traz a sessão com o login
 * transmitido. Corre o job na hora (não na fila) para mostrar o resultado.
 * O resultado só mostra ids de documentos e estados — nunca dados do cliente.
 */
class PortalRobotImport extends Command
{
    protected $signature = 'portal-robot:import
                            {process : id ou número do processo (ex.: LFS.10.123)}
                            {holder : id do titular (account_holders.id)}
                            {dir : pasta com o manifest.json e os PDFs do robô}
                            {--by= : id do utilizador que pediu (fica na auditoria)}';

    protected $description = 'Arquiva os PDFs obtidos pelo robô dos portais (AT / Segurança Social) nos documentos do titular (LF-1560).';

    public function handle(): int
    {
        if (! PortalRobotImportService::enabled()) {
            $this->error('PORTAL_ROBOT_ENABLED está desligada: nada foi feito.');

            return self::FAILURE;
        }

        $ref = (string) $this->argument('process');
        $proposal = ctype_digit($ref)
            ? Proposal::find((int) $ref)
            : Proposal::where('number', $ref)->first();
        if (! $proposal) {
            $this->error('Processo não encontrado.');

            return self::FAILURE;
        }
        if (! ctype_digit((string) $this->argument('holder'))) {
            $this->error('O titular é um id numérico.');

            return self::FAILURE;
        }
        $by = $this->option('by');

        try {
            $run = (new ImportPortalRobotResult(
                $proposal->id,
                (int) $this->argument('holder'),
                (string) $this->argument('dir'),
                $by !== null && ctype_digit((string) $by) ? (int) $by : null,
                'artisan',
            ))->handle();
        } catch (PortalRobotRefused $e) {
            $this->error("Recusado: {$e->reason}. Nada foi arquivado.");

            return self::FAILURE;
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->error('Titular não encontrado.');

            return self::FAILURE;
        }

        if (! $run) {
            $this->error('PORTAL_ROBOT_ENABLED está desligada: nada foi feito.');

            return self::FAILURE;
        }

        $this->table(
            ['documento', 'parte', 'robô', 'resultado', 'documento arquivado'],
            collect($run->documents)->map(fn ($r) => [$r['doc'], $r['part'] ?? '', $r['robot_status'], $r['outcome'], $r['document_id'] ?? ''])->all()
        );
        $this->line("Auditoria #{$run->id}: {$run->status}" . ($run->refusal ? " ({$run->refusal})" : ''));

        return in_array($run->status, ['ok', 'partial'], true) ? self::SUCCESS : self::FAILURE;
    }
}
