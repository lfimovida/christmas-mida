<?php

namespace Tests\Feature;

use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalBankManager;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Revisão do #190, M-3 — o override do "Gestor Responsável" POR PROCESSO
 * (proposal_bank_managers) tem de mandar sobre o cadastro global do banco
 * (bank_contacts). O #190 inverteu a precedência e tirou a matriz da página, o
 * que deixou a tabela write-only: a rota `process.update-bank-manager`
 * continuava a gravar e já ninguém lia.
 *
 * Estes testes cobrem o percurso todo: gravar pela rota, ver o valor na prop
 * `processBankManagers` de showDetail (com a marca `overrides`), e limpar o
 * override para voltar ao cadastro global. A regra campo a campo está fixada,
 * sem DB, em Tests\Unit\BankManagerPrecedenceTest.
 */
class BankManagerOverrideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // showDetail percorre muitos papéis (ProcessAssignmentService).
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function ceo(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        return $user;
    }

    private function makeProposal(User $creator): Proposal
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

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        // requested_capital tem de existir, senão showDetail rebenta ao ler
        // proposalDetails->accountHolders.
        $funding = new FundingProposal();
        $funding->proposal_id = $proposal->id;
        $funding->requested_capital = 100000;
        $funding->save();

        return $proposal->fresh();
    }

    /**
     * Os bancos já vêm da migração (CGD, BPI, …); aqui só se preenche o cadastro
     * GLOBAL dos dois que os testes usam.
     */
    private function seedGlobalContacts(): void
    {
        BankContact::updateOrCreate(['bank_name' => 'CGD'], [
            'email' => 'global@cgd.pt',
            'gestor_nome' => 'Global Silva',
            'gestor_contacto' => '210000000',
        ]);
        BankContact::updateOrCreate(['bank_name' => 'BPI'], [
            'email' => 'global@bpi.pt',
            'gestor_nome' => 'Global Costa',
            'gestor_contacto' => '210000001',
        ]);
    }

    /** A prop `processBankManagers` da página do processo, indexada por banco. */
    private function bankRows(User $user, Proposal $proposal): array
    {
        $response = $this->actingAs($user)->get(route('process.detail', ['processId' => $proposal->id]));
        $response->assertOk();

        $page = $response->viewData('page');
        $this->assertSame('ProcessManagement/Detail', $page['component']);

        $rows = json_decode(json_encode($page['props']['processBankManagers']), true);
        return collect($rows)->keyBy('bank_name')->all();
    }

    public function test_the_process_override_wins_and_banks_without_one_fall_back_to_the_global_record(): void
    {
        $ceo = $this->ceo();
        $proposal = $this->makeProposal($ceo);
        $this->seedGlobalContacts();

        ProposalBankManager::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'CGD',
            'gestor_nome' => 'Agência Silva',
            'email' => 'agencia@cgd.pt',
            'gestor_contacto' => '939999999',
        ]);

        $rows = $this->bankRows($ceo, $proposal);

        // CGD tem override — manda o override, e as células ficam marcadas.
        $this->assertSame('Agência Silva', $rows['CGD']['gestor_nome']);
        $this->assertSame('agencia@cgd.pt', $rows['CGD']['email']);
        $this->assertSame('939999999', $rows['CGD']['gestor_contacto']);
        $this->assertTrue($rows['CGD']['overrides']['gestor_nome']);
        $this->assertTrue($rows['CGD']['overrides']['email']);

        // BPI não tem — vem do cadastro global, sem marca.
        $this->assertSame('Global Costa', $rows['BPI']['gestor_nome']);
        $this->assertSame('global@bpi.pt', $rows['BPI']['email']);
        $this->assertFalse($rows['BPI']['overrides']['gestor_nome']);
    }

    /** O override é POR PROCESSO: outro processo continua a ver o cadastro global. */
    public function test_the_override_does_not_leak_into_another_process(): void
    {
        $ceo = $this->ceo();
        $withOverride = $this->makeProposal($ceo);
        $other = $this->makeProposal($ceo);
        $this->seedGlobalContacts();

        ProposalBankManager::create([
            'proposal_id' => $withOverride->id,
            'bank_name' => 'CGD',
            'gestor_nome' => 'Agência Silva',
        ]);

        $rows = $this->bankRows($ceo, $other);

        $this->assertSame('Global Silva', $rows['CGD']['gestor_nome']);
        $this->assertFalse($rows['CGD']['overrides']['gestor_nome']);
    }

    /**
     * A rota de escrita voltou a ter leitor: gravar mostra, limpar (null) repõe
     * o cadastro global — que é o botão "definido neste processo ✕" da matriz.
     */
    public function test_writing_and_clearing_the_override_round_trips_through_the_page(): void
    {
        $ceo = $this->ceo();
        $proposal = $this->makeProposal($ceo);
        $this->seedGlobalContacts();

        $this->actingAs($ceo)
            ->patch(route('process.update-bank-manager', ['id' => $proposal->id]), [
                'bank_name' => 'CGD',
                'gestor_nome' => 'Agência Silva',
            ])
            ->assertRedirect();

        $rows = $this->bankRows($ceo, $proposal);
        $this->assertSame('Agência Silva', $rows['CGD']['gestor_nome']);
        $this->assertTrue($rows['CGD']['overrides']['gestor_nome']);
        // Só o nome foi sobreposto; o email continua a ser o global.
        $this->assertSame('global@cgd.pt', $rows['CGD']['email']);
        $this->assertFalse($rows['CGD']['overrides']['email']);

        $this->actingAs($ceo)
            ->patch(route('process.update-bank-manager', ['id' => $proposal->id]), [
                'bank_name' => 'CGD',
                'gestor_nome' => null,
            ])
            ->assertRedirect();

        $rows = $this->bankRows($ceo, $proposal);
        $this->assertSame('Global Silva', $rows['CGD']['gestor_nome']);
        $this->assertFalse($rows['CGD']['overrides']['gestor_nome']);
    }
}
