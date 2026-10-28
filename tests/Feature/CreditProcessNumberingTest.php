<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LF-349 "Corrigir números dos processos de crédito".
 *
 * The numbering had no test at all before this, which is how production ended
 * up with 34 unnumbered credit processes, empty-string numbers and nothing
 * preventing two processes from sharing a reference. These lock down the four
 * properties the client is actually asking for: every credit process has a
 * number, the number is unique, it never changes once assigned, and the legacy
 * LFS numbers are left alone.
 */
class CreditProcessNumberingTest extends TestCase
{
    use RefreshDatabase;

    private const SECTOR_CREDIT = 2;
    private const SECTOR_INSURANCE = 1;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSector::firstOrCreate(['id' => self::SECTOR_CREDIT], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        BusinessSector::firstOrCreate(['id' => self::SECTOR_INSURANCE], ['name' => 'Seguros', 'slug' => 'seguros']);
    }

    private function creditStatus(): ProposalStatus
    {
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

    private function makeProposal(int $sector = self::SECTOR_CREDIT, array $attributes = []): Proposal
    {
        return Proposal::create(array_merge([
            'business_sector_id' => $sector,
            'proposal_status_id' => $this->creditStatus()->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ], $attributes));
    }

    /**
     * Insert a row without going through the model, so the saving() hook does
     * not number it — this is how the 34 production rows came to exist.
     */
    private function insertUnnumbered(string $createdAt, int $sector = self::SECTOR_CREDIT): int
    {
        return DB::table('proposals')->insertGetId([
            'business_sector_id' => $sector,
            'proposal_status_id' => $this->creditStatus()->id,
            'stage'              => 'Documentos requisitados',
            'priority'           => 'media',
            'number'             => null,
            'created_at'         => $createdAt,
            'updated_at'         => $createdAt,
        ]);
    }

    public function test_credit_proposal_is_numbered_from_the_sequence_floor(): void
    {
        $proposal = $this->makeProposal();

        $this->assertSame('5001', $proposal->number);
    }

    public function test_sequence_advances_and_never_repeats(): void
    {
        $numbers = collect(range(1, 5))->map(fn () => $this->makeProposal()->number)->all();

        $this->assertSame(['5001', '5002', '5003', '5004', '5005'], $numbers);
    }

    public function test_insurance_proposals_are_not_numbered(): void
    {
        $insurance = $this->makeProposal(self::SECTOR_INSURANCE);

        $this->assertNull($insurance->number);
    }

    /**
     * The core LF-349 symptom: a process with no number renders its database id
     * as though it were the process reference.
     */
    public function test_backfill_numbers_every_unnumbered_credit_process_oldest_first(): void
    {
        $newest = $this->insertUnnumbered('2026-08-01 10:00:00');
        $oldest = $this->insertUnnumbered('2026-05-21 14:37:00');
        $middle = $this->insertUnnumbered('2026-07-05 10:08:00');

        $assigned = Proposal::backfillMissingNumbers();

        $this->assertCount(3, $assigned);
        $this->assertSame('5001', Proposal::find($oldest)->number);
        $this->assertSame('5002', Proposal::find($middle)->number);
        $this->assertSame('5003', Proposal::find($newest)->number);
    }

    public function test_backfill_leaves_insurance_and_already_numbered_processes_alone(): void
    {
        $insurance = $this->insertUnnumbered('2026-05-01 10:00:00', self::SECTOR_INSURANCE);
        $numbered  = $this->makeProposal();

        $assigned = Proposal::backfillMissingNumbers();

        $this->assertSame([], $assigned);
        $this->assertNull(Proposal::find($insurance)->number);
        $this->assertSame('5001', $numbered->fresh()->number);
    }

    public function test_backfill_dry_run_previews_without_writing(): void
    {
        $id = $this->insertUnnumbered('2026-06-01 10:00:00');

        $preview = Proposal::backfillMissingNumbers(true);

        $this->assertSame([['id' => $id, 'number' => '5001']], $preview);
        $this->assertNull(Proposal::find($id)->number);

        // And a real run afterwards produces exactly what the preview promised.
        $this->assertSame($preview, Proposal::backfillMissingNumbers());
        $this->assertSame('5001', Proposal::find($id)->number);
    }

    /**
     * Legacy LFS.mm.nnn numbers were quoted to clients for a year; the fix must
     * not renumber them, and the new sequence must not collide with them.
     */
    public function test_legacy_lfs_numbers_are_preserved_and_do_not_break_the_sequence(): void
    {
        $legacy = $this->makeProposal(self::SECTOR_CREDIT);
        DB::table('proposals')->where('id', $legacy->id)->update(['number' => 'LFS.07.004']);

        $next = $this->makeProposal();

        $this->assertSame('LFS.07.004', Proposal::find($legacy->id)->number);
        $this->assertSame('5001', $next->number);
    }

    public function test_duplicate_numbers_are_rejected_by_the_database(): void
    {
        $first = $this->makeProposal();

        $this->expectException(QueryException::class);

        DB::table('proposals')->insert([
            'business_sector_id' => self::SECTOR_CREDIT,
            'proposal_status_id' => $this->creditStatus()->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
            'number'             => $first->number,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    /**
     * The backfill must not make every affected process look freshly modified
     * the morning after the deploy — the GC sorts and scans by updated_at.
     */
    public function test_backfill_does_not_touch_updated_at(): void
    {
        $id = $this->insertUnnumbered('2026-06-01 10:00:00');
        $before = DB::table('proposals')->where('id', $id)->value('updated_at');

        Proposal::backfillMissingNumbers();

        $this->assertSame('5001', Proposal::find($id)->number);
        $this->assertSame($before, DB::table('proposals')->where('id', $id)->value('updated_at'));
    }

    /**
     * Several unnumbered processes must not all collapse onto NULL-is-unique
     * being the only thing keeping them apart — the unique index has to tolerate
     * many NULLs (insurance relies on it).
     */
    public function test_many_processes_without_a_number_coexist(): void
    {
        $this->insertUnnumbered('2026-05-01 10:00:00', self::SECTOR_INSURANCE);
        $this->insertUnnumbered('2026-05-02 10:00:00', self::SECTOR_INSURANCE);
        $this->insertUnnumbered('2026-05-03 10:00:00', self::SECTOR_INSURANCE);

        $this->assertSame(3, Proposal::whereNull('number')->count());
    }

    /**
     * LF-100571. Deleting the highest-numbered process used to hand its number
     * to the next one (on DEV, 5071 went from a deleted process to a new one),
     * so every link issued by number for the deleted process opened the new
     * one. A number, once given, is never given again.
     */
    public function test_the_number_of_a_deleted_process_is_never_given_again(): void
    {
        $this->makeProposal();
        $this->makeProposal();
        $last = $this->makeProposal();
        $this->assertSame('5003', $last->number);

        $last->delete();

        $this->assertSame('5004', $this->makeProposal()->number);
    }

    public function test_deleting_an_older_process_or_an_insurance_one_does_not_move_the_sequence(): void
    {
        $first = $this->makeProposal();
        $this->makeProposal();
        $insurance = $this->makeProposal(self::SECTOR_INSURANCE);

        $first->delete();
        $insurance->delete();

        $this->assertSame('5003', $this->makeProposal()->number);
    }

    /**
     * The migration seeds the one 'credit' row from the highest number in use,
     * so generateNumber() can lock it from the first create after the deploy
     * (an unlocked read let a create overlapping a delete take the deleted
     * number). Replaying the migration keeps a single row.
     */
    public function test_the_migration_seeds_one_credit_row_from_the_highest_number(): void
    {
        $this->makeProposal();
        $this->makeProposal();
        $this->makeProposal(self::SECTOR_INSURANCE);
        DB::table('process_number_sequences')->delete();

        $migration = require database_path('migrations/2026_10_28_220000_create_process_number_sequences_table.php');
        $migration->up();
        $migration->up();

        $rows = DB::table('process_number_sequences')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('credit', $rows[0]->scope);
        $this->assertSame(5002, (int) $rows[0]->last_number);
    }

    public function test_deleting_raises_the_seeded_row_instead_of_adding_another(): void
    {
        $this->makeProposal();
        $last = $this->makeProposal();

        $last->delete();

        $rows = DB::table('process_number_sequences')->where('scope', 'credit')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(5002, (int) $rows[0]->last_number);
        $this->assertSame('5003', $this->makeProposal()->number);
    }

    public function test_the_ceo_deleting_the_last_process_from_the_detail_page_does_not_free_its_number(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $ceo = \App\Models\User::factory()->create();
        $ceo->assignRole('CEO');

        $this->makeProposal();
        $last = $this->makeProposal();
        $this->assertSame('5002', $last->number);

        // As the page sends it: an Inertia visit (router.delete).
        $this->actingAs($ceo)->withHeader('X-Inertia', 'true')
            ->delete('/processos/' . $last->id)->assertRedirect(route('processes'));
        $this->assertNull(Proposal::find($last->id));

        $this->assertSame('5003', $this->makeProposal()->number);
    }
}
