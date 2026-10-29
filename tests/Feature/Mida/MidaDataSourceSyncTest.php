<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDataSource;
use App\Services\Mida\MidaSourceState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MidaDataSourceSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_preserves_an_administratively_disabled_source(): void
    {
        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);
        MidaDataSource::bootstrapKnownSources();

        $this->assertFalse(MidaDataSource::where('key', 'dre')->value('enabled'));
        $this->assertTrue(MidaDataSource::where('key', 'impic')->value('enabled'));
    }

    public function test_bootstrap_is_idempotent_and_known_sources_start_never_run(): void
    {
        MidaDataSource::query()->delete();
        MidaDataSource::bootstrapKnownSources();
        MidaDataSource::bootstrapKnownSources();

        $this->assertSame(2, MidaDataSource::count());
        $this->assertSame(2, MidaDataSource::where('status', 'never_run')->count());
    }

    public function test_disabled_source_returns_a_normal_empty_summary(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $source->update(['enabled' => false]);

        $called = false;
        $summary = MidaSourceState::run($source->fresh(), function () use (&$called) {
            $called = true;
            return ['found' => 1, 'ingested' => 1, 'skipped' => 0, 'failed' => 0, 'documents' => []];
        });

        $this->assertFalse($called);
        $this->assertSame('disabled', $summary['skipped_reason']);
        $this->assertSame(0, $summary['found']);
    }

    public function test_success_with_no_new_documents_records_success(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $summary = MidaSourceState::run($source, fn () => [
            'found' => 0, 'ingested' => 0, 'skipped' => 0, 'failed' => 0, 'documents' => [],
        ]);

        $source->refresh();
        $this->assertSame('success', $source->status);
        $this->assertNotNull($source->last_attempt_at);
        $this->assertNotNull($source->last_success_at);
    }

    public function test_failure_records_sanitized_error_and_does_not_set_last_success(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        try {
            MidaSourceState::run($source, function () {
                throw new \RuntimeException('secret-token-and-stack-trace');
            });
        } catch (\RuntimeException) {
        }

        $source->refresh();
        $this->assertSame('failed', $source->status);
        $this->assertNull($source->last_success_at);
        $this->assertSame('A execução da fonte falhou.', $source->last_error);
    }

    public function test_all_failed_summary_is_failed_and_callback_sees_running_state(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $stateDuringCallback = null;
        $summary = MidaSourceState::run($source, function () use (&$stateDuringCallback) {
            $stateDuringCallback = MidaDataSource::where('key', 'dre')->value('status');
            return ['found' => 1, 'ingested' => 0, 'skipped' => 0, 'failed' => 1, 'documents' => []];
        });

        $this->assertSame('running', $stateDuringCallback);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame('failed', $source->fresh()->status);
    }

    public function test_dry_run_does_not_change_source_state(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $before = $source->fresh()->toArray();
        MidaSourceState::run($source, true, fn () => ['found' => 0, 'ingested' => 0, 'skipped' => 0, 'failed' => 0, 'documents' => []]);

        $after = $source->fresh()->toArray();
        $this->assertSame($before['status'], $after['status']);
        $this->assertSame($before['last_attempt_at'], $after['last_attempt_at']);
    }

    public function test_partial_failure_does_not_advance_last_success(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $source->update(['last_success_at' => now()->subDay()]);
        $before = $source->fresh()->last_success_at;
        MidaSourceState::run($source, fn () => [
            'found' => 2, 'ingested' => 1, 'skipped' => 0, 'failed' => 1, 'documents' => [],
        ]);

        $source->refresh();
        $this->assertSame('partial', $source->status);
        $this->assertEquals($before, $source->last_success_at);
    }

    public function test_running_source_is_not_started_again(): void
    {
        $source = MidaDataSource::where('key', 'dre')->firstOrFail();
        $source->update(['status' => 'running']);

        $called = false;
        $summary = MidaSourceState::run($source->fresh(), function () use (&$called) {
            $called = true;
            return [];
        });

        $this->assertFalse($called);
        $this->assertSame('already_running', $summary['skipped_reason']);
    }
}
