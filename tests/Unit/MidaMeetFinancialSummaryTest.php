<?php

namespace Tests\Unit;

use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\QuoteEngine;
use App\Services\MidaMeet\Finance\Tariff;
use PHPUnit\Framework\TestCase;

final class MidaMeetFinancialSummaryTest extends TestCase
{
    public function test_period_uses_frozen_prices_and_keeps_missing_and_unsegmented_dates_unknown(): void
    {
        $tariff = new Tariff('fixture', 'tts', 'synthetic', 'character', 'EUR', '0.01', provenance: 'fixture');
        $measure = ['provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100'];
        $engine = new QuoteEngine;
        $quote = $engine->quote([
            [...$measure, 'at' => '2026-10-13'],
            [...$measure, 'at' => '2026-11-01'],
            $measure,
            [...$measure, 'from' => '2026-09-30', 'until' => '2026-10-02'],
        ], [$tariff]);
        $summary = (new FinancialSummary)->period([$quote], '2026-10-01', '2026-11-01');
        self::assertSame(['EUR' => '1.00'], $summary['totals']);
        self::assertSame('partial', $summary['cost_status']);
        self::assertSame(['unknown_period', 'unsegmented_period'], array_column($summary['unknown'], 'reason'));
    }

    public function test_period_separates_currencies_and_empty_is_unknown(): void
    {
        $engine = new QuoteEngine;
        $quotes = [];
        foreach (['EUR', 'USD'] as $currency) {
            $quotes[] = $engine->quote([['provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic', 'unit' => 'character', 'quantity' => '100', 'currency' => $currency, 'at' => '2026-10-13']], [
                new Tariff('fixture', 'tts', 'synthetic', 'character', $currency, '0.01', provenance: 'fixture'),
            ]);
        }
        $summary = new FinancialSummary;
        self::assertSame(['EUR' => '1.00', 'USD' => '1.00'], $summary->period($quotes, '2026-10-01', '2026-11-01')['totals']);
        self::assertSame('unknown', $summary->period([], '2026-10-01', '2026-11-01')['cost_status']);
    }
}
