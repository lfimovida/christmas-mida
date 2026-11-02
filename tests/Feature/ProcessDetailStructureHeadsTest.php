<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-289 — o cartão «Superior Hierárquico» do detalhe do processo de crédito
 * passa a trazer o DE (TeamDirector) e o DDJ (JuniorDistrictDirector) da cadeia
 * de supervisores do consultor responsável, só quando existem.
 */
class ProcessDetailStructureHeadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        foreach (['CEO', 'CreditTeamManager', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function person(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        if ($supervisor) {
            $user->forceFill(['supervisor_id' => $supervisor->id])->save();
        }

        return $user->fresh();
    }

    private function makeProcess(User $consultant): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $consultant->id,
            'stage' => 'Simulação banco',
            'priority' => 'media',
            'number' => 'TST-' . uniqid(),
        ])->fresh();
    }

    private function supervisorPayload(User $consultant): ?array
    {
        $proposal = $this->makeProcess($consultant);
        $response = $this->actingAs($this->person('CEO'))
            ->get(route('process.detail', ['processId' => $proposal->id]));
        $response->assertOk();
        $props = json_decode(json_encode($response->viewData('page')['props']), true);

        return $props['proposal']['supervisor'];
    }

    public function test_full_chain_shows_the_de_and_the_ddj(): void
    {
        $ceo = $this->person('CEO');
        $ddj = $this->person('JuniorDistrictDirector', $ceo);
        $de = $this->person('TeamDirector', $ddj);
        $consultant = $this->person('Consultant', $de);

        $sup = $this->supervisorPayload($consultant);

        $this->assertSame($de->id, $sup['id'], 'o superior directo é o DE');
        $this->assertSame($de->id, $sup['team_director']['id']);
        $this->assertSame($ddj->id, $sup['district_director']['id']);
    }

    public function test_without_a_de_only_the_ddj_line_exists(): void
    {
        $ddj = $this->person('JuniorDistrictDirector');
        $consultant = $this->person('Consultant', $ddj);

        $sup = $this->supervisorPayload($consultant);

        $this->assertArrayNotHasKey('team_director', $sup);
        $this->assertSame($ddj->id, $sup['district_director']['id']);
    }

    public function test_a_chain_without_de_or_ddj_leaves_the_card_as_today(): void
    {
        $ceo = $this->person('CEO');
        $consultant = $this->person('Consultant', $ceo);

        $sup = $this->supervisorPayload($consultant);

        $this->assertSame($ceo->id, $sup['id']);
        $this->assertArrayNotHasKey('team_director', $sup);
        $this->assertArrayNotHasKey('district_director', $sup);
    }

    public function test_a_consultant_without_supervisor_has_no_card(): void
    {
        $this->assertNull($this->supervisorPayload($this->person('Consultant')));
    }

    public function test_a_cyclic_chain_terminates_and_still_finds_the_heads(): void
    {
        $de = $this->person('TeamDirector');
        $ddj = $this->person('JuniorDistrictDirector', $de);
        $de->forceFill(['supervisor_id' => $ddj->id])->save(); // ciclo de -> ddj -> de
        $consultant = $this->person('Consultant', $de);

        $sup = $this->supervisorPayload($consultant);

        $this->assertSame($de->id, $sup['team_director']['id']);
        $this->assertSame($ddj->id, $sup['district_director']['id']);
    }
}
