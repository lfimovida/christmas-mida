<?php

namespace Tests\Unit;

use App\Services\MidaMeet\Finance\QuoteEngine;
use Database\Seeders\MidaMeetTariffSeeder;
use PHPUnit\Framework\TestCase;

final class MidaMeetTariffSeederTest extends TestCase
{
    /**
     * As medições reais da reunião de 05/11/2026 (22 min), todas "missing_tariff" antes do seeder.
     * A moeda vem preenchida como o MeetingFinance a resolve quando só uma tarifa serve a medição.
     */
    public function test_seeded_tariffs_price_every_measurement_of_the_real_meeting(): void
    {
        $m = fn (string $provider, string $service, string $model, string $unit, string $quantity) => compact('provider', 'service', 'model', 'unit', 'quantity') + [
            'currency' => 'USD', 'from' => '2026-11-05T14:29:42Z', 'until' => '2026-11-05T14:52:28Z',
        ];
        $quote = (new QuoteEngine)->quote([
            $m('azure_speech', 'tts', 'pt-PT-RaquelNeural', 'character', '112'),
            $m('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'input_token', '21848'),
            $m('azure_openai', 'chat', 'gpt-4o-2024-11-20', 'output_token', '60'),
            $m('recall', 'bot', 'web_gpu', 'second', '1375'),
        ], MidaMeetTariffSeeder::tariffs());

        // O QuoteEngine devolve sempre a chave `unknown`: sem medições por preço é uma lista vazia.
        self::assertSame([], $quote['unknown']);
        self::assertSame('known', $quote['status']);
        self::assertCount(4, $quote['lines']);
        self::assertSame('0.253394', $quote['totals']['USD']);
    }
}
