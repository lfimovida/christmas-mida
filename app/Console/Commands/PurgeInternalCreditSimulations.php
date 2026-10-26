<?php

namespace App\Console\Commands;

use App\Models\InternalCreditSimulation;
use Illuminate\Console\Command;

/**
 * LF-1404 — a retenção do histórico do simulador de crédito interno, diária.
 *
 * Apaga as linhas de internal_credit_simulations com mais de
 * credit_simulator.internal_history_retention_months meses. Sem prazo definido
 * (null, a omissão até a LF-100135 o fixar) não apaga nada, como o gancho das
 * leads do simulador (Lead::creditSimulatorRetentionDue).
 */
class PurgeInternalCreditSimulations extends Command
{
    protected $signature = 'credit-simulator:purge-internal-history {--dry-run : Só conta, não apaga}';

    protected $description = 'Apaga o histórico do simulador de crédito interno fora do prazo de retenção (LF-1404)';

    public function handle(): int
    {
        $months = config('credit_simulator.internal_history_retention_months');
        if (! $months || $months < 1) {
            $this->info('Sem prazo de retenção definido (CREDIT_SIM_INTERNAL_RETENTION_MONTHS): nada apagado.');

            return self::SUCCESS;
        }

        $due = InternalCreditSimulation::query()->retentionDue();

        if ($this->option('dry-run')) {
            $this->info("{$due->count()} simulação(ões) interna(s) com mais de {$months} meses (dry-run, nada apagado).");

            return self::SUCCESS;
        }

        $deleted = $due->delete();
        $this->info("{$deleted} simulação(ões) interna(s) com mais de {$months} meses apagada(s).");

        return self::SUCCESS;
    }
}
