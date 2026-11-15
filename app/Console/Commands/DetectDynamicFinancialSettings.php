<?php

namespace App\Console\Commands;

use App\Services\DynamicSettings\BpstatProvider;
use App\Services\DynamicSettings\DreProvider;
use App\Services\DynamicSettings\DynamicSettingService;
use App\Support\Features;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DetectDynamicFinancialSettings extends Command
{
    protected $signature = 'settings:detect-external';

    protected $description = 'Deteta observações externas e cria propostas; nunca aplica valores.';

    public function handle(BpstatProvider $bpstat, DreProvider $dre, DynamicSettingService $service): int
    {
        if (! Features::dynamicFinancialSettings()) {
            $this->info('Variáveis financeiras dinâmicas desligadas (DYNAMIC_FINANCIAL_SETTINGS_ENABLED). Nada a fazer.');

            return self::SUCCESS;
        }
        $failed = false;
        $processed = 0;
        $created = 0;
        if (config('dynamic_financial_settings.euribor_frequency') === 'monthly_average') {
            foreach (config('dynamic_financial_settings.bpstat_consumers') as $key => $consumers) {
                try {
                    $observation = $bpstat->fetch($key);
                    if ($observation !== null) {
                        foreach ($consumers as $consumer) {
                            $proposal = $service->record(array_replace($observation, ['variable_key' => $consumer]));
                            if ($proposal?->wasRecentlyCreated) {
                                $created++;
                            }
                        }
                        $processed++;
                    } else {
                        $failed = true;
                        $this->error("BPstat {$key}: sem observação utilizável. Recolha incompleta nesta fonte.");
                        Log::warning('Variáveis dinâmicas: BPstat sem observação válida', ['variable' => $key]);
                    }
                } catch (\Throwable $exception) {
                    $failed = true;
                    $this->error("BPstat {$key}: falha na recolha ou no registo. Consulte os logs.");
                    Log::warning('Variáveis dinâmicas: recolha BPstat falhou', [
                        'variable' => $key, 'error_type' => get_class($exception),
                    ]);
                }
            }
        } elseif (config('dynamic_financial_settings.euribor_frequency') !== null) {
            $this->error('Frequência Euribor não suportada. Não foi feita recolha BPstat.');
            $failed = true;
        }
        if (config('dynamic_financial_settings.dre_enabled')) {
            try {
                foreach ($dre->observations() as $observation) {
                    $proposal = $service->record($observation);
                    if ($proposal?->wasRecentlyCreated) {
                        $created++;
                    }
                }
                $processed++;
            } catch (\Throwable $exception) {
                $failed = true;
                $this->error('DRE: falha na recolha ou no registo. Consulte os logs.');
                Log::warning('Variáveis dinâmicas: recolha DRE falhou', ['error_type' => get_class($exception)]);
            }
        }
        $this->info("Fontes processadas integralmente: {$processed}. Novas propostas: {$created}.");
        if ($failed) {
            $this->error($processed > 0
                ? 'Recolha incompleta. Nenhum valor foi aplicado.'
                : 'Falha na recolha: nenhuma fonte foi processada integralmente. Nenhum valor foi aplicado.');
        } else {
            if ($processed === 0) {
                $this->info('Nenhuma fonte ativa.');
            } elseif ($created === 0) {
                $this->info('Sem novas propostas.');
            }
            $this->info('Deteção concluída. Nenhum valor foi aplicado.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
