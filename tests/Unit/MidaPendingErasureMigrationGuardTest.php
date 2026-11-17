<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MidaPendingErasureMigrationGuardTest extends TestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_10_10_120000_add_pending_erasure_to_mida_process_lifecycles.php');
    }

    public function test_up_refuses_missing_lifecycle_schema_instead_of_marking_an_unusable_migration_applied(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(false);
        Schema::shouldNotReceive('table');
        $this->expectException(RuntimeException::class);
        $this->migration()->up();
    }

    public function test_up_is_idempotent_when_the_column_already_exists(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(true);
        Schema::shouldReceive('hasColumn')->once()->with('mida_process_lifecycles', 'pending_erasure')->andReturn(true);
        Schema::shouldNotReceive('table');
        $this->migration()->up();
        $this->addToAssertionCount(1);
    }

    public function test_down_skips_a_column_already_removed(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(true);
        Schema::shouldReceive('hasColumn')->once()->with('mida_process_lifecycles', 'pending_erasure')->andReturn(false);
        Schema::shouldNotReceive('table');
        DB::shouldReceive('table')->never();
        $this->migration()->down();
        $this->addToAssertionCount(1);
    }

    public function test_down_cannot_remove_a_pending_erasure_plan(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(true);
        Schema::shouldReceive('hasColumn')->once()->with('mida_process_lifecycles', 'pending_erasure')->andReturn(true);
        Schema::shouldNotReceive('table');
        DB::shouldReceive('table')->once()->with('mida_process_lifecycles')->andReturnSelf();
        DB::shouldReceive('whereNotNull')->once()->with('pending_erasure')->andReturnSelf();
        DB::shouldReceive('exists')->once()->andReturn(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Resolve pending MIDA erasures');
        $this->migration()->down();
    }

    public function test_receipt_revocation_migration_is_idempotent(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(true);
        Schema::shouldReceive('hasColumn')->once()->with('mida_process_lifecycles', 'revoked_receipts')->andReturn(true);
        Schema::shouldNotReceive('table');
        $migration = require database_path('migrations/2026_10_22_100000_add_revoked_receipts_to_mida_process_lifecycles.php');
        $migration->up();
        $this->addToAssertionCount(1);
    }

    public function test_schema_rollback_cannot_remove_receipt_revocation_tombstones(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('mida_process_lifecycles')->andReturn(true);
        Schema::shouldReceive('hasColumn')->once()->with('mida_process_lifecycles', 'revoked_receipts')->andReturn(true);
        Schema::shouldNotReceive('table');
        DB::shouldReceive('table')->once()->with('mida_process_lifecycles')->andReturnSelf();
        DB::shouldReceive('whereNotNull')->once()->with('revoked_receipts')->andReturnSelf();
        DB::shouldReceive('where')->once()->with('revoked_receipts', '!=', '[]')->andReturnSelf();
        DB::shouldReceive('exists')->once()->andReturn(true);
        $migration = require database_path('migrations/2026_10_22_100000_add_revoked_receipts_to_mida_process_lifecycles.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('revocation tombstones');
        $migration->down();
    }
}
