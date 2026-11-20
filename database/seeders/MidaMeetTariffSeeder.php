<?php

namespace Database\Seeders;

use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Database\Seeder;

/**
 * Preços de lista públicos (USD) para o custo das reuniões da MIDA deixar de aparecer como "Desconhecido".
 * NÃO verificados em fonte oficial e NÃO aplicados automaticamente: o FINANCE-CONTRACT.md exige a aprovação
 * do André. Correr só depois dessa aprovação: php artisan db:seed --class=MidaMeetTariffSeeder
 * Tarifas são imutáveis: para mudar um preço, criar uma nova `version`.
 */
class MidaMeetTariffSeeder extends Seeder
{
    private const VERSION = '2026-11-draft';

    private const SOURCE = 'Preço de lista público (agregadores, nov/2026), por aprovar pelo André';

    /** @return list<Tariff> */
    public static function tariffs(): array
    {
        $t = fn (string $provider, string $service, string $model, string $unit, string $price) => new Tariff(
            $provider, $service, $model, $unit, 'USD', $price, null, null, self::SOURCE, self::VERSION, 6);

        return [
            // Modelo e deployment como o Azure os devolve; se mudar de versão do gpt-4o, é preciso nova tarifa.
            // 2.75/11.00 = deployment regional; o "global standard" custa 2.50/10.00.
            $t('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'million_input_token', '2.75'),
            $t('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'million_output_token', '11.00'),
            $t('azure_speech', 'tts', 'pt-PT-RaquelNeural', 'million_character', '15.00'),
            $t('azure_speech', 'stt', 'streaming', 'hour', '1.00'),
            // O modelo é a variante do bot (hoje web_gpu). A transcrição da Recall (+0.15/h) não é medida pelo worker.
            $t('recall', 'bot', 'web_gpu', 'hour', '0.50'),
        ];
    }

    public function run(): void
    {
        foreach (self::tariffs() as $tariff) {
            MeetingFinance::provision($tariff);
        }
    }
}
