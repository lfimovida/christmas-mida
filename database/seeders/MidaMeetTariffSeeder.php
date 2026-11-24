<?php

namespace Database\Seeders;

use App\Models\MidaTariff;
use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Preços de lista públicos (USD) do custo das reuniões da MIDA, aprovados pelo André a 17/11/2026 (LF-100505).
 * Fontes (11/11/2026): recall.ai/pricing e a Azure Retail Prices API, região swedencentral.
 * Correr: php artisan db:seed --class=MidaMeetTariffSeeder (idempotente).
 * Tarifas são imutáveis: para mudar um preço, criar uma nova `version`.
 */
class MidaMeetTariffSeeder extends Seeder
{
    public const VERSION = '2026-11-17';

    /** Versão de rascunho (preços por aprovar) que chegou a ser semeada no DEV a 16/11; nunca foi aprovada. */
    public const DRAFT_VERSION = '2026-11-draft';

    private const SOURCE = 'Preço de lista público (recall.ai/pricing; Azure Retail Prices API swedencentral, 11/11/2026), aprovado pelo André a 17/11/2026';

    /** @return list<Tariff> */
    public static function tariffs(): array
    {
        $t = fn (string $provider, string $service, string $model, string $unit, string $price) => new Tariff(
            $provider, $service, $model, $unit, 'USD', $price, null, null, self::SOURCE, self::VERSION, 6);

        return [
            // Modelo e deployment como o Azure os devolve; se mudar de versão do gpt-4o, é preciso nova tarifa.
            // 2.75/11.00 = preço Data Zone; o "global standard" custa 2.50/10.00 e o regional 3.025/12.10.
            $t('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'million_input_token', '2.75'),
            $t('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'million_output_token', '11.00'),
            $t('azure_speech', 'tts', 'pt-PT-RaquelNeural', 'million_character', '15.00'),
            $t('azure_speech', 'stt', 'streaming', 'hour', '1.00'),
            // O modelo é a variante do bot: 0.50/h base da Recall + 1.00/h do bot com GPU (avatar 3D);
            // o retrato 2D corre em 4 núcleos (0.60/h). A transcrição da Recall (+0.15/h) não é medida pelo worker.
            $t('recall', 'bot', 'web_gpu', 'hour', '1.50'),
            $t('recall', 'bot', 'web_4_core', 'hour', '0.60'),
        ];
    }

    public function run(): void
    {
        // Duas versões sem datas para a mesma medição dão "ambiguous_tariff" (QuoteEngine) e o custo volta a
        // "Desconhecido". O rascunho não é apagado aqui: o modelo proíbe apagar tarifas, e retirá-lo é uma
        // decisão de quem opera essa base de dados (no DEV foi retirado à mão, LF-100505).
        // Qualquer outra versão sem datas para uma destas medições (o rascunho foi o caso visto no DEV; revisão #1495).
        $clash = null;
        foreach (self::tariffs() as $t) {
            $clash ??= MidaTariff::query()
                ->where(['provider' => $t->provider, 'service' => $t->service, 'model' => $t->model, 'unit' => $t->unit, 'currency' => $t->currency])
                ->where('version', '!=', self::VERSION)->whereNull('effective_from')->whereNull('effective_until')
                ->value('version');
        }
        if ($clash !== null) {
            throw new \RuntimeException('mida_tariffs ainda tem a versão sem datas '.$clash
                .': retire-a (ou date-a) antes de semear a versão aprovada '.self::VERSION.' (LF-100505).');
        }
        DB::transaction(function (): void {
            foreach (self::tariffs() as $tariff) {
                MeetingFinance::provision($tariff);
            }
        });
    }
}
