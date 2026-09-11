<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\MockModeService;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100204 — um Consultor que também tem o papel de Formando levava HTTP 500
 * no detalhe do SEU processo real.
 *
 * MockModeService::isFormandoUser() decidia com hasRole('Trainee'), por isso
 * este utilizador ficava "em modo simulação" para o serviço, enquanto o
 * controlador (que lê o papel Consultor) o tratava como utilizador normal e
 * seguia para a base de dados — onde ensureNotMockMode() lança uma \Exception
 * nua. O modo simulação passa a ser só de quem é Formando E MAIS NADA.
 */
class TraineeAndConsultantProcessDetailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
    }

    private function makeUser(array $roles): User
    {
        $user = User::factory()->create();
        $user->assignRole($roles);

        return $user;
    }

    private function makeProcess(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        return $proposal->fresh();
    }

    public function test_a_consultant_who_is_also_a_trainee_opens_their_real_process(): void
    {
        $user = $this->makeUser(['Consultant', 'Trainee']);
        $proposal = $this->makeProcess($user);

        $response = $this->actingAs($user)->get(route('process.detail', $proposal->id));

        $response->assertOk();
        $this->assertFalse($response->viewData('page')['props']['isMock'] ?? false);
    }

    public function test_mock_mode_is_only_for_someone_who_is_a_trainee_and_nothing_else(): void
    {
        $this->actingAs($this->makeUser(['Trainee']));
        $this->assertTrue(MockModeService::isFormandoUser());
        $this->assertTrue(MockModeService::isMockModeEnabled());

        $this->actingAs($this->makeUser(['Consultant', 'Trainee']));
        $this->assertFalse(MockModeService::isFormandoUser());
        $this->assertFalse(MockModeService::isMockModeEnabled());
        MockModeService::ensureNotMockMode(); // não lança
    }
}
