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
 * dados de simulação) e era lida sem condição no render. Main corrigiu-o
 * entretanto no LF-100272 ($effectiveUserIds definida antes do `if`); estes
 * testes ficam como guarda desse caminho.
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
