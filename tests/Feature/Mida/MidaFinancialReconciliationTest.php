<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingQuote;
use App\Models\User;
use App\Services\MidaMeet\Finance\BillingImportSource;
use App\Services\MidaMeet\Finance\Decimal;
use App\Services\MidaMeet\Finance\FinancialReconciliation;
use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\QuoteEngine;
use App\Services\MidaMeet\Finance\SyntheticBillingImport;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MidaFinancialReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-10-01T00:00:00Z';
    private const UNTIL = '2026-11-01T00:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    private function record(string $kind = 'invoice', array $changes = []): array
    {
        $payload = match ($kind) {
            'invoice' => ['amount' => '10.00', 'complete' => true],
            'usage' => ['quantity' => '1000', 'unit' => 'character', 'complete' => true],
            'limit' => ['threshold' => '10.00', 'basis' => 'estimated'],
            'credit' => ['granted' => '8', 'balance' => '2', 'unit' => 'hour', 'balance_status' => 'synthetic_confirmed', 'conditions' => 'Synthetic opening balance at validity start'],
        };

        return array_replace(['kind' => $kind, 'provider' => $kind === 'limit' ? '*' : 'fixture', 'account' => 'mida-meetings',
            'service' => $kind === 'limit' ? '*' : 'tts', 'external_id' => $kind.'-oct', 'version' => 1,
            'from' => self::FROM, 'until' => self::UNTIL, 'currency' => $kind === 'credit' ? null : 'EUR', 'payload' => $payload], $changes);
    }

    private function import(array $records): int
    {
        return (new SyntheticBillingImport)->import(json_encode(['schema_version' => 1, 'synthetic' => true,
            'source' => 'fixture://lf-100513', 'records' => $records], JSON_THROW_ON_ERROR));
    }

    private function local(string $quantity = '1000', string $currency = 'EUR', bool $incomplete = false, array $unknown = []): array
    {
        $quote = (new QuoteEngine)->quote([['provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic', 'unit' => 'character',
            'currency' => $currency, 'quantity' => $quantity, 'at' => '2026-10-13']],
            [new Tariff('fixture', 'tts', 'synthetic', 'character', $currency, '0.01', provenance: 'synthetic-fixture')]);
        $quote['incomplete'] = $incomplete;
        $quote['unknown'] = $unknown;

        return (new FinancialSummary)->aggregate(['from' => self::FROM, 'until' => self::UNTIL, ...$quote]);
    }

    private function meeting(?User $owner = null): MidaMeeting
    {
        return MidaMeeting::create(['uuid' => fake()->uuid(), 'generation' => fake()->uuid(), 'title' => 'Private fixture title', 'platform' => 'zoom',
            'status' => 'live', 'variant' => 'web_gpu', 'requested_by' => $owner?->id, 'participants' => ['Private fixture participant'],
            'minutes' => 'Private fixture minutes', 'callback_token_hash' => hash('sha256', 'synthetic'), 'join_url' => 'https://zoom.us/j/private-fixture']);
    }

    private function snapshot(MidaMeeting $meeting, string $chars): void
    {
        $measurement = ['meeting_id' => $meeting->uuid, 'provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic',
            'unit' => 'character', 'currency' => 'EUR', 'quantity' => $chars, 'at' => '2026-10-13'];
        $tariff = new Tariff('fixture', 'tts', 'synthetic', 'character', 'EUR', '0.01', provenance: 'synthetic-fixture');
        $quote = (new QuoteEngine)->meeting($meeting->uuid, [$measurement], [$tariff]);
        $quote['incomplete'] = false;
        MidaMeetingQuote::create(['meeting_id' => $meeting->id, 'meeting_uuid' => $meeting->uuid, 'generation' => $meeting->generation,
            'usage_hash' => hash('sha256', $chars), 'tariff_hash' => hash('sha256', 'fixture'), 'status' => $quote['status'],
            'cost_status' => $quote['cost_status'], 'measurements' => [$measurement], 'quote' => $quote]);
    }

    private function summary(): array
    {
        $service = new FinancialSummary;

        return $service->aggregate($service->month(MidaMeeting::query(), '2026-10'));
    }

    public function test_duplicate_files_and_reencoded_records_preserve_provenance_without_duplicate_charges(): void
    {
        $document = json_decode(file_get_contents(base_path('tests/Fixtures/mida_finance_synthetic.json')), true);
        $raw = json_encode($document, JSON_THROW_ON_ERROR);
        $source = new class($raw) implements BillingImportSource {
            public function __construct(private string $raw) {}
            public function document(): string { return $this->raw; }
        };
        $importer = new SyntheticBillingImport;
        $id = $importer->import($source);
        $this->assertSame($id, $importer->import($raw));
        $this->assertSame(1, DB::table('mida_finance_imports')->count());
        $document['source'] = 'fixture://different-file-same-records';
        $document['records'] = array_reverse($document['records']);
        $importer->import(json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->assertSame(2, DB::table('mida_finance_imports')->count());
        $this->assertSame(4, DB::table('mida_finance_records')->count());
        $this->assertSame('fixture://lf-100513', DB::table('mida_finance_imports')->where('id', $id)->value('source'));
    }

    public function test_conflicting_same_version_rolls_back_the_whole_import(): void
    {
        $this->import([$this->record()]);
        try {
            $this->import([$this->record(changes: ['external_id' => 'another-invoice']), $this->record(changes: ['payload' => ['amount' => '12', 'complete' => true]])]);
            $this->fail('Expected immutable conflict');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, DB::table('mida_finance_imports')->count());
            $this->assertSame(1, DB::table('mida_finance_records')->count());
            $this->assertSame('10.00', json_decode(DB::table('mida_finance_records')->value('payload'), true)['amount']);
        }
    }

    public function test_versioned_corrections_preserve_history_and_old_imports_cannot_regress_latest(): void
    {
        $this->import([$this->record()]);
        $this->assertSame('matched', (new FinancialReconciliation)->reconcile($this->local())['status']);
        $this->import([$this->record(changes: ['version' => 2, 'payload' => ['amount' => '12', 'complete' => true, 'reason' => 'provider_adjustment']])]);
        $preview = (new FinancialReconciliation)->preview($this->local());
        $this->assertFalse($preview['result']['persisted']);
        $this->assertSame('pending', $preview['result']['status']);
        $new = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertSame('difference', $new['status']);
        $this->assertSame(0, Decimal::cmp('2', $new['rows'][0]['difference']));
        $this->assertContains('provider_adjustment', $new['rows'][0]['reasons']);
        $this->import([$this->record()]);
        $this->assertSame(0, Decimal::cmp('12', (new FinancialReconciliation)->preview($this->local())['result']['totals']['EUR']['invoiced']));
        $history = DB::table('mida_finance_reconciliations')->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame('matched', json_decode($history[0]->result, true)['status']);
        $this->assertSame(2, DB::table('mida_finance_records')->count());
    }

    public function test_correction_can_change_period_currency_while_preserving_previous_versions(): void
    {
        $this->import([$this->record(), $this->record(changes: ['version' => 2, 'currency' => 'USD', 'from' => '2026-11-01', 'until' => '2026-12-01'])]);
        $this->assertNull((new FinancialReconciliation)->reconcile($this->local())['totals']['EUR']['invoiced']);
        $november = $this->local(currency: 'USD');
        $november['from'] = self::UNTIL;
        $november['until'] = '2026-12-01T00:00:00Z';
        $this->assertSame('matched', (new FinancialReconciliation)->reconcile($november)['status']);
        $this->assertSame(2, DB::table('mida_finance_records')->count());
    }

    public function test_currency_account_and_period_mismatches_are_not_matched_or_prorated(): void
    {
        $this->import([$this->record(), $this->record(changes: ['external_id' => 'usd', 'currency' => 'USD']),
            $this->record(changes: ['external_id' => 'crossing', 'from' => '2026-09-15', 'until' => '2026-10-15', 'payload' => ['amount' => '100', 'complete' => true]]),
            $this->record(changes: ['external_id' => 'account', 'account' => 'unmapped-account', 'payload' => ['amount' => '20', 'complete' => true]])]);
        $result = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertSame(0, Decimal::cmp('30', $result['totals']['EUR']['invoiced']));
        $this->assertSame(0, Decimal::cmp('10', $result['totals']['USD']['invoiced']));
        $this->assertNull($result['totals']['USD']['estimated']);
        $this->assertNull($result['totals']['EUR']['difference']);
        $crossing = array_values(array_filter($result['rows'], fn ($r) => in_array('period_mismatch', $r['reasons'])))[0];
        $this->assertNull($crossing['difference']);
        $this->assertSame(0, Decimal::cmp('100', $crossing['invoiced']));
        $this->assertNotEmpty(array_filter($result['rows'], fn ($r) => in_array('account_scope_unmapped', $r['reasons']) && $r['difference'] === null));
    }

    public function test_aggregate_invoice_stays_unallocated_even_when_totals_match(): void
    {
        $this->import([$this->record()]);
        $result = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertSame('matched', $result['status']);
        $this->assertSame(0, Decimal::cmp('10', $result['rows'][0]['unallocated']));
        $this->assertStringNotContainsString('meeting_id', json_encode($result));
        $this->assertSame(0, MidaMeetingQuote::count());
    }

    public function test_currencyless_usage_matches_only_a_unique_service_scope(): void
    {
        $this->import([$this->record(), $this->record('usage', ['currency' => null, 'payload' => ['quantity' => '1100', 'unit' => 'character', 'complete' => true]])]);
        $result = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertCount(1, $result['rows']);
        $this->assertSame('difference', $result['status']);
        $this->assertContains('usage_difference', $result['rows'][0]['reasons']);
        $this->import([$this->record(changes: ['external_id' => 'usd', 'currency' => 'USD'])]);
        $this->assertNotEmpty(array_filter((new FinancialReconciliation)->reconcile($this->local())['rows'], fn ($r) => in_array('ambiguous_usage_currency', $r['reasons']) && $r['currency'] === null));
    }

    public function test_unknown_or_incomplete_costs_are_never_zero_or_a_confirmed_difference(): void
    {
        $this->import([$this->record(), $this->record('limit', ['payload' => ['threshold' => '20', 'basis' => 'estimated']])]);
        foreach ([$this->local(incomplete: true), $this->local(unknown: [['reason' => 'missing_tariff']])] as $local) {
            $result = (new FinancialReconciliation)->reconcile($local);
            $this->assertSame('unknown', $result['status']);
            $this->assertNull($result['rows'][0]['difference']);
            $this->assertSame('indeterminate', $result['limits'][0]['status']);
        }
        $unknown = array_replace($this->local(), ['lines' => [], 'totals' => [], 'unknown' => [['reason' => 'missing_quote']]]);
        $result = (new FinancialReconciliation)->reconcile($unknown);
        $this->assertNull($result['totals']['EUR']['estimated']);
        $this->assertNull($result['limits'][0]['amount']);
        $this->assertSame(0, DB::table('mida_finance_alerts')->count());
    }

    public function test_incomplete_provider_report_and_invoice_block_reconciliation(): void
    {
        $this->import([$this->record(changes: ['payload' => ['amount' => '10', 'complete' => false]]),
            $this->record('usage', ['payload' => ['quantity' => null, 'unit' => 'character', 'complete' => false]])]);
        $row = (new FinancialReconciliation)->reconcile($this->local())['rows'][0];
        $this->assertSame('unknown', $row['status']);
        $this->assertNull($row['difference']);
        $this->assertNull($row['reported_quantity']);
        $this->assertContains('incomplete_provider_usage', $row['reasons']);
        $this->assertContains('incomplete_invoice', $row['reasons']);
    }

    public function test_monthly_limit_reached_then_exceeded_after_late_usage_creates_two_events(): void
    {
        $this->import([$this->record('limit')]);
        $meeting = $this->meeting();
        $this->snapshot($meeting, '1000');
        $finance = new FinancialReconciliation;
        $first = $finance->reconcile($this->summary());
        $this->assertSame('reached', $first['limits'][0]['status']);
        $this->assertSame(1, $first['alerts']['count']);
        $finance->reconcile($this->summary());
        $this->snapshot($meeting, '1200');
        $late = $finance->reconcile($this->summary());
        $this->assertSame('exceeded', $late['limits'][0]['status']);
        $this->assertSame(2, $late['alerts']['count']);
        $finance->reconcile($this->summary());
        $this->assertSame(['reached', 'exceeded'], DB::table('mida_finance_alerts')->orderBy('id')->pluck('status')->all());
        $this->assertSame(2, DB::table('mida_finance_reconciliations')->count());
        $this->assertSame(['disabled'], DB::table('mida_finance_alerts')->distinct()->pluck('delivery')->all());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_late_invoice_correction_triggers_confirmed_basis_separately_from_estimate(): void
    {
        // 10 of 13 stays under the 80% early warning (LF-1922), so the estimate is still «below».
        $this->import([$this->record(), $this->record('limit', ['external_id' => 'confirmed', 'payload' => ['threshold' => '13', 'basis' => 'invoiced']]),
            $this->record('limit', ['external_id' => 'estimate', 'payload' => ['threshold' => '13', 'basis' => 'estimated']])]);
        $finance = new FinancialReconciliation;
        $this->assertSame(['below'], array_values(array_unique(array_column($finance->reconcile($this->local())['limits'], 'status'))));
        $this->import([$this->record(changes: ['version' => 2, 'payload' => ['amount' => '14', 'complete' => true, 'reason' => 'late_usage']])]);
        $after = $finance->reconcile($this->local());
        $byBasis = array_column($after['limits'], null, 'basis');
        $this->assertSame('exceeded', $byBasis['invoiced']['status']);
        $this->assertSame('below', $byBasis['estimated']['status']);
        $this->assertSame(1, $after['alerts']['count']);
        $this->assertSame('invoiced', DB::table('mida_finance_alerts')->value('basis'));
    }

    public function test_known_lower_bound_can_exceed_limit_but_unknown_below_threshold_is_indeterminate(): void
    {
        $this->import([$this->record('limit')]);
        $result = (new FinancialReconciliation)->reconcile($this->local('1200', incomplete: true));
        $this->assertSame('exceeded', $result['limits'][0]['status']);
        $this->assertTrue($result['limits'][0]['incomplete']);
        $below = (new FinancialReconciliation)->reconcile($this->local('500', incomplete: true));
        $this->assertSame('indeterminate', $below['limits'][0]['status']);
        $this->assertSame(1, $below['alerts']['count']);
    }

    public function test_reconciliation_and_deduplication_survive_a_new_database_connection(): void
    {
        $this->import([$this->record(), $this->record('limit')]);
        (new FinancialReconciliation)->reconcile($this->local());
        // Commit synthetic history so a fresh PDO actually reads durable data.
        DB::commit();
        DB::disconnect();
        $fresh = (new FinancialReconciliation)->preview($this->local());
        $this->assertTrue($fresh['result']['persisted']);
        $this->assertSame('matched', $fresh['result']['status']);
        (new FinancialReconciliation)->reconcile($this->local());
        $this->assertSame(1, DB::table('mida_finance_reconciliations')->count());
        $this->assertSame(1, DB::table('mida_finance_alerts')->count());
        foreach (['alerts', 'reconciliations', 'records', 'imports'] as $table) {
            DB::table('mida_finance_'.$table)->delete();
        }
        DB::beginTransaction();
    }

    public function test_credit_durations_are_distinct_and_missing_metrics_never_become_zero(): void
    {
        $this->import([$this->record('credit'), $this->record('usage', ['currency' => null,
            'payload' => ['quantity' => '3600', 'unit' => 'second', 'complete' => true, 'observed' => '3600', 'billable' => '3000', 'estimated' => '0', 'eligible' => '3000']])]);
        $credit = (new FinancialReconciliation)->reconcile($this->local())['credits'][0];
        $this->assertSame('8', $credit['granted']);
        $this->assertSame('synthetic_confirmed', $credit['balance_status']);
        $this->assertSame(0, Decimal::cmp('1', $credit['observed']));
        $this->assertSame('0.833333333333', $credit['billable']);
        $this->assertSame(0, Decimal::cmp('0', $credit['estimated']));
        $this->assertSame('1.166666666667', $credit['remaining']);
        $this->import([$this->record('usage', ['version' => 2, 'currency' => null, 'payload' => ['quantity' => null, 'unit' => 'second', 'complete' => false]])]);
        $unknown = (new FinancialReconciliation)->reconcile($this->local())['credits'][0];
        $this->assertNull($unknown['eligible']);
        $this->assertNull($unknown['remaining']);
        $this->assertNull($unknown['billable']);
    }

    public function test_credit_exhaustion_exposes_pay_as_you_go_usage_without_inventing_cost(): void
    {
        $this->import([$this->record('credit'), $this->record('usage', ['currency' => null,
            'payload' => ['quantity' => '10800', 'unit' => 'second', 'complete' => true, 'eligible' => '10800']])]);
        $credit = (new FinancialReconciliation)->reconcile($this->local())['credits'][0];
        $this->assertSame(0, Decimal::cmp('0', $credit['remaining']));
        $this->assertSame(0, Decimal::cmp('1', $credit['pay_as_you_go']));
        $this->assertNull($credit['observed']);
        $this->assertArrayNotHasKey('amount', $credit);
    }

    public function test_unavailable_balance_and_validity_mismatch_block_credit_comparison(): void
    {
        $this->import([$this->record('credit', ['payload' => ['balance' => null, 'unit' => 'hour', 'balance_status' => 'unavailable', 'conditions' => 'No provider confirmation']]),
            $this->record('credit', ['external_id' => 'long-validity', 'from' => '2026-09-01', 'until' => '2026-12-01'])]);
        $results = (new FinancialReconciliation)->reconcile($this->local())['credits'];
        $this->assertCount(2, $results);
        foreach ($results as $row) {
            $this->assertNull($row['remaining']);
        }
        $this->assertNotEmpty(array_filter($results, fn ($row) => $row['balance'] === null && $row['balance_status'] === 'unavailable'));
    }

    public function test_two_simultaneous_meetings_and_financial_readers_never_expose_private_content_or_write(): void
    {
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $owner = User::factory()->create();
        $owner->assignRole('Consultant');
        $one = $this->meeting($owner);
        $two = $this->meeting($owner);
        $this->snapshot($one, '100');
        $this->snapshot($two, '200');
        $this->import([$this->record(changes: ['payload' => ['amount' => '3', 'complete' => true, 'minutes' => 'Imported private minutes'], 'meeting_id' => $one->uuid])]);
        $this->assertSame('3.00', $this->summary()['totals']['EUR']);
        $this->assertSame('matched', (new FinancialReconciliation)->reconcile($this->summary())['status']);
        foreach (['CEO', 'SuperAdmin'] as $role) {
            $reader = User::factory()->create(['email_verified_at' => now()]);
            $reader->assignRole($role);
            $response = $this->actingAs($reader)->getJson(route('mida-meetings.finance-state', ['month' => '2026-10']))
                ->assertOk()->assertJsonPath('finance.reconciliation.status', 'matched')->assertJsonPath('finance.reconciliation.persisted', true);
            foreach ([$one->uuid, $two->uuid, 'Private fixture title', 'Private fixture participant', 'Private fixture minutes', 'Imported private minutes',
                'meeting_id', 'generation', 'https://zoom.us/j/private-fixture', 'external_id', 'identity_hash', 'payload_hash'] as $private) {
                $this->assertStringNotContainsString($private, $response->getContent());
            }
            $this->postJson('/mida/financeiro/faturas', [])->assertNotFound();
            // Preserve the CEO's existing operational scope; financial read grants nothing to SuperAdmin.
            $operational = $this->getJson(route('mida-meetings.state', $one->uuid));
            $role === 'SuperAdmin' ? $operational->assertForbidden() : $operational->assertOk();
        }
        $this->actingAs($owner)->getJson(route('mida-meetings.finance-state'))->assertForbidden();
        $this->assertSame(1, DB::table('mida_finance_reconciliations')->count());
        $this->assertStringNotContainsString('Imported private minutes', DB::table('mida_finance_imports')->value('document'));
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_offline_command_replays_without_calls_or_notifications(): void
    {
        $this->snapshot($this->meeting(), '1000');
        $this->artisan('mida-finance:offline', ['--file' => base_path('tests/Fixtures/mida_finance_synthetic.json'), '--from' => self::FROM, '--until' => self::UNTIL])->assertSuccessful();
        $this->artisan('mida-finance:offline', ['--from' => self::FROM, '--until' => self::UNTIL])->assertSuccessful();
        $this->assertSame(1, DB::table('mida_finance_imports')->count());
        $this->assertSame(1, DB::table('mida_finance_reconciliations')->count());
        $this->assertSame(1, DB::table('mida_finance_alerts')->count());
        $this->artisan('mida-finance:offline', ['--from' => self::UNTIL, '--until' => self::FROM])->assertFailed();
        $this->assertSame(1, DB::table('mida_finance_alert_attempts')->count());
        $history = (new FinancialReconciliation)->history(self::FROM, self::UNTIL);
        $this->assertCount(1, $history['calculations']);
        $this->assertCount(1, $history['alerts']);
        $this->assertSame(1, $history['alerts'][0]['attempts']);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_non_synthetic_invalid_periods_and_negative_costs_are_rejected_before_persistence(): void
    {
        $valid = ['schema_version' => 1, 'synthetic' => true, 'source' => 'fixture', 'records' => [$this->record()]];
        foreach ([array_replace($valid, ['synthetic' => false]), array_replace($valid, ['records' => [$this->record(changes: ['from' => self::UNTIL])]]),
            array_replace($valid, ['records' => [$this->record(changes: ['payload' => ['amount' => '-10', 'complete' => true]])]])] as $document) {
            try {
                (new SyntheticBillingImport)->import(json_encode($document, JSON_THROW_ON_ERROR));
                $this->fail('Invalid document accepted');
            } catch (\InvalidArgumentException|\Illuminate\Validation\ValidationException) {
                $this->assertSame(0, DB::table('mida_finance_imports')->count());
                $this->assertSame(0, DB::table('mida_finance_records')->count());
            }
        }
    }

    public function test_financial_history_tables_use_innodb_and_no_foreign_keys(): void
    {
        foreach (['imports', 'records', 'reconciliations', 'alerts', 'alert_attempts'] as $name) {
            $table = 'mida_finance_'.$name;
            $this->assertSame('InnoDB', DB::selectOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->ENGINE);
            $this->assertSame(0, (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'", [$table])->n);
        }
    }

    public function test_unmapped_account_invoices_cannot_trigger_a_limit_for_the_local_account(): void
    {
        $this->import([$this->record(), $this->record(changes: ['external_id' => 'foreign', 'account' => 'other-account', 'payload' => ['amount' => '100', 'complete' => true]]),
            $this->record('limit', ['payload' => ['threshold' => '13', 'basis' => 'invoiced']])]);
        $result = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertSame('below', $result['limits'][0]['status']);
        $this->assertSame(0, Decimal::cmp('10', $result['limits'][0]['amount']));
        $this->assertSame(0, DB::table('mida_finance_alerts')->count());
    }

    public function test_overlapping_reports_are_unknown_rather_than_added_to_usage_or_credit_consumption(): void
    {
        $usage = $this->record('usage', ['currency' => null, 'payload' => ['quantity' => '3600', 'unit' => 'second', 'complete' => true, 'eligible' => '3600']]);
        $this->import([$this->record(), $this->record('credit'), $usage, array_replace($usage, ['external_id' => 'another-report'])]);
        $result = (new FinancialReconciliation)->reconcile($this->local());
        $this->assertContains('overlapping_usage_reports', $result['rows'][0]['reasons']);
        $this->assertNull($result['rows'][0]['reported_quantity']);
        $this->assertNull($result['rows'][0]['difference']);
        $this->assertNull($result['credits'][0]['eligible']);
        $this->assertNull($result['credits'][0]['remaining']);
    }

    public function test_subsecond_periods_are_preserved_and_not_shifted_into_another_period(): void
    {
        $this->import([$this->record(changes: ['from' => '2026-10-01T00:00:00.000001Z', 'until' => '2026-10-01T00:00:00.000002Z'])]);
        $record = DB::table('mida_finance_records')->first();
        $this->assertSame('2026-10-01T00:00:00.000001Z', $record->from);
        $row = array_values(array_filter((new FinancialReconciliation)->reconcile($this->local())['rows'], fn ($r) => $r['invoiced'] !== null))[0];
        $this->assertContains('period_mismatch', $row['reasons']);
        $this->assertNull($row['difference']);
    }

    public function test_provider_credits_in_their_own_units_require_confirmed_eligible_usage(): void
    {
        $this->import([$this->record('credit', ['payload' => ['granted' => '20', 'balance' => '10', 'unit' => 'credit', 'balance_status' => 'synthetic_confirmed', 'conditions' => 'Provider synthetic credit units']]),
            $this->record('usage', ['currency' => null, 'payload' => ['quantity' => '4', 'unit' => 'credit', 'complete' => true, 'eligible' => '4']])]);
        $credit = (new FinancialReconciliation)->reconcile($this->local())['credits'][0];
        $this->assertSame('credit', $credit['unit']);
        $this->assertSame(0, Decimal::cmp('6', $credit['remaining']));
        $this->assertNull($credit['observed']);
    }
}
