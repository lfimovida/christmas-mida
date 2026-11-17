<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingQuote;
use App\Models\MidaTariff;
use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use App\Services\MidaMeet\MeetingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MidaMeetingFinanceTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(array $usage = []): MidaMeeting
    {
        return MidaMeeting::create(['uuid' => fake()->uuid(), 'title' => 'Synthetic meeting', 'platform' => 'zoom', 'status' => 'ended', 'variant' => 'web_gpu', 'callback_token_hash' => hash('sha256', 'fixture'), 'generation' => 'generation-fixture', 'usage' => $usage]);
    }

    private function tariff(string $service, string $unit, string $price, string $version = 'v1'): Tariff
    {
        return new Tariff('synthetic', $service, 'fixture', $unit, 'EUR', $price, provenance: 'fixture', version: $version);
    }

    public function test_terminal_recall_period_is_priceable_monthly_without_assigning_dates_to_old_generations(): void
    {
        $session = ['session' => 'generation-fixture', 'variant' => 'web_gpu', 'recall_seconds' => 60,
            'stt_seconds' => 0, 'tts_chars' => 0, 'llm_tokens' => 0, 'operations' => []];
        $meeting = $this->meeting(['sessions' => [$session]]);
        MeetingFinance::provision(new Tariff('recall', 'bot', 'web_gpu', 'second', 'EUR', '0.01', provenance: 'fixture'));
        $ledger = new MeetingFinance;
        $first = $ledger->capture($meeting);
        $meeting->forceFill(['started_at' => \Carbon\Carbon::parse('2026-10-14T08:00:00Z')->setTimezone(config('app.timezone')),
            'ended_at' => \Carbon\Carbon::parse('2026-10-14T08:01:00Z')->setTimezone(config('app.timezone'))])->save();
        $dated = $ledger->capture($meeting->fresh());
        $this->assertNotSame($first->id, $dated->id, 'new observed bounds must create a new immutable calculation');
        $summary = new \App\Services\MidaMeet\Finance\FinancialSummary;
        $month = $summary->month(MidaMeeting::query(), '2026-10');
        $this->assertSame('estimated', $month['cost_status']);
        $this->assertSame(['EUR' => '0.60'], $month['totals']);
        $meeting->forceFill(['usage' => ['sessions' => [array_replace($session, ['session' => 'old-generation', 'recall_seconds' => 30]), $session]]])->save();
        $ledger->capture($meeting->fresh());
        $month = $summary->month(MidaMeeting::query(), '2026-10');
        $this->assertSame('partial', $month['cost_status']);
        $this->assertSame(['EUR' => '0.60'], $month['totals']);
        $this->assertContains('unknown_period', array_column($month['unknown'], 'reason'));
    }

    public function test_recall_crossing_months_remains_unsegmented_instead_of_being_prorated(): void
    {
        $meeting = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'variant' => 'web_gpu',
            'recall_seconds' => 3600, 'stt_seconds' => 0, 'tts_chars' => 0, 'llm_tokens' => 0, 'operations' => []]]]);
        $meeting->forceFill(['started_at' => \Carbon\Carbon::parse('2026-10-31T23:30:00Z')->setTimezone(config('app.timezone')),
            'ended_at' => \Carbon\Carbon::parse('2026-11-01T00:30:00Z')->setTimezone(config('app.timezone'))])->save();
        MeetingFinance::provision(new Tariff('recall', 'bot', 'web_gpu', 'second', 'EUR', '0.01', provenance: 'fixture'));
        (new MeetingFinance)->capture($meeting);
        $month = (new \App\Services\MidaMeet\Finance\FinancialSummary)->month(MidaMeeting::query(), '2026-10');
        $this->assertSame([], $month['totals']);
        $this->assertContains('unsegmented_period', array_column($month['unknown'], 'reason'));
    }

    public function test_capture_is_idempotent_and_keeps_unknown_components_visible(): void
    {
        $m = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => ['tts' => ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'unit' => 'character', 'chars' => 100], 'recall' => ['provider' => 'synthetic', 'service' => 'recall', 'model' => 'fixture', 'unit' => 'second', 'seconds' => 60]]]]]);
        MeetingFinance::provision($this->tariff('tts', 'character', '0.01'));
        $first = (new MeetingFinance)->capture($m);
        $second = (new MeetingFinance)->capture($m->fresh());
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, MidaMeetingQuote::count());
        $this->assertSame('partial', $first->status);
    }

    public function test_input_and_output_tokens_are_separate_and_purge_rejects_capture(): void
    {
        $m = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => ['llm' => ['provider' => 'synthetic', 'service' => 'llm', 'model' => 'fixture', 'input_tokens' => 10, 'output_tokens' => 20]]]]]);
        MeetingFinance::provision($this->tariff('llm', 'input_token', '0.01'));
        MeetingFinance::provision($this->tariff('llm', 'output_token', '0.02'));
        $q = (new MeetingFinance)->capture($m);
        $this->assertCount(2, $q->quote['lines']);
        $m->forceFill(['data_purged_at' => now()])->save();
        $this->assertNull((new MeetingFinance)->capture($m->fresh()));
    }

    public function test_tariff_model_is_immutable(): void
    {
        $m = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => []]]]);
        $tariff = MeetingFinance::provision($this->tariff('tts', 'character', '0.01'));
        $this->expectException(\LogicException::class);
        $tariff->update(['price' => '0.02']);
    }

    public function test_deleting_meeting_removes_quote_rows_and_legacy_usage_is_unknown(): void
    {
        $m = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => []]]]);
        (new MeetingFinance)->capture($m);
        $this->assertDatabaseHas('mida_meeting_quotes', ['meeting_id' => $m->id]);
        $m->delete();
        $this->assertDatabaseMissing('mida_meeting_quotes', ['meeting_id' => $m->id]);
        $legacy = $this->meeting(['llm_tokens' => 20]);
        $this->assertSame('unknown', (new MeetingFinance)->capture($legacy)->status);
    }

    public function test_usage_growth_keeps_historical_tariff_snapshot(): void
    {
        $m = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => ['tts' => ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'unit' => 'character', 'chars' => 100]]]]]);
        MeetingFinance::provision($this->tariff('tts', 'character', '0.01', 'v1'));
        $first = (new MeetingFinance)->capture($m);
        $m->forceFill(['usage' => ['revision' => 2, 'sessions' => [['session' => 'generation-fixture', 'revision' => 2, 'operations' => ['tts' => ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'unit' => 'character', 'chars' => 200]]]]]])->save();
        MeetingFinance::provision($this->tariff('tts', 'character', '0.02', 'v2'));
        $second = (new MeetingFinance)->capture($m->fresh());
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('v1', $first->quote['lines'][0]['tariff']['version']);
        $this->assertSame('v1', $second->quote['lines'][0]['tariff']['version']);
        $this->assertSame('1.00', $first->quote['totals']['EUR']);
        $this->assertSame('2.00', $second->quote['totals']['EUR']);
    }

    public function test_invalid_tariff_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Tariff('synthetic', 'tts', 'fixture', 'character', 'EUR', '-1');
    }

    public function test_unknown_price_can_be_estimated_later_without_rewriting_the_original_snapshot(): void
    {
        $meeting = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => [
            'tts' => ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'chars' => 100],
        ]]]]);
        $ledger = new MeetingFinance;
        $unknown = $ledger->capture($meeting);
        $tariff = $this->tariff('tts', 'character', '0.01');
        $first = MeetingFinance::provision($tariff);
        $this->assertSame($first->id, MeetingFinance::provision($tariff)->id);
        $priced = $ledger->capture($meeting);
        $this->assertSame([], $unknown->fresh()->quote['totals']);
        $this->assertSame('1.00', $priced->quote['totals']['EUR']);
        $this->assertSame($priced->id, $ledger->capture($meeting)->id);
        $this->assertSame(2, MidaMeetingQuote::count());
    }

    public function test_direct_invalid_tariff_and_conflicting_version_are_rejected(): void
    {
        $attributes = ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'unit' => 'character',
            'currency' => 'EUR', 'price' => '-1', 'provenance' => 'fixture', 'version' => 'v1', 'money_scale' => 2];
        try {
            MidaTariff::create($attributes);
            $this->fail('Invalid tariff was persisted');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, MidaTariff::count());
        }
        MeetingFinance::provision($this->tariff('tts', 'character', '0.01'));
        $this->expectException(\InvalidArgumentException::class);
        MeetingFinance::provision($this->tariff('tts', 'character', '0.02'));
    }

    public function test_callback_retries_and_stale_revisions_keep_one_cumulative_calculation(): void
    {
        $meeting = $this->meeting();
        $usage = ['session' => $meeting->generation, 'revision' => 2, 'schema_version' => 1,
            'recall_seconds' => 0, 'stt_seconds' => 0, 'tts_chars' => 100, 'llm_tokens' => 0,
            'operations' => ['tts' => ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'chars' => 100]]];
        MeetingFinance::provision($this->tariff('tts', 'character', '0.01'));
        $data = ['generation' => $meeting->generation, 'status' => 'ended', 'usage' => $usage];
        $this->assertFalse(MeetingState::apply($meeting, $data)['conflict']);
        MeetingState::apply($meeting, $data);
        $data['usage']['revision'] = 1;
        $data['usage']['tts_chars'] = 10;
        $data['usage']['operations']['tts']['chars'] = 10;
        MeetingState::apply($meeting, $data);
        $this->assertSame(1, MidaMeetingQuote::count());
        $this->assertSame('1.00', (new MeetingFinance)->latest($meeting)->quote['totals']['EUR']);
        $data['usage']['session'] = 'another-generation';
        $this->assertTrue(MeetingState::apply($meeting, $data)['conflict']);
        $this->assertSame(1, MidaMeetingQuote::count());
    }

    public function test_financial_tables_are_innodb_without_foreign_keys_and_quotes_are_immutable(): void
    {
        $tables = DB::select("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('mida_tariffs', 'mida_meeting_quotes')");
        $this->assertCount(2, $tables);
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $table->ENGINE);
        }
        $this->assertSame(0, (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('mida_tariffs', 'mida_meeting_quotes') AND REFERENCED_TABLE_NAME IS NOT NULL")->n);
        $quote = (new MeetingFinance)->capture($this->meeting());
        $this->expectException(\LogicException::class);
        $quote->update(['cost_status' => 'reconciled']);
    }

    public function test_new_generation_keeps_old_session_prices_and_ambiguous_currency_stays_unknown(): void
    {
        $operation = ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'chars' => 100];
        $meeting = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => ['tts' => $operation]]]]);
        $ledger = new MeetingFinance;
        MeetingFinance::provision($this->tariff('tts', 'character', '0.01'));
        $ledger->capture($meeting);
        MeetingFinance::provision(new Tariff('synthetic', 'tts', 'fixture', 'character', 'USD', '0.02', provenance: 'fixture'));
        $usage = $meeting->usage;
        $usage['sessions'][] = ['session' => 'new-generation', 'operations' => ['tts' => [...$operation, 'chars' => 50]]];
        $meeting->forceFill(['generation' => 'new-generation', 'usage' => $usage])->save();
        $quote = $ledger->capture($meeting);
        $this->assertSame(['EUR' => '1.00'], $quote->quote['totals']);
        $this->assertSame('generation-fixture', $quote->quote['lines'][0]['measurement']['generation']);
        $this->assertNotEmpty(array_filter($quote->quote['unknown'], fn ($item) => ($item['measurement']['generation'] ?? null) === 'new-generation'));
    }

    public function test_unsegmented_tariff_change_preserves_the_known_lower_bound(): void
    {
        $operation = ['provider' => 'synthetic', 'service' => 'tts', 'model' => 'fixture', 'chars' => 100,
            'from' => '2026-10-30T10:00:00Z', 'until' => '2026-10-31T10:00:00Z'];
        $meeting = $this->meeting(['sessions' => [['session' => 'generation-fixture', 'operations' => ['tts' => $operation]]]]);
        MeetingFinance::provision(new Tariff('synthetic', 'tts', 'fixture', 'character', 'EUR', '0.01', '2026-10-01', '2026-11-01', 'fixture', 'v1'));
        $ledger = new MeetingFinance;
        $ledger->capture($meeting);
        $operation['chars'] = 200;
        $operation['until'] = '2026-11-02T10:00:00Z';
        $meeting->forceFill(['usage' => ['sessions' => [['session' => 'generation-fixture', 'operations' => ['tts' => $operation]]]]])->save();
        MeetingFinance::provision(new Tariff('synthetic', 'tts', 'fixture', 'character', 'EUR', '0.02', '2026-11-01', null, 'fixture', 'v2'));
        $quote = $ledger->capture($meeting);
        $this->assertSame('partial', $quote->cost_status);
        $this->assertSame(['EUR' => '1.00'], $quote->quote['totals']);
        $this->assertContains('unsegmented_tariff_change', array_column($quote->quote['unknown'], 'reason'));
    }

    public function test_tariff_boundaries_keep_exact_utc_instants_across_application_timezones(): void
    {
        config(['app.timezone' => 'Europe/Lisbon']);
        $tariff = new Tariff('synthetic', 'tts', 'fixture', 'character', 'EUR', '0.01',
            '2026-10-01T01:00:00+01:00', '2026-11-01T00:00:00Z', 'fixture', 'utc-boundary');
        $stored = MeetingFinance::provision($tariff);
        config(['app.timezone' => 'America/New_York']);
        $snapshot = $stored->fresh()->tariff();
        $this->assertSame('2026-10-01T00:00:00.000000Z', $snapshot->effectiveFrom);
        $this->assertSame('2026-11-01T00:00:00.000000Z', $snapshot->effectiveUntil);
        $this->assertSame($stored->id, MeetingFinance::provision($tariff)->id);
    }
}
