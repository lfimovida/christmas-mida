<?php

namespace App\Console\Commands;

use App\Services\DynamicSettings\BpstatProvider;
use App\Services\DynamicSettings\DreProvider;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DetectDynamicFinancialSettings extends Command
{
    protected $signature = 'settings:detect-external';

    protected $description = 'Deteta observações externas e cria propostas; nunca aplica valores.';

    public function handle(BpstatProvider $bpstat, DreProvider $dre, DynamicSettingService $service): int
    {
        $failed = false;
        if (config('dynamic_financial_settings.euribor_frequency') === 'monthly_average') {
            foreach (config('dynamic_financial_settings.bpstat_consumers') as $key => $consumers) {
                try {
                    $observation = $bpstat->fetch($key);
                    if ($observation !== null) {
                        foreach ($consumers as $consumer) {
                            $service->record(array_replace($observation, ['variable_key' => $consumer]));
                        }
                    } else {
                        Log::warning('Variáveis dinâmicas: BPstat sem observação válida', ['variable' => $key]);
                    }
                } catch (\Throwable $exception) {
                    $failed = true;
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
                    $service->record($observation);
                }
            } catch (\Throwable $exception) {
                $failed = true;
                Log::warning('Variáveis dinâmicas: recolha DRE falhou', ['error_type' => get_class($exception)]);
            }
        }
        $this->info($failed ? 'Recolha incompleta. Nenhum valor foi aplicado.' : 'Deteção concluída. Nenhum valor foi aplicado.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
