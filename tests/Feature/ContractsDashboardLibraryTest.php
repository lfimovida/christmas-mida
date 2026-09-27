<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\ConsultantContract;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100291 — «Contratos - Por cargo», «Contratos - Mediadores» e o terceiro
 * bloco (chave «pdeads», no ecrã «Emissões na Real Vida») serviam os MESMOS
 * três números. Agora:
 *  - Por cargo  = por cargo da biblioteca (Consultor, DE, DDJ), finalizados de total;
 *  - Mediadores = contratos dos consultores por estado (sem linha = pendente);
 *  - Emissões   = apólices, como antes, sob a chave «emissoes».
 *
 * Os fixtures são escolhidos para cada bloco dar números diferentes, e cada
 * um traz o vizinho que NÃO pode contar: consultor arquivado com contrato
 * finalizado, e uma linha de contrato de alguém sem cargo da biblioteca (CEO).
 */
class ContractsDashboardLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'AdministrativeCoordinator', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Inactive', 'FinancialDirector'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
        foreach ([['insurance-approved', 'Aprovada'], ['insurance-pending-validation', 'Pendente'], ['insurance-refused', 'Recusada']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();
            }
        }

        $this->ceo = $this->person('CEO Teste', 'CEO');
    }

    private function person(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function contract(User $user, string $status): void
    {
        ConsultantContract::create(['user_id' => $user->id, 'status' => $status]);
    }

    private function policy(User $owner): void
    {
        static $n = 0;
        Policy::create([
            'number' => '07/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => now()->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    /** Biblioteca: 4 consultores ativos, 2 DE, 1 DDJ; 4 apólices ativas. */
    private function seedLibrary(): void
    {
        $c1 = $this->person('Consultora Finalizada', 'Consultant');
        $this->contract($c1, ConsultantContract::STATUS_FINALIZADO);
        $c2 = $this->person('Consultor Rejeitado', 'Consultant');
        $this->contract($c2, ConsultantContract::STATUS_REJEITADO);
        $this->person('Consultora Sem Linha', 'Consultant');
        $c4 = $this->person('Consultor Pendente', 'Consultant');
        $this->contract($c4, ConsultantContract::STATUS_PENDENTE);

        // Vizinhos que não contam.
        $archived = $this->person('Consultor Arquivado', 'Consultant');
        $archived->assignRole('Inactive');
        $this->contract($archived, ConsultantContract::STATUS_FINALIZADO);
        $this->contract($this->ceo, ConsultantContract::STATUS_FINALIZADO);

        $d1 = $this->person('Diretora Finalizada', 'TeamDirector');
        $this->contract($d1, ConsultantContract::STATUS_FINALIZADO);
        $this->person('Diretor Sem Linha', 'TeamDirector');
        $this->person('DDJ Sem Linha', 'JuniorDistrictDirector');

        foreach ([$c1, $c1, $c2, $d1] as $owner) {
            $this->policy($owner);
        }
    }

    public function test_the_three_blocks_are_computed_separately(): void
    {
        $this->seedLibrary();

        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'contracts')
            ->where('resultados.porcargo', [
                ['role' => 'Consultant', 'label' => 'Consultores', 'finalizados' => 1, 'total' => 4, 'value' => '1 de 4'],
                ['role' => 'TeamDirector', 'label' => 'Diretores de Equipa', 'finalizados' => 1, 'total' => 2, 'value' => '1 de 2'],
                ['role' => 'JuniorDistrictDirector', 'label' => 'Diretores Distritais Júnior', 'finalizados' => 0, 'total' => 1, 'value' => '0 de 1'],
            ])
            ->where('resultados.mediadores', [
                ['status' => 'finalizado', 'label' => 'Contratos Finalizados', 'value' => '1'],
                ['status' => 'pendente', 'label' => 'Contratos Pendentes', 'value' => '2'],
                ['status' => 'rejeitado', 'label' => 'Contratos Rejeitados', 'value' => '1'],
            ])
            ->where('resultados.emissoes.0.value', '4')
            ->missing('resultados.pdeads')
        );
    }

    /**
     * O critério do card: nenhum par de blocos serve o mesmo conjunto de
     * números sob rótulos diferentes. Âmbito positivo primeiro (cada bloco tem
     * três cartões com valores), só depois a desigualdade.
     */
    public function test_no_two_blocks_serve_the_same_numbers(): void
    {
        $this->seedLibrary();

        $props = $this->actingAs($this->ceo)->get(route('dashboard.contracts'))
            ->viewData('page')['props']['resultados'];

        $values = [];
        foreach (['porcargo', 'mediadores', 'emissoes'] as $block) {
            $this->assertCount(3, $props[$block], "{$block} tem de ter três cartões");
            $values[$block] = array_map(fn ($card) => (string) $card['value'], $props[$block]);
        }

        $this->assertNotEquals($values['porcargo'], $values['mediadores']);
        $this->assertNotEquals($values['mediadores'], $values['emissoes']);
        $this->assertNotEquals($values['porcargo'], $values['emissoes']);
    }

    /** O cartão e a lista que ele abre contam o mesmo. */
    public function test_each_card_matches_the_library_page_it_opens(): void
    {
        $this->seedLibrary();

        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['cargo' => 'Consultant', 'estado' => 'pendente']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('ConsultantContracts/Index')
                ->where('counts.total', 4)
                ->where('counts.pendente', 2)
                ->where('counts.finalizado', 1)
                ->where('counts.rejeitado', 1)
                ->has('consultants', 2)
                ->where('consultants.0.name', 'Consultor Pendente')
                ->where('consultants.1.name', 'Consultora Sem Linha')
                ->where('filters.cargo', 'Consultant')
            );

        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index', ['cargo' => 'TeamDirector']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.total', 2)
                ->where('counts.finalizado', 1)
                ->where('consultants.0.name', 'Diretor Sem Linha')
                ->where('consultants.0.role_label', 'Diretores de Equipa')
                ->where('consultants.1.name', 'Diretora Finalizada')
            );

        // Sem filtro de cargo: as 7 pessoas dos três cargos, nem o arquivado nem o CEO.
        $this->actingAs($this->ceo)
            ->get(route('consultant-contracts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.total', 7)
                ->where('counts.finalizado', 2)
            );
    }

    public function test_a_team_director_contract_can_be_uploaded_to_the_private_disk(): void
    {
        Storage::fake('private');
        $director = $this->person('Diretora Por Carregar', 'TeamDirector');

        $this->actingAs($this->ceo)
            ->post(route('consultant-contracts.store', $director->id), [
                'file' => UploadedFile::fake()->create('contrato-digitalizado.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect(route('consultant-contracts.show', $director->id));

        $contract = ConsultantContract::firstWhere('user_id', $director->id);
        $this->assertSame(ConsultantContract::STATUS_FINALIZADO, $contract->status);
        $this->assertSame('contrato-digitalizado.pdf', $contract->original_name);
        Storage::disk('private')->assertExists($contract->file_path);

        // Quem não tem cargo da biblioteca continua fora (404), e o disco público nunca é usado.
        $financial = $this->person('Diretora Financeira', 'FinancialDirector');
        $this->actingAs($this->ceo)->get(route('consultant-contracts.show', $financial->id))->assertNotFound();
    }

    public function test_library_stays_closed_to_other_roles(): void
    {
        // O middleware role: desta app devolve o utilizador para trás (302), não 403.
        $consultant = $this->person('Consultor Curioso', 'Consultant');

        $this->actingAs($consultant)->get(route('consultant-contracts.index'))->assertRedirect();
    }
}
