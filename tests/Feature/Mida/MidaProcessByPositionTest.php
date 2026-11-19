<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-101015 — «o meu processo mais recente» / «o mais antigo ainda aberto».
 * No eval a Mida chamava list_processes, a lista fechava o turno com as linhas
 * da plataforma e o detalhe (documentos, próximo passo, nota) nunca chegava.
 * get_process passa a escolher o processo pela posição, no mesmo âmbito.
 */
class MidaProcessByPositionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->manager = User::factory()->create();
        $this->manager->assignRole('CreditManager');
        $this->gc = User::factory()->create(['is_interno' => false]);
        $this->gc->assignRole('CreditTeamManager');
    }

    private function process(string $created, string $stage = 'Documentos em validação', bool $mine = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'mida-position')->first()
            ?? ProposalStatus::forceCreate(['slug' => 'mida-position', 'name' => 'Posição', 'business_sector_id' => 2]);
        $proposal = Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->manager->id, 'stage' => $stage, 'priority' => 'media',
            'credit_manager_id' => $mine ? $this->gc->id : null]);
        $proposal->forceFill(['created_at' => $created, 'updated_at' => '2026-11-01 10:00:00'])->saveQuietly();

        return $proposal;
    }

    private function getProcess(array $args): array
    {
        $result = app(MidaToolRegistry::class)->execute('get_process', $args, $this->gc);

        return [$result, json_decode($result['content'], true)];
    }

    public function test_most_recent_is_the_newest_process_the_user_sees(): void
    {
        $this->process('2026-01-10 09:00:00');
        $newest = $this->process('2026-03-10 09:00:00');
        $this->process('2026-02-10 09:00:00');
        $this->process('2026-05-10 09:00:00', mine: false); // newer, but not hers

        [$result, $data] = $this->getProcess(['which' => 'mais_recente']);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertSame($newest->id, $data['process_id']);
        // The turn is linked to the resolved process (RGPD erasure), not to an empty argument.
        $this->assertSame([$newest->id], MidaToolRegistry::proposalsTouched('get_process', ['which' => 'mais_recente'], $result));
    }

    public function test_oldest_open_skips_closed_stages(): void
    {
        $this->process('2025-01-10 09:00:00', 'Escriturado');
        $this->process('2025-02-10 09:00:00', 'Cancelado');
        $this->process('2025-03-10 09:00:00', 'Recusado RGPD');
        $this->process('2025-04-10 09:00:00', 'Descontinuado');
        $oldestOpen = $this->process('2025-06-10 09:00:00', 'Simulação banco');
        $this->process('2025-09-10 09:00:00');

        [$result, $data] = $this->getProcess(['which' => 'mais_antigo_aberto']);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertSame($oldestOpen->id, $data['process_id']);
    }

    /** Review t43/t34: a process withdrawn from Mida (RGPD) is never «o mais recente». */
    public function test_most_recent_never_picks_a_process_withdrawn_from_mida(): void
    {
        $older = $this->process('2026-01-10 09:00:00');
        $withdrawn = $this->process('2026-03-10 09:00:00');
        // The store reads lifecycles through its own connection (mida_lifecycle_gate),
        // outside this test's transaction: write the row there and remove it after.
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $store->withdrawnProcessIds();
        $gate = \Illuminate\Support\Facades\DB::connection('mida_lifecycle_gate');
        $gate->table('mida_process_lifecycles')->insert([
            'proposal_id' => $withdrawn->id, 'version' => 2, 'revoked' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $this->assertSame([$withdrawn->id], $store->withdrawnProcessIds([$withdrawn->id]), 'fixture: really withdrawn');

            [$result, $data] = $this->getProcess(['which' => 'mais_recente']);

            $this->assertTrue($result['ok'], $result['content']);
            $this->assertSame($older->id, $data['process_id']);
            $this->assertNotContains($withdrawn->id, MidaToolRegistry::proposalsTouched('get_process', ['which' => 'mais_recente'], $result));
        } finally {
            $gate->table('mida_process_lifecycles')->where('proposal_id', $withdrawn->id)->delete();
        }
    }

    public function test_an_explicit_number_wins_over_the_position_and_id_zero_does_not(): void
    {
        $old = $this->process('2026-01-10 09:00:00');
        $newest = $this->process('2026-03-10 09:00:00');

        [, $byId] = $this->getProcess(['id' => $old->id, 'which' => 'mais_recente']);
        $this->assertSame($old->id, $byId['process_id']);

        [$result, $zero] = $this->getProcess(['id' => 0, 'which' => 'mais_recente']);
        $this->assertTrue($result['ok'], $result['content']);
        $this->assertSame($newest->id, $zero['process_id']);
    }

    public function test_no_reference_and_no_position_finds_nothing(): void
    {
        $this->process('2026-01-10 09:00:00');

        $this->assertFalse($this->getProcess([])[0]['ok']);
        $this->assertFalse($this->getProcess(['which' => 'qualquer'])[0]['ok']);
    }

    public function test_nobody_in_scope_finds_nothing(): void
    {
        $this->process('2026-01-10 09:00:00', mine: false);

        $this->assertFalse($this->getProcess(['which' => 'mais_recente'])[0]['ok']);
        $this->assertFalse($this->getProcess(['which' => 'mais_antigo_aberto'])[0]['ok']);
    }
}
