<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-349, migration-level behaviour.
 *
 * Separate from CreditProcessNumberingTest on purpose: these cases drop and
 * recreate the unique index, and DDL implicitly commits RefreshDatabase's
 * wrapping transaction — so the usual rollback does not clean up after them and
 * tearDown has to do it by hand. Keeping that quirk in one small class stops it
 * leaking into the fast tests.
 *
 * (DatabaseMigrations is not an option here: its rollback trips over an
 * unrelated pre-existing migration whose down() cannot drop an index still
 * needed by a foreign key.)
 */
class CreditProcessNumberingMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const SECTOR_CREDIT = 2;

    protected function tearDown(): void
    {
        // The DDL above committed the test transaction, so restore the shared
        // state explicitly rather than relying on the rollback.
        DB::table('proposals')->delete();

        if (!Schema::hasIndex('proposals', 'proposals_number_unique')) {
            DB::statement('ALTER TABLE proposals ADD UNIQUE proposals_number_unique (number)');
        }

        parent::tearDown();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_08_23_090000_fix_credit_process_numbers.php');
    }

    private function creditStatus(): ProposalStatus
    {
        BusinessSector::firstOrCreate(['id' => self::SECTOR_CREDIT], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => self::SECTOR_CREDIT,
            ])->save();
        }

        return $status;
    }

    private function insertUnnumbered(string $createdAt): int
    {
        return DB::table('proposals')->insertGetId([
            'business_sector_id' => self::SECTOR_CREDIT,
            'proposal_status_id' => $this->creditStatus()->id,
            'stage'              => 'Documentos requisitados',
            'priority'           => 'media',
            'number'             => null,
            'created_at'         => $createdAt,
            'updated_at'         => $createdAt,
        ]);
    }

    /**
     * Drop the index the migration already created, then plant a duplicate, so
     * up() can be run against the state it is meant to repair.
     *
     * @return array{0: int, 1: int} older and newer row ids
     */
    private function seedDuplicate(string $number): array
    {
        DB::statement('ALTER TABLE proposals DROP INDEX proposals_number_unique');

        $older = $this->insertUnnumbered('2026-02-01 10:00:00');
        $newer = $this->insertUnnumbered('2026-03-01 10:00:00');

        DB::table('proposals')->whereIn('id', [$older, $newer])->update(['number' => $number]);

        return [$older, $newer];
    }

    private function uniqueIndexCount(): int
    {
        // SHOW INDEX, not information_schema: the latter is slow enough on
        // MariaDB to look like the suite has hung.
        return Schema::hasIndex('proposals', 'proposals_number_unique') ? 1 : 0;
    }

    /**
     * Production carries exactly one bare 5xxx number, so any duplicate existing
     * today is necessarily legacy-vs-legacy. Auto-resolving one would silently
     * rewrite an LFS number already quoted to the client, the bank and the
     * process documents, leaving only a log line as evidence — so the migration
     * stops and lets a human decide which process keeps it.
     */
    public function test_a_duplicated_legacy_number_aborts_the_migration(): void
    {
        $this->seedDuplicate('LFS.02.001');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/LFS\.02\.001/');

        $this->migration()->up();
    }

    /**
     * A bare-sequence duplicate can only come from the new scheme's race, where
     * neither value carries any history — those still resolve automatically.
     */
    public function test_a_duplicated_bare_number_is_resolved_automatically(): void
    {
        [$older, $newer] = $this->seedDuplicate('5001');

        $this->migration()->up();

        $this->assertSame('5001', Proposal::find($older)->number);
        $this->assertNotSame('5001', Proposal::find($newer)->number);
        $this->assertSame(1, $this->uniqueIndexCount());
    }

    /**
     * Creating the index is DDL and therefore outside the transaction the other
     * phases run in: a crash between phases can leave the index in place with
     * the migration unrecorded, and the retry must not die on
     * "1061 Duplicate key name".
     */
    public function test_the_migration_is_safe_to_run_again(): void
    {
        $id = $this->insertUnnumbered('2026-06-01 10:00:00');

        // The index already exists (the suite migrated), so this IS the re-run.
        $this->migration()->up();

        $this->assertSame('5001', Proposal::find($id)->number);
        $this->assertSame(1, $this->uniqueIndexCount());
    }

    /**
     * And a re-run after the index was lost still restores it.
     */
    public function test_the_migration_recreates_a_missing_index(): void
    {
        DB::statement('ALTER TABLE proposals DROP INDEX proposals_number_unique');
        $this->assertSame(0, $this->uniqueIndexCount());

        $this->migration()->up();

        $this->assertSame(1, $this->uniqueIndexCount());
    }
}
