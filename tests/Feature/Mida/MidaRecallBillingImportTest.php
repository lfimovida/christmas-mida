<?php

namespace Tests\Feature\Mida;

use App\Services\MidaMeet\Finance\RecallBillingImportSource;
use App\Services\MidaMeet\Finance\SyntheticBillingImport;
use App\Services\MidaMeet\Finance\FinancialReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class MidaRecallBillingImportTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-10-01T00:00:00Z';
    private const UNTIL = '2026-11-01T00:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function record(array $changes = []): array
    {
        return array_replace(['kind' => 'usage', 'scope' => 'aggregate', 'origin' => 'workspace_usage',
            'reference' => 'fixture://usage-export', 'service' => 'recall', 'external_id' => 'oct-usage',
            'version' => 1, 'from' => self::FROM, 'until' => self::UNTIL, 'currency' => null,
            'payload' => ['quantity' => '3600', 'unit' => 'second', 'complete' => true, 'observed' => '3600', 'estimated' => '3000']], $changes);
    }

    private function source(array $records, array $changes = []): RecallBillingImportSource
    {
        return new RecallBillingImportSource(array_replace(['contract_version' => 1, 'synthetic' => true,
            'source' => 'fixture://recall-import', 'workspace_id' => 'workspace-synthetic',
            'region' => 'eu-central-1', 'account' => 'mida-meetings', 'records' => $records], $changes));
    }

    private function reconcile(): array
    {
        return (new FinancialReconciliation)->reconcile(['from' => self::FROM, 'until' => self::UNTIL,
            'lines' => [], 'totals' => [], 'unknown' => [], 'incomplete' => false]);
    }

    public function test_bot_sessions_keep_ids_and_missing_metrics_without_allocating_a_meeting(): void
    {
        $one = $this->record(['scope' => 'bot_session', 'origin' => 'bot_lifecycle', 'bot_id' => 'bot-synthetic',
            'session_id' => 'session-one', 'recording_id' => 'recording-one', 'external_id' => 'session-one',
            'payload' => ['quantity' => null, 'observed' => '1200', 'estimated' => '1500', 'unit' => 'second', 'complete' => false, 'minutes' => 'DO NOT STORE']]);
        $two = array_replace($one, ['external_id' => 'session-two', 'session_id' => 'session-two', 'recording_id' => null]);
        (new SyntheticBillingImport)->import($this->source([$one, $two]));
        $rows = DB::table('mida_finance_records')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $payload = json_decode($rows[0]->payload, true);
        $this->assertSame('bot-synthetic', $payload['bot_id']);
        $this->assertSame('session-one', $payload['session_id']);
        $this->assertSame('workspace-synthetic', $payload['workspace_id']);
        $this->assertArrayNotHasKey('minutes', $payload);
        $result = $this->reconcile();
        $this->assertNull($result['rows'][0]['reported_quantity']);
        $this->assertContains('overlapping_usage_reports', $result['rows'][0]['reasons']);
        $this->assertStringNotContainsString('bot-synthetic', json_encode($result));
        $this->assertStringNotContainsString('session-one', json_encode($result));
        $this->assertCount(2, $result['rows'][0]['usage_reports']);
        $this->assertSame('1200', $result['rows'][0]['usage_reports'][0]['observed']);
    }

    public function test_duplicate_replay_and_versioned_correction_keep_history_and_exact_currencies(): void
    {
        $invoice = $this->record(['kind' => 'invoice', 'origin' => 'billing_document', 'currency' => 'USD',
            'external_id' => 'invoice-oct', 'payload' => ['amount' => '12.345678901234', 'complete' => true]]);
        $source = $this->source([$invoice]);
        $id = (new SyntheticBillingImport)->import($source);
        $this->assertSame($id, (new SyntheticBillingImport)->import($source));
        $before = $this->reconcile();
        $correction = array_replace($invoice, ['version' => 2, 'origin' => 'manual_correction',
            'payload' => ['amount' => '10.00', 'complete' => true, 'reason' => 'provider_adjustment']]);
        (new SyntheticBillingImport)->import($this->source([$correction,
            array_replace($invoice, ['external_id' => 'invoice-eur', 'currency' => 'EUR'])]));
        $after = $this->reconcile();
        $this->assertSame('12.345678901234', $before['totals']['USD']['invoiced']);
        $this->assertSame(0, \App\Services\MidaMeet\Finance\Decimal::cmp('10', $after['totals']['USD']['invoiced']));
        $this->assertSame('12.345678901234', $after['totals']['EUR']['unallocated']);
        $this->assertNull($after['totals']['USD']['difference']);
        $this->assertSame(3, DB::table('mida_finance_records')->count());
        $this->assertSame(2, DB::table('mida_finance_reconciliations')->count());
        $history = (new FinancialReconciliation)->history(self::FROM, self::UNTIL);
        $this->assertCount(2, $history['calculations']);
        $this->assertSame($before['totals']['USD']['invoiced'], $history['calculations'][1]['totals']['USD']['invoiced']);
        $this->assertStringNotContainsString('workspace-synthetic', json_encode($history));
        $this->assertStringNotContainsString('invoice-oct', json_encode($history));
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_usage_and_billing_durations_are_independent_and_other_periods_stay_separate(): void
    {
        $usage = $this->record(['origin' => 'billing_document', 'currency' => 'EUR', 'payload' => [
            'quantity' => '3600', 'unit' => 'second', 'complete' => true, 'observed' => '3200',
            'estimated' => '3400', 'billable' => '3500', 'billed' => '3600']]);
        (new SyntheticBillingImport)->import($this->source([$usage,
            array_replace($usage, ['external_id' => 'wider-period', 'from' => '2026-09-01', 'until' => '2026-12-01'])]));
        $rows = $this->reconcile()['rows'];
        $exact = array_values(array_filter($rows, fn ($row) => $row['from'] === self::FROM))[0];
        $this->assertSame('3200', $exact['usage_reports'][0]['observed']);
        $this->assertSame('3400', $exact['usage_reports'][0]['estimated']);
        $this->assertSame('3500', $exact['usage_reports'][0]['billable']);
        $this->assertSame('3600', $exact['usage_reports'][0]['billed']);
        $this->assertNotEmpty(array_filter($rows, fn ($row) => in_array('period_mismatch', $row['reasons'])));
    }

    public function test_incomplete_aggregates_and_unmapped_workspace_never_invent_local_charges(): void
    {
        $invoice = $this->record(['kind' => 'invoice', 'origin' => 'billing_document', 'currency' => 'EUR',
            'external_id' => 'aggregate-invoice', 'payload' => ['amount' => '10', 'complete' => false]]);
        (new SyntheticBillingImport)->import($this->source([$invoice], ['account' => 'foreign-workspace']));
        $row = $this->reconcile()['rows'][0];
        $this->assertSame(0, \App\Services\MidaMeet\Finance\Decimal::cmp('10', $row['unallocated']));
        $this->assertNull($row['difference']);
        $this->assertContains('account_scope_unmapped', $row['reasons']);
        $this->assertContains('incomplete_invoice', $row['reasons']);
    }

    public function test_invalid_contracts_fail_before_writing(): void
    {
        $invalid = [
            $this->source([$this->record()], ['synthetic' => false]),
            $this->source([$this->record(['scope' => 'bot_session'])]),
            $this->source([$this->record(['bot_id' => 'invented-attribution'])]),
            $this->source([$this->record(['origin' => 'bot_lifecycle', 'scope' => 'bot_session', 'bot_id' => 'b', 'session_id' => 's',
                'payload' => ['billed' => '1', 'unit' => 'second', 'complete' => true]])]),
            $this->source([$this->record(['kind' => 'invoice'])]),
            $this->source([$this->record(['payload' => ['quantity' => -1, 'unit' => 'second', 'complete' => true]])]),
        ];
        foreach ($invalid as $source) {
            try {
                (new SyntheticBillingImport)->import($source);
                $this->fail('Invalid source imported');
            } catch (\InvalidArgumentException|\Illuminate\Validation\ValidationException) {
                $this->assertSame(0, DB::table('mida_finance_records')->count());
                $this->assertSame(0, DB::table('mida_finance_imports')->count());
            }
        }
    }

    public function test_conflicting_same_version_is_atomic_and_rejected(): void
    {
        (new SyntheticBillingImport)->import($this->source([$this->record()]));
        try {
            (new SyntheticBillingImport)->import($this->source([$this->record(['external_id' => 'new-before-conflict']),
                $this->record(['payload' => ['quantity' => '7200', 'unit' => 'second', 'complete' => true]])]));
            $this->fail('Conflict imported');
        } catch (\InvalidArgumentException) {
            $this->assertSame(1, DB::table('mida_finance_imports')->count());
            $this->assertSame(1, DB::table('mida_finance_records')->count());
        }
    }

    public function test_import_survives_restart_and_offline_command_accepts_the_local_contract(): void
    {
        $source = $this->source([$this->record()]);
        $id = (new SyntheticBillingImport)->import($source);
        DB::commit();
        DB::disconnect();
        $this->assertSame($id, (new SyntheticBillingImport)->import($source));
        $this->assertSame(1, DB::table('mida_finance_records')->count());
        foreach (['records', 'imports'] as $table) {
            DB::table('mida_finance_'.$table)->delete();
        }
        DB::beginTransaction();
        $path = tempnam(sys_get_temp_dir(), 'recall-synthetic-');
        try {
            file_put_contents($path, json_encode(['contract_version' => 1, 'synthetic' => true, 'source' => 'fixture',
                'workspace_id' => 'synthetic', 'region' => 'eu-central-1', 'account' => 'mida-meetings', 'records' => [$this->record()]]));
            $this->artisan('mida-finance:offline', ['--file' => $path, '--from' => self::FROM, '--until' => self::UNTIL])->assertSuccessful();
        } finally {
            unlink($path);
        }
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }
}
