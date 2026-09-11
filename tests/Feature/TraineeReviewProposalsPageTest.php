<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100207 — um Formando que abria /proposta/revisao levava HTTP 500:
 * `Undefined variable $requestedUserIds`. A variável só era atribuída dentro
 * do bloco que monta as queries reais (que o Formando salta, porque só vê
 * dados de simulação) e era lida sem condição no render.
 */
class TraineeReviewProposalsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    public function test_a_trainee_opens_the_review_page(): void
    {
        $trainee = User::factory()->create(['can_access_insurance' => true]);
        $trainee->assignRole('Trainee');

        $response = $this->actingAs($trainee)->get(route('proposal.review'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertSame('Trainee', $props['userRole']);
        $this->assertNull($props['selectedUserIds']);
        $this->assertNull($props['teamFilter']);
    }

    /**
     * Revisão E3 — um Formando que TAMBÉM tem um papel que esta página não
     * conhece (Agente Imobiliário) deixou de estar em modo de treino com o
     * LF-100204, mas continua a cair no ramo do Formando, que salta as queries
     * reais. Sem nada a explicar, o ecrã ficava simplesmente vazio.
     */
    public function test_a_trainee_with_another_role_is_told_why_the_page_is_empty(): void
    {
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole(['Trainee', 'RealEstateAgent']);

        $response = $this->actingAs($user)->get(route('proposal.review'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertFalse($props['mockModeEnabled'], 'Com um segundo papel, o modo de treino está desligado.');
        $this->assertTrue($props['traineeSandboxDisabled'], 'E a página tem de o dizer, em vez de ficar vazia sem explicação.');
    }

    /** Um Formando puro continua com o modo de treino — e sem o aviso do E3. */
    public function test_a_trainee_only_user_keeps_the_sandbox_and_needs_no_explanation(): void
    {
        $trainee = User::factory()->create(['can_access_insurance' => true]);
        $trainee->assignRole('Trainee');

        $props = $this->actingAs($trainee)->get(route('proposal.review'))->viewData('page')['props'];

        $this->assertTrue($props['mockModeEnabled']);
        $this->assertFalse($props['traineeSandboxDisabled']);
    }

    /**
     * Um user_ids na URL não pode fazer um Formando ver um filtro que não foi
     * aplicado — ele não tem query nenhuma para estreitar.
     */
    public function test_a_hand_typed_user_filter_is_not_announced_to_a_trainee(): void
    {
        $trainee = User::factory()->create(['can_access_insurance' => true]);
        $trainee->assignRole('Trainee');

        $response = $this->actingAs($trainee)->get(route('proposal.review', ['user_ids' => '1,2,3']));

        $response->assertOk();
        $this->assertNull($response->viewData('page')['props']['selectedUserIds']);
    }
}
