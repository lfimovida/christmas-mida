<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The public bank-choice flow (LF-100065): the report email carries a
 * tokenized link to the "Simulações e Comparações" page, where the client
 * confirms the bank — recording the pick, advancing the stage to "Banco
 * Selecionado" and notifying the staff. The GC can reopen the choice.
 */
class BankChoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // The staff notification type, minimal (the full seeder is heavy).
        $type = EmailNotificationType::create([
            'key'         => 'funding_bank_selected',
            'name'        => 'Cliente Escolheu o Banco (Notificação ao Staff)',
            'description' => 'test',
            'category'    => 'financing',
            'is_active'   => true,
        ]);
        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'         => true,
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CreditManager'],
            'recipient_emails'   => [],
            'user_related_field' => null,
        ]);

        // LF-100094: o envio do relatório ao cliente passou a estar sujeito ao
        // portão das Definições de Email (tipo "client_report_sent"). Esse tipo já
        // é semeado pela migração 2026_08_14_130000 (ligado por defeito), por isso
        // o teste de envio continua a exercer o caminho feliz sem seed extra.
    }

    /** A funding process with a two-bank scenario and a choice token. */
    private function makeProcess(string $stage = 'Simulação de Bancos Enviada'): Proposal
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
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste: OutgoingSendGuardsTest).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            // LF-1142: tipo sem banco exclusivo. O «Crédito Pessoal» passou a ser o
            // produto exclusivo do Novo Banco (App\Support\BankEligibility) e este
            // teste exercita envios/escolhas noutros bancos.
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id'    => $proposal->id,
                'scenario_index' => 0,
                'scenario_name'  => 'Cenário 1',
                'bank_name'      => $bank,
                'prestacao'      => '350,00€',
                'duracao'        => '30',
                // As três parcelas do total mensal têm de estar preenchidas
                // para a coluna ser COMPARÁVEL e o cenário publicável (H1).
                'seguro_vida'    => '40,00€',
                'multirriscos'   => '20,00€',
            ]);
            // LF-100234: um banco sem FINE deixou de ser uma opção selecionável.
            // Este ficheiro testa outras coisas (avanço de etapa, reabertura,
            // ...) — dar FINE às duas colunas por omissão mantém esses testes a
            // testar o que sempre testaram.
            BankFine::create([
                'proposal_id' => $proposal->id,
                'bank_name'   => $bank,
                'path'        => 'test/fake-fine.pdf',
            ]);
        }

        $proposal->forceFill([
            'bank_choice_token'          => 'test-token-' . $proposal->id . str_repeat('x', 40),
            'bank_choice_sent_at'        => now(),
            'bank_choice_scenario_index' => 0,
        ])->save();

        return $proposal->fresh();
    }

    // -- Page ---------------------------------------------------------------

    public function test_an_invalid_token_is_a_404(): void
    {
        $this->get(route('public.bank-choice.show', ['token' => str_repeat('z', 64)]))
            ->assertNotFound();
    }

    public function test_the_page_renders_with_the_scenario(): void
    {
        $proposal = $this->makeProcess();

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk();
    }

    public function test_an_open_process_shows_the_map(): void
    {
        $proposal = $this->makeProcess();

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/BankChoice')
                ->missing('linkUnavailable')
                ->where('isClosed', false)
                ->where('clientName', 'João Silva')
                ->has('scenarios', 1));
    }

    /**
     * LF-100127: o token não expira, por isso um processo fechado tem de fechar
     * a página — não só a escolha. Nada do processo segue para o cliente: nem
     * o nome, nem o número, nem o mapa, nem a lista de FINEs.
     */
    public function test_a_terminal_process_shows_the_unavailable_page_and_nothing_of_the_process(): void
    {
        foreach (['Escriturado', 'Cancelado', 'Descontinuado'] as $stage) {
            $proposal = $this->makeProcess($stage);

            $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Public/BankChoice')
                    ->where('linkUnavailable', true)
                    ->where('isClosed', true)
                    ->missing('clientName')
                    ->missing('processNumber')
                    ->missing('scenarios')
                    ->missing('scenario')
                    ->missing('finesByBank'));
        }
    }

    // -- Choosing -----------------------------------------------------------

    public function test_choosing_records_the_bank_and_advances_the_stage(): void
    {
        $proposal = $this->makeProcess();

        Notification::fake();

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'CGD',
        ])->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertSame('CGD', $fresh->selected_bank_name);
        $this->assertNotNull($fresh->bank_selected_at);
        $this->assertSame('Banco Selecionado', $fresh->stage);
        $this->assertSame('Banco', $fresh->pending_side);
        $this->assertDatabaseHas('proposal_status_histories', [
            'proposal_id' => $proposal->id,
            'description' => 'Cliente escolheu o banco CGD. Processo avançou para Banco Selecionado.',
        ]);
        Notification::assertSentTo(
            $this->creditManager,
            \App\Notifications\FundingBankSelectedNotification::class
        );
    }

    public function test_a_second_choice_is_refused(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['selected_bank_name' => 'BPI', 'bank_selected_at' => now()])->save();

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'CGD',
        ])->assertSessionHasErrors('bank_name');

        $this->assertSame('BPI', $proposal->fresh()->selected_bank_name);
    }

    public function test_a_bank_outside_the_scenario_and_the_pseudo_bank_are_refused(): void
    {
        $proposal = $this->makeProcess();

        foreach (['Banco Inventado', 'ATUAL'] as $bad) {
            $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
                'bank_name' => $bad,
            ])->assertSessionHasErrors('bank_name');
        }

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_a_terminal_process_refuses_the_choice(): void
    {
        $proposal = $this->makeProcess('Cancelado');

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'CGD',
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_choosing_from_a_later_stage_records_but_never_moves_the_stage(): void
    {
        $proposal = $this->makeProcess('Crédito Aprovado');

        Notification::fake();

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'CGD',
        ])->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertSame('CGD', $fresh->selected_bank_name);
        $this->assertSame('Crédito Aprovado', $fresh->stage);
    }

    // -- FINEs --------------------------------------------------------------

    public function test_a_fine_streams_only_for_its_own_process(): void
    {
        Storage::fake('public');

        $proposal = $this->makeProcess();
        $other = $this->makeProcess();

        Storage::disk('public')->put('fines/test.pdf', '%PDF-1.4 fine');
        $fine = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name'   => 'CGD',
            'path'        => 'fines/test.pdf',
        ]);

        $this->get(route('public.bank-choice.fine', ['token' => $proposal->bank_choice_token, 'fineId' => $fine->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get(route('public.bank-choice.fine', ['token' => $other->bank_choice_token, 'fineId' => $fine->id]))
            ->assertNotFound();
    }

    /** LF-100127: a FINE de um processo fechado não sai, mesmo com o token certo. */
    public function test_a_terminal_process_no_longer_serves_its_fines(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('fines/test.pdf', '%PDF-1.4 fine');

        $proposal = $this->makeProcess();
        $fine = BankFine::where('proposal_id', $proposal->id)->where('bank_name', 'CGD')->firstOrFail();
        $fine->forceFill(['path' => 'fines/test.pdf'])->save();
        $url = route('public.bank-choice.fine', ['token' => $proposal->bank_choice_token, 'fineId' => $fine->id]);

        // O controlo: aberto, a mesma FINE serve.
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        foreach (['Escriturado', 'Cancelado', 'Descontinuado'] as $stage) {
            $proposal->forceFill(['stage' => $stage])->save();
            $this->get($url)->assertNotFound();
        }
    }

    // -- Reopening (staff) --------------------------------------------------

    public function test_the_gc_can_reopen_the_choice(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'selected_bank_name'                 => 'CGD',
            'bank_selected_at'                   => now(),
            'bank_selected_scenario_index'       => 0,
            'bank_selected_scenario_fingerprint' => 'type:fixa',
        ])->save();

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-choice.reopen', ['id' => $proposal->id]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->selected_bank_name);
        $this->assertNull($fresh->bank_selected_at);
        // LF-1109: the scenario goes with the choice — a stale one would be read
        // by the map highlight after the client chooses again.
        $this->assertNull($fresh->bank_selected_scenario_index);
        $this->assertNull($fresh->bank_selected_scenario_fingerprint);
        // Reopening never touches the stage — that is the GC's manual call.
        $this->assertSame('Simulação de Bancos Enviada', $fresh->stage);
        $this->assertDatabaseHas('proposal_status_histories', [
            'proposal_id' => $proposal->id,
            'description' => 'Escolha do banco reaberta (o cliente tinha escolhido CGD).',
        ]);
    }

    public function test_a_consultant_cannot_reopen_the_choice(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['selected_bank_name' => 'CGD', 'bank_selected_at' => now()])->save();

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->post(route('process.bank-choice.reopen', ['id' => $proposal->id]))
            ->assertForbidden();
    }

    // -- Report send generates the link --------------------------------------

    public function test_sending_the_report_generates_the_token_and_links_only_the_client_copy(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['bank_choice_token' => null, 'bank_choice_sent_at' => null])->save();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'           => 'Relatório de teste com as propostas dos bancos.',
                'action'         => 'send',
                'scenario_index' => 0,
            ])
            ->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->bank_choice_token);
        $this->assertNotNull($fresh->bank_choice_sent_at);
        $this->assertSame(0, (int) $fresh->bank_choice_scenario_index);

        Mail::assertSent(ClientReportMail::class, function ($mail) use ($fresh) {
            return $mail->audience === 'client'
                && $mail->choiceUrl === route('public.bank-choice.show', ['token' => $fresh->bank_choice_token]);
        });
    }
}
