<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use App\Support\BankEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-267 + LF-1142 — "Crédito Pessoal" is sold exclusively through Novo Banco.
 *
 * Before this rule existed the labels said so everywhere and nothing enforced
 * it, with the effect INVERTED: the process could be sent to any of the six
 * contacted banks, and could not be sent to Novo Banco, which was not a
 * registered bank at all.
 *
 * LF-1142 then moved the rule to the right product: #209 had hung it on
 * «Crédito ao Consumo», which is the EMPRESARIAL product and reaches every
 * bank. Every case below is therefore mirrored — «Crédito Pessoal» is the
 * restricted one, «Crédito ao Consumo» is the control.
 *
 * The restriction lives on the server on purpose. sendDocumentsToBanks trusts
 * the posted recipients and dispatchBankDocuments() updateOrCreates a
 * bank_contacts row from whatever bank_name arrives, so a screen-only rule
 * would be bypassed by a direct POST and would register a phantom bank on the
 * way. Every test here therefore posts to the endpoint rather than driving UI.
 */
class NovoBancoExclusiveProductTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // O detalhe do processo monta o menu lateral a partir do conjunto
        // completo de papéis, por isso não chega criar os quatro que este teste
        // usa — mesmo padrão do BankCommunicationTest.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(string $financingType, string $stage = 'Documentos Aprovados'): Proposal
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
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 12000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    /** @return array<int, array<string, string>> */
    private function recipients(string $bankName, string $email): array
    {
        return [['bank_name' => $bankName, 'email' => $email]];
    }

    // ---- The rule itself ----

    public function test_the_registry_knows_novo_banco(): void
    {
        // The migration has to have provisioned it, or restricting to Novo Banco
        // would leave the GC with an empty list.
        $this->assertTrue(
            BankContact::where('bank_name', 'NOVOBANCO')->exists(),
            'Novo Banco tem de existir no registo de bancos.'
        );
    }

    public function test_the_rule_matches_however_the_bank_is_spelled(): void
    {
        foreach (['Novo Banco', 'NOVOBANCO', 'novobanco', 'NB'] as $spelling) {
            $this->assertTrue(
                BankEligibility::allows('Crédito Pessoal', $spelling),
                "«{$spelling}» devia ser reconhecido como Novo Banco."
            );
        }

        $this->assertFalse(BankEligibility::allows('Crédito Pessoal', 'CGD'));
    }

    public function test_an_unrestricted_product_allows_every_bank(): void
    {
        // The guard must never become a whitelist for the other products, or
        // landing a new financing type would silently block its sends.
        foreach (['CGD', 'BPI', 'Novo Banco'] as $bank) {
            $this->assertTrue(BankEligibility::allows('Crédito ao Consumo', $bank));
            $this->assertTrue(BankEligibility::allows(null, $bank));
        }
    }

    // ---- Sending documents to banks ----

    public function test_a_personal_credit_process_cannot_be_sent_to_another_bank(): void
    {
        $proposal = $this->makeProcess('Crédito Pessoal');

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Segue o processo.',
                'recipients' => $this->recipients('CGD', 'gestor@cgd-teste.pt'),
            ])
            ->assertSessionHasErrors('recipients');
    }

    public function test_a_refused_send_does_not_register_a_phantom_bank(): void
    {
        // dispatchBankDocuments()/scheduleBankSend() updateOrCreate a
        // bank_contacts row from whatever bank_name arrives, so a refusal that
        // happened after that write would quietly add a bank to the registry
        // for every typo or probe. The guard has to run first.
        $proposal = $this->makeProcess('Crédito Pessoal');

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Segue o processo.',
                'recipients' => $this->recipients('Banco Que Não Existe', 'gestor@nao-existe.pt'),
            ])
            ->assertSessionHasErrors('recipients');

        $this->assertFalse(
            BankContact::where('bank_name', 'Banco Que Não Existe')->exists(),
            'Um envio recusado não pode deixar o banco registado.'
        );
    }

    public function test_a_personal_credit_process_can_be_sent_to_novo_banco(): void
    {
        $proposal = $this->makeProcess('Crédito Pessoal');

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Segue o processo.',
                'recipients' => $this->recipients('Novo Banco', 'gestor@novobanco-teste.pt'),
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_another_product_is_unaffected(): void
    {
        // The regression guard: the rule must not leak onto the other products.
        $proposal = $this->makeProcess('Crédito ao Consumo');

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Segue o processo.',
                'recipients' => $this->recipients('CGD', 'gestor@cgd-teste.pt'),
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_a_scheduled_send_obeys_the_same_rule(): void
    {
        $proposal = $this->makeProcess('Crédito Pessoal');

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Segue o processo.',
                'recipients'   => $this->recipients('BPI', 'gestor@bpi-teste.pt'),
                'scheduled_at' => now()->addDay()->toDateTimeString(),
            ])
            ->assertSessionHasErrors('recipients');

        // Nothing may be parked for later either — the scheduler replays this
        // payload verbatim, so a row written here would go out unchecked.
        $this->assertSame(0, ScheduledBankSend::where('proposal_id', $proposal->id)->count());
    }

    // ---- What the process detail page is even allowed to offer ----

    /**
     * Every bank list on the process detail has to obey the rule, not just the
     * one that sends. They are built by SEPARATE queries — bankContacts for the
     * send box and processBankManagers for the "Dados do Gestor Responsável"
     * matrix — and filtering only the first left the matrix offering the gestor
     * of six banks this process can never reach. Ricardo found it on screen.
     */
    public function test_every_bank_list_on_the_detail_page_is_narrowed(): void
    {
        $proposal = $this->makeProcess('Crédito Pessoal');

        $props = $this->actingAs($this->creditManager)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(['NOVOBANCO'], collect($props['bankContacts'])->pluck('bank_name')->all());
        $this->assertSame(['NOVOBANCO'], collect($props['processBankManagers'])->pluck('bank_name')->all());

        // The column the Mapa de Simulações starts from, so a blank map opens on
        // the only bank the process may use instead of six it may not.
        $this->assertSame('NOVOBANCO', $props['exclusiveBankColumn']);
    }

    public function test_another_product_still_sees_every_bank_on_the_detail_page(): void
    {
        $proposal = $this->makeProcess('Crédito ao Consumo');

        $props = $this->actingAs($this->creditManager)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertGreaterThan(1, count($props['bankContacts']));
        $this->assertGreaterThan(1, count($props['processBankManagers']));
        $this->assertNull($props['exclusiveBankColumn'], 'Sem banco exclusivo, o mapa mantém as colunas por omissão.');
    }

    // ---- The client's own choice ----

    public function test_the_client_cannot_choose_another_bank(): void
    {
        $proposal = $this->makeProcess('Crédito Pessoal', 'Simulação de Bancos Enviada');

        // The map columns are free text: this is a map filled in before the rule
        // existed, offering a bank this product may not use.
        //
        // Colunas COMPARÁVEIS de propósito (prestação + seguro de vida +
        // multirriscos + duração). Desde o #207 um cenário só é publicável se
        // pelo menos uma coluna produzir um total comparável, e um cenário não
        // publicável não «resolve» — a página do cliente devolve «Esta simulação
        // já não está disponível» antes sequer de chegar à regra do banco, o que
        // fazia este teste passar pela razão errada na primeira metade e falhar
        // na segunda (falha já presente em main).
        foreach (['NOVOBANCO', 'CGD'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id'    => $proposal->id,
                'scenario_index' => 0,
                'scenario_name'  => 'Cenário 1',
                'bank_name'      => $bank,
                'prestacao'      => '250,00€',
                'duracao'        => '5',
                'seguro_vida'    => '40,00€',
                'multirriscos'   => '20,00€',
            ]);
        }

        $token = 'test-token-' . $proposal->id . str_repeat('x', 40);
        $proposal->forceFill([
            'bank_choice_token'          => $token,
            'bank_choice_sent_at'        => now(),
            'bank_choice_scenario_index' => 0,
        ])->save();

        // LF-100234: um banco sem FINE deixou de ser uma escolha válida. Este
        // teste é sobre a exclusividade do NovoBanco, não sobre FINEs — dar
        // FINE às duas colunas mantém-no a testar só isso.
        foreach (['NOVOBANCO', 'CGD'] as $bank) {
            BankFine::create([
                'proposal_id' => $proposal->id,
                'bank_name'   => $bank,
                'path'        => 'test/fake-fine.pdf',
            ]);
        }

        $this->post(route('public.bank-choice.choose', ['token' => $token]), ['bank_name' => 'CGD'])
            ->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);

        // The allowed one still goes through.
        $this->post(route('public.bank-choice.choose', ['token' => $token]), ['bank_name' => 'NOVOBANCO'])
            ->assertSessionHasNoErrors();

        $this->assertSame('NOVOBANCO', $proposal->fresh()->selected_bank_name);
    }
}
