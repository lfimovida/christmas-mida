<?php

namespace Tests\Feature\Mida;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MidaErasureFairnessTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('test_lf_seguros', DB::selectOne('SELECT DATABASE() AS db')->db);
    }

    protected function tearDown(): void
    {
        DB::disconnect('mida_lifecycle_gate');
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    private function lifecycle(int $id, bool $valid): void
    {
        DB::table('mida_process_lifecycles')->insert([
            'proposal_id' => $id, 'version' => 2, 'revoked' => true,
            'pending_erasure' => json_encode(['token' => 2, 'previous_version' => 1, 'signature' => null,
                'plan' => $valid ? ['message_ids' => [], 'memory_ids' => [], 'title_ids' => []] : null]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_failed_first_plan_does_not_starve_later_plan_with_limit_one(): void
    {
        $this->lifecycle(100, false);
        $this->lifecycle(200, true);
        $this->artisan('mida:reconcile-erasures --limit=1')
            ->expectsOutput('Pending: 1; recovered: 0; retry: 1.')->assertFailed();
        $this->assertDatabaseHas('mida_process_lifecycles', ['proposal_id' => 100, 'erasure_attempts' => 1]);
        $this->artisan('mida:reconcile-erasures --limit=1')
            ->expectsOutput('Pending: 1; recovered: 1; retry: 0.')->assertSuccessful();
        $this->assertDatabaseHas('mida_process_lifecycles', ['proposal_id' => 200, 'pending_erasure' => null, 'erasure_attempts' => 1]);
        $this->assertNotNull(DB::table('mida_process_lifecycles')->where('proposal_id', 100)->value('pending_erasure'));
    }

    public function test_shared_batch_limit_and_dry_run_are_fair_across_withdrawal_and_lifecycle_plans(): void
    {
        $this->lifecycle(100, false);
        DB::table('rgpd_withdrawal_erasures')->insert([
            'proposal_id' => 200, 'consent_id' => 200,
            'mida_plan' => json_encode(['message_ids' => [], 'memory_ids' => [], 'title_ids' => []]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->artisan('mida:reconcile-erasures --dry-run --limit=1')
            ->expectsOutput('[dry-run] Pending: 1; recovered: 0; retry: 0.')->assertSuccessful();
        $this->assertDatabaseHas('mida_process_lifecycles', ['proposal_id' => 100, 'erasure_attempts' => 0]);
        $this->assertDatabaseHas('rgpd_withdrawal_erasures', ['proposal_id' => 200, 'attempts' => 0]);
        $this->artisan('mida:reconcile-erasures --limit=1')->assertFailed();
        $this->assertDatabaseHas('rgpd_withdrawal_erasures', ['proposal_id' => 200, 'attempts' => 0]);
        $this->artisan('mida:reconcile-erasures --limit=1')
            ->expectsOutput('Pending: 1; recovered: 1; retry: 0.')->assertSuccessful();
        $this->assertDatabaseMissing('rgpd_withdrawal_erasures', ['proposal_id' => 200]);
    }
}
