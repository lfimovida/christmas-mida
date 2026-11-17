<?php

namespace Tests\Unit;

use App\Services\MidaMeet\Finance\QuoteEngine;
use App\Services\MidaMeet\Finance\Tariff;
use PHPUnit\Framework\TestCase;

final class MidaMeetFinanceTest extends TestCase
{
    public function test_configured_monetary_precision_survives_replay_and_reconciliation(): void
    {
        $tariff = new Tariff('synthetic', 'tts', 'm', 'character', 'ABC', '0.0005', provenance: 'fixture', moneyScale: 3);
        $engine = new QuoteEngine;
        $quote = $engine->quote([['provider' => 'synthetic', 'service' => 'tts', 'model' => 'm', 'unit' => 'character', 'currency' => 'ABC', 'quantity' => '3']], [$tariff]);
        self::assertSame('0.002', $quote['totals']['ABC']);
        self::assertSame($quote, $engine->replay($quote));
        self::assertSame('0.001', $engine->reconcile($quote, '0.003', 'ABC')['difference']);
        self::assertSame('estimated', $quote['cost_status']);
        self::assertSame('measured', $quote['lines'][0]['usage_kind']);
    }

    public function test_missing_measurement_unit_is_unknown_and_never_assumed_from_tariff(): void
    {
        $quote = (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01']], [$this->tariff()]);
        self::assertSame('unknown', $quote['cost_status']);
        self::assertSame([], $quote['totals']);
    }

    public function test_meeting_calculation_never_allocates_other_meetings_usage(): void
    {
        $line = ['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01'];
        $engine = new QuoteEngine;
        $quote = $engine->meeting('a', [['meeting_id' => 'a', ...$line], ['meeting_id' => 'b', ...$line]], [$this->tariff()]);
        self::assertSame('partial', $quote['status']);
        self::assertSame('1.00', $quote['totals']['EUR']);
        self::assertSame('meeting_mismatch', $quote['unknown'][0]['reason']);
        self::assertSame('unknown', $engine->meeting('a', [['meeting_id' => 'b', ...$line]], [$this->tariff()])['status']);
    }

    public function test_interval_ending_at_tariff_change_uses_only_the_previous_version(): void
    {
        $old = new Tariff('azure', 'tts', 'neural', 'character', 'EUR', '0.01', '2026-01-01', '2026-07-01', 'test', 'v1');
        $next = new Tariff('azure', 'tts', 'neural', 'character', 'EUR', '0.02', '2026-07-01', null, 'test', 'v2');
        $quote = (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'from' => '2026-06-01', 'until' => '2026-07-01']], [$old, $next]);
        self::assertSame('1.00', $quote['totals']['EUR']);
        self::assertSame('v1', $quote['lines'][0]['tariff']['version']);
    }

    private function tariff(string $price = '0.01', string $from = '2026-01-01'): Tariff
    {
        return new Tariff('azure', 'tts', 'neural', 'character', 'EUR', $price, $from, '2027-01-01', 'test', 'v1');
    }

    public function test_quote_is_exact_and_embeds_tariff_snapshot(): void
    {
        $q = (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '150.5', 'at' => '2026-06-01']], [$this->tariff('0.0123')]);
        self::assertSame('known', $q['status']);
        self::assertSame('1.85', $q['totals']['EUR']);
        self::assertSame('v1', $q['lines'][0]['tariff']['version']);
    }

    public function test_missing_or_ambiguous_tariff_is_unknown_and_currencies_are_separate(): void
    {
        $q = (new QuoteEngine)->quote([['provider' => 'x', 'service' => 'a', 'model' => 'b', 'unit' => 'u', 'currency' => 'USD', 'quantity' => '1']], [$this->tariff()]);
        self::assertSame('unknown', $q['status']);
        self::assertArrayHasKey('unknown', $q);
    }

    public function test_effective_boundaries_and_historical_snapshot_are_deterministic(): void
    {
        $old = new Tariff('azure', 'tts', 'neural', 'character', 'EUR', '0.01', '2026-01-01', '2026-07-01', 'test', 'v1');
        $new = new Tariff('azure', 'tts', 'neural', 'character', 'EUR', '0.02', '2026-07-01', null, 'test', 'v2');
        $engine = new QuoteEngine;
        self::assertSame('1.00', $engine->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-30']], [$old, $new])['totals']['EUR']);
        $quote = $engine->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-08-01']], [$old, $new]);
        self::assertSame('2.00', $quote['totals']['EUR']);
        self::assertSame('v2', $quote['lines'][0]['tariff']['version']);
    }

    public function test_rounding_and_unit_conversion(): void
    {
        $t = new Tariff('a', 's', 'm', 'hour', 'EUR', '1', '2020-01-01', '2030-01-01');
        $q = (new QuoteEngine)->quote([['provider' => 'a', 'service' => 's', 'model' => 'm', 'unit' => 'second', 'currency' => 'EUR', 'quantity' => '3600', 'at' => '2026-06-01']], [$t]);
        self::assertSame('1.00', $q['totals']['EUR']);
        self::assertSame('1.86', (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '150.5', 'at' => '2026-06-01']], [$this->tariff('0.01235')])['totals']['EUR']);
    }

    public function test_empty_and_incomplete_are_unknown(): void
    {
        $e = new QuoteEngine;
        self::assertSame('unknown', $e->quote([], [])['status']);
        self::assertSame('unknown', $e->quote([['quantity' => '1', 'complete' => false]], [])['status']);
    }

    public function test_period_crossing_tariffs_is_unknown(): void
    {
        $a = new Tariff('a', 's', 'm', 'second', 'EUR', '1', '2026-01-01', '2026-07-01');
        $b = new Tariff('a', 's', 'm', 'second', 'EUR', '2', '2026-07-01', null);
        self::assertSame('unknown', (new QuoteEngine)->period([['provider' => 'a', 'service' => 's', 'model' => 'm', 'unit' => 'second', 'currency' => 'EUR', 'quantity' => '1', 'from' => '2026-06-01', 'until' => '2026-08-01']], [$a, $b])['status']);
    }

    public function test_replay_preserves_unknown_and_snapshot(): void
    {
        $e = new QuoteEngine;
        $q = $e->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '1', 'at' => '2026-06-01'], ['provider' => 'x', 'quantity' => 'bad']], [$this->tariff()]);
        self::assertSame('partial', $e->replay($q)['status']);
    }

    public function test_reconciliation_difference_is_not_matched(): void
    {
        $e = new QuoteEngine;
        $q = $e->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01']], [$this->tariff()]);
        self::assertSame('difference', $e->reconcile($q, '2.00', 'EUR')['status']);
    }

    public function test_multiple_currencies_are_not_converted(): void
    {
        $a = $this->tariff();
        $b = new Tariff('azure', 'tts', 'neural', 'character', 'USD', '1');
        $q = (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '1', 'at' => '2026-06-01'], ['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'USD', 'quantity' => '1', 'at' => '2026-06-01']], [$a, $b]);
        self::assertSame(['EUR' => '0.01', 'USD' => '1.00'], $q['totals']);
    }

    public function test_reconciliation_exposes_difference_and_unknown_is_not_free(): void
    {
        $engine = new QuoteEngine;
        $q = $engine->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01']], [$this->tariff()]);
        self::assertSame('0.50', $engine->reconcile($q, '1.50', 'EUR')['difference']);
        $unknown = $engine->quote([], []);
        self::assertTrue($engine->reconcile($unknown, '0.00', 'EUR')['unallocated']);
    }

    public function test_equivalent_timezone_offsets_select_same_tariff(): void
    {
        $e = new QuoteEngine;
        $q = $e->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01T01:00:00+01:00']], [$this->tariff()]);
        self::assertSame('known', $q['status']);
    }

    public function test_unsupported_conversion_is_unknown(): void
    {
        $t = new Tariff('a', 's', 'm', 'minute', 'EUR', '1', '2020-01-01', '2030-01-01');
        $q = (new QuoteEngine)->quote([['provider' => 'a', 'service' => 's', 'model' => 'm', 'unit' => 'second', 'currency' => 'EUR', 'quantity' => '60', 'at' => '2026-01-01']], [$t]);
        self::assertSame('unknown', $q['status']);
    }

    public function test_period_exact_end_is_excluded_and_exact_start_included(): void
    {
        $t = $this->tariff();
        $e = new QuoteEngine;
        $q = $e->period([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-01-01']], [$t], '2026-01-01', '2026-02-01');
        self::assertSame('known', $q['status']);
        $q = $e->period([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-02-01']], [$t], '2026-01-01', '2026-02-01');
        self::assertSame('unknown', $q['status']);
    }

    public function test_period_straddling_bounds_is_explicitly_unknown(): void
    {
        $t = $this->tariff();
        $q = (new QuoteEngine)->period([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '1', 'from' => '2026-01-01', 'until' => '2026-02-01']], [$t], '2026-01-15', '2026-01-31');
        self::assertSame('unknown', $q['status']);
        self::assertContains('unsegmented_period', array_column($q['unknown'], 'reason'));
    }

    public function test_high_precision_million_unit_conversion_is_deterministic(): void
    {
        $t = new Tariff('azure', 'openai', 'm', 'million_token', 'EUR', '2', '2020-01-01', '2030-01-01');
        $q = (new QuoteEngine)->quote([['provider' => 'azure', 'service' => 'openai', 'model' => 'm', 'unit' => 'token', 'currency' => 'EUR', 'quantity' => '1500000', 'at' => '2026-01-01']], [$t]);
        self::assertSame('3.00', $q['totals']['EUR']);
        self::assertSame('1.500000000000', $q['lines'][0]['quantity']);
    }

    public function test_replay_with_repeated_tariff_snapshots_keeps_all_lines(): void
    {
        $e = new QuoteEngine;
        $q = $e->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '10', 'at' => '2026-06-01'], ['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '20', 'at' => '2026-06-01']], [$this->tariff()]);
        $r = $e->replay($q);
        self::assertCount(2, $r['lines']);
        self::assertSame('0.30', $r['totals']['EUR']);
    }

    public function test_invalid_date_is_not_silently_normalized(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Tariff('a', 's', 'm', 'unit', 'EUR', '1', '2026-02-30', '2027-01-01');
    }

    public function test_reconciliation_matching_invoice_is_matched(): void
    {
        $e = new QuoteEngine;
        $q = $e->quote([['provider' => 'azure', 'service' => 'tts', 'model' => 'neural', 'unit' => 'character', 'currency' => 'EUR', 'quantity' => '100', 'at' => '2026-06-01']], [$this->tariff()]);
        self::assertSame('matched', $e->reconcile($q, '1.00', 'EUR')['status']);
    }
}
