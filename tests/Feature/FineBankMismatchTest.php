<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * O aviso de banco trocado na análise da FINE (feedback do Francisco).
 *
 * O mutuante_nome já era extraído da FINE (Secção 1) e deitado fora: uma FINE
 * do BPI analisada na coluna da CGD passava sem um único sinal. analyzeFine
 * devolve agora bank_mismatch/fine_bank_name para o diálogo de revisão mostrar
 * um aviso — que NÃO bloqueia o "Aplicar", porque a troca é por vezes
 * intencional.
 *
 * A comparação é canónica (BankNameMatcher), e cala-se quando não tem a
 * certeza: sem mutuante_nome, sem nome de coluna, ou na pseudo-coluna "ATUAL".
 */
class FineBankMismatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['services.fine.enabled' => true]);
        Storage::fake('private');
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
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

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    /** Stub the AI/PDF pipeline: the only thing that varies here is mutuante_nome. */
    private function stubExtraction(?string $mutuanteNome): void
    {
        $this->mock(FineExtractionService::class, function ($mock) use ($mutuanteNome) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted' => [
                    'mutuante_nome' => ['value' => $mutuanteNome, 'raw' => $mutuanteNome],
                    'prazo_meses'   => ['value' => 360, 'raw' => '360'],
                ],
                'confidence'   => ['mutuante_nome' => 0.99],
                'mapped'       => ['prazo' => ['value' => '30 anos', 'source' => 'prazo_meses', 'confidence' => 0.9]],
                'scenarios'    => [],
                'raw_response' => '{}',
            ]);
        });
    }

    /** @return \Illuminate\Testing\TestResponse */
    private function analyze(?string $mutuanteNome, ?string $columnBankName)
    {
        $this->stubExtraction($mutuanteNome);

        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $gc);

        $payload = ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')];
        if ($columnBankName !== null) {
            $payload['bank_name'] = $columnBankName;
        }

        return $this->actingAs($gc)->post(route('process.analyze-fine', $proposal->id), $payload);
    }

    public function test_a_fine_from_another_bank_flags_a_mismatch(): void
    {
        $this->analyze('Banco BPI, S.A.', 'CGD')
            ->assertStatus(200)
            ->assertJson([
                'success'        => true,
                'bank_mismatch'  => true,
                'fine_bank_name' => 'Banco BPI, S.A.',
            ]);
    }

    public function test_the_same_bank_spelled_differently_does_not_flag(): void
    {
        // O ponto de usar BankNameMatcher: nome registado longo vs. cabeçalho curto.
        $this->analyze('Banco Santander Totta, S.A.', 'SANTANDER')
            ->assertStatus(200)
            ->assertJson(['bank_mismatch' => false]);

        $this->analyze('Caixa Geral de Depósitos', 'CGD')
            ->assertStatus(200)
            ->assertJson(['bank_mismatch' => false]);
    }

    public function test_an_unreadable_bank_name_stays_silent(): void
    {
        // Sem mutuante_nome não há aviso — um aviso a toda a hora ensina a GC a
        // ignorá-lo no dia em que está certo.
        $this->analyze(null, 'CGD')
            ->assertStatus(200)
            ->assertJson(['bank_mismatch' => false, 'fine_bank_name' => null]);
    }

    public function test_a_column_without_a_bank_name_stays_silent(): void
    {
        $this->analyze('Banco BPI', null)
            ->assertStatus(200)
            ->assertJson(['bank_mismatch' => false]);
    }

    public function test_the_atual_pseudo_column_stays_silent(): void
    {
        // "ATUAL" (Transferência) é o empréstimo atual do cliente, não uma coluna
        // de banco: qualquer FINE aí acusaria sempre mismatch.
        $this->analyze('Banco BPI', 'ATUAL')
            ->assertStatus(200)
            ->assertJson(['bank_mismatch' => false]);
    }
}
