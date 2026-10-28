<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaPrivateQueries;
use App\Services\Mida\MidaPrivateQueryException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MariaDB >= 11.6.2 (innodb_snapshot_isolation=ON, prod/stagings/tests on
 * 11.8): a locking read of a row another connection committed after this
 * transaction's snapshot fails with 1020, where MySQL 8 returns the current
 * row. Mida's private sections rely on those current reads inside an older
 * REPEATABLE READ snapshot the caller owns.
 */
class MidaPrivateQueriesSnapshotIsolationTest extends TestCase
{
    use DatabaseTruncation;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        \Tests\Support\MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function snapshotIsolation(): ?int
    {
        try {
            return (int) DB::selectOne('SELECT @@session.innodb_snapshot_isolation AS value')->value;
        } catch (QueryException) {
            return null;
        }
    }

    /** Two real sessions: the caller's old RR snapshot, and a committed change on the other. */
    private function oldSnapshotAfterConcurrentCleanup(): Connection
    {
        if ($this->snapshotIsolation() !== 1) {
            $this->markTestSkipped('Needs MariaDB >= 11.6.2 with innodb_snapshot_isolation=ON.');
        }
        $other = app(MidaFragmentStore::class)->lifecycleConnection();
        $this->assertNotSame(spl_object_id(DB::connection()->getPdo()), spl_object_id($other->getPdo()));
        foreach ([1 => 1, 2 => 1, 3 => 1] as $id => $version) {
            DB::table('mida_process_lifecycles')->insert(['proposal_id' => $id, 'version' => $version, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        $this->assertCount(3, DB::table('mida_process_lifecycles')->get());
        $other->table('mida_process_lifecycles')->where('proposal_id', 1)->update(['version' => 2, 'revoked' => true]);
        $other->table('mida_process_lifecycles')->where('proposal_id', 2)->delete();

        return $other;
    }

    public function test_the_scenario_really_raises_1020_outside_a_private_section(): void
    {
        $this->oldSnapshotAfterConcurrentCleanup();
        try {
            DB::table('mida_process_lifecycles')->where('proposal_id', 1)->lockForUpdate()->first();
            $this->fail('MariaDB snapshot isolation must refuse the locking read.');
        } catch (QueryException $exception) {
            $this->assertSame(1020, (int) $exception->errorInfo[1]);
        }
    }

    public function test_a_private_section_reads_current_rows_inside_an_old_snapshot_and_deleted_rows_stay_gone(): void
    {
        $this->oldSnapshotAfterConcurrentCleanup();
        DB::table('mida_process_lifecycles')->insert(['proposal_id' => 4, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);

        $current = MidaPrivateQueries::run(function (): array {
            $rows = DB::table('mida_process_lifecycles')->whereIn('proposal_id', [1, 2, 3, 4])->lockForUpdate()->get()->keyBy('proposal_id');
            // A write on the concurrently changed row succeeds too (no 1020).
            DB::table('mida_process_lifecycles')->where('proposal_id', 1)->update(['updated_at' => now()]);

            return $rows->map(fn ($row) => [(int) $row->version, (bool) $row->revoked])->all();
        });

        // Revoked by the other session: the current row, never the snapshot's.
        $this->assertSame([2, true], $current[1]);
        // Deleted by the other session: absent, not resurrected from the snapshot.
        $this->assertArrayNotHasKey(2, $current);
        $this->assertSame([1, false], $current[3]);
        // The caller's own uncommitted insert stays visible.
        $this->assertSame([1, false], $current[4]);
        // The caller's own plain reads keep their snapshot, and the session is
        // back on snapshot isolation once the section ends.
        $this->assertNotNull(DB::table('mida_process_lifecycles')->where('proposal_id', 2)->first());
        $this->assertSame(1, $this->snapshotIsolation());
    }

    public function test_nested_sections_restore_snapshot_isolation_only_at_the_outermost_end(): void
    {
        $other = $this->oldSnapshotAfterConcurrentCleanup();
        MidaPrivateQueries::run(function () use ($other): void {
            MidaPrivateQueries::run(fn () => DB::table('mida_process_lifecycles')->where('proposal_id', 1)->lockForUpdate()->first(), $other);
            $this->assertSame(0, $this->snapshotIsolation());
            $this->assertSame(2, (int) DB::table('mida_process_lifecycles')->where('proposal_id', 1)->lockForUpdate()->value('version'));
        });
        $this->assertSame(1, $this->snapshotIsolation());
    }

    public function test_a_1020_that_still_escapes_keeps_its_transaction_retry_code_without_sql(): void
    {
        $this->oldSnapshotAfterConcurrentCleanup();
        try {
            MidaPrivateQueries::run(function (): void {
                DB::statement('SET SESSION innodb_snapshot_isolation = ON');
                DB::table('mida_process_lifecycles')->where('proposal_id', 1)->lockForUpdate()->first();
            });
            $this->fail('The forced 1020 must escape.');
        } catch (MidaPrivateQueryException $exception) {
            $this->assertSame(1020, $exception->getCode());
            $this->assertStringNotContainsString('mida_process_lifecycles', $exception->getMessage());
        }
        $this->assertSame(1, $this->snapshotIsolation());
    }
}
