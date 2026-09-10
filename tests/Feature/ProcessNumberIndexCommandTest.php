<?php

namespace Tests\Feature;

use App\Console\Commands\EnsureProcessNumberIndex;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M3 — the UNIQUE index on `proposals.number` must not be able to go missing in
 * silence.
 *
 * The migration cannot create it when duplicates already exist and must not
 * throw (production migrates by hand, and the container migrates on every boot),
 * but a quiet `return` counted as a successful `up()`: the row was recorded and
 * no later boot ever retried. This command is the retry, and it runs daily.
 */
class ProcessNumberIndexCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    public function test_it_recreates_the_index_after_the_duplicates_are_reconciled(): void
    {
        $this->dropIndex();
        $this->assertFalse(EnsureProcessNumberIndex::indexExists());

        // Two processes sharing a number: the state the migration refuses to
        // index, and the state that makes a bank's [LF-n] reply ambiguous.
        $a = $this->makeProposal('5001');
        $b = $this->makeProposal('5001');

        $this->artisan('bancos:indice-numero-processo')->assertFailed();
        $this->assertFalse(
            EnsureProcessNumberIndex::indexExists(),
            'the index must not be forced onto data that cannot take it'
        );

        // A human reconciles them; the next daily run heals it with no deploy.
        DB::table('proposals')->where('id', $b->id)->update(['number' => '5002']);

        $this->artisan('bancos:indice-numero-processo')->assertSuccessful();
        $this->assertTrue(EnsureProcessNumberIndex::indexExists());
    }

    /**
     * '' is not a number to this application, but it is a value to MySQL, so two
     * blank rows blocked the index while the duplicate scan — which excluded ''
     * — named nothing at all.
     */
    public function test_blank_numbers_are_normalised_instead_of_blocking_the_index(): void
    {
        $this->dropIndex();

        $this->makeProposal('');
        $this->makeProposal('');

        $this->artisan('bancos:indice-numero-processo')->assertSuccessful();

        $this->assertTrue(EnsureProcessNumberIndex::indexExists());
        $this->assertSame(0, DB::table('proposals')->where('number', '')->count());
        $this->assertSame(2, DB::table('proposals')->whereNull('number')->count());
    }

    public function test_it_is_idempotent_when_the_index_is_already_there(): void
    {
        $this->assertTrue(EnsureProcessNumberIndex::indexExists());
        $this->artisan('bancos:indice-numero-processo')->assertSuccessful();
        $this->artisan('bancos:indice-numero-processo')->assertSuccessful();
        $this->assertTrue(EnsureProcessNumberIndex::indexExists());
    }

    private function dropIndex(): void
    {
        if (EnsureProcessNumberIndex::indexExists()) {
            Schema::table('proposals', fn ($t) => $t->dropUnique(['number']));
        }
    }

    private function makeProposal(string $number): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $p = new Proposal();
        $p->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => User::factory()->create()->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
            'number'             => $number,
        ])->save();

        // '' is falsy, so the creating hook mints a real number over it. Write
        // the value we actually want to test straight to the row.
        DB::table('proposals')->where('id', $p->id)->update(['number' => $number]);

        return $p->refresh();
    }
}
