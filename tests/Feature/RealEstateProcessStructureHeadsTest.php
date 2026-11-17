<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-289 — o cartão «Superior Hierárquico» do detalhe do imobiliário leva o DE e
 * o DDJ da cadeia do consultor responsável (como no crédito, PR #668). Sem
 * pagamentos: o imobiliário não os tem na aplicação.
 */
class RealEstateProcessStructureHeadsTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
    }

    private function supervisorPayload(User $viewer, int $processId): ?array
    {
        $supervisor = 'unset';
        $this->actingAs($viewer)->get(route('real-estate.process.detail', ['id' => $processId]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$supervisor) {
                $supervisor = $page->toArray()['props']['process']['supervisor'];
            });

        return $supervisor;
    }

    public function test_the_card_carries_the_de_and_the_ddj_of_the_responsible_consultants_chain(): void
    {
        $ddj = $this->userWithRole('JuniorDistrictDirector', null, ['name' => 'Dora DDJ', 'email' => 'ddj@example.test']);
        $de = $this->userWithRole('TeamDirector', $ddj, ['name' => 'Davi DE', 'email' => 'de@example.test']);
        $coordinator = $this->userWithRole('Coordinator', $de);
        $consultant = $this->userWithRole('Consultant', $coordinator);
        $process = $this->makeProcess($consultant);

        $supervisor = $this->supervisorPayload($this->userWithRole('CEO'), $process->id);

        $this->assertSame($coordinator->id, $supervisor['id']);
        $this->assertSame($de->id, $supervisor['team_director']['id']);
        $this->assertSame('Davi DE', $supervisor['team_director']['name']);
        $this->assertSame('de@example.test', $supervisor['team_director']['email']);
        $this->assertSame($ddj->id, $supervisor['district_director']['id']);
        $this->assertSame('Dora DDJ', $supervisor['district_director']['name']);
    }

    public function test_a_line_exists_only_when_that_person_exists_in_the_chain(): void
    {
        $de = $this->userWithRole('TeamDirector');
        $consultant = $this->userWithRole('Consultant', $de);
        $process = $this->makeProcess($consultant);

        $supervisor = $this->supervisorPayload($this->userWithRole('CEO'), $process->id);

        $this->assertSame($de->id, $supervisor['team_director']['id']);
        $this->assertArrayNotHasKey('district_director', $supervisor);
    }

    public function test_a_cyclic_chain_does_not_hang_the_request(): void
    {
        $a = $this->userWithRole('Coordinator');
        $b = $this->userWithRole('Coordinator', $a);
        $a->forceFill(['supervisor_id' => $b->id])->save();
        $consultant = $this->userWithRole('Consultant', $a);
        $process = $this->makeProcess($consultant);

        $supervisor = $this->supervisorPayload($this->userWithRole('CEO'), $process->id);

        $this->assertSame($a->id, $supervisor['id']);
        $this->assertArrayNotHasKey('team_director', $supervisor);
    }
}
