<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100416 — três achados da validação de 29/09 (valMail, main 39523dcfb)
 * sobre os emails de uma mudança de etapa:
 *
 *  - gravar a MESMA etapa («Crédito Aprovado» → «Crédito Aprovado») reenviava
 *    o funding_stage_changed à equipa (8 destinatários): uma não-mudança não
 *    notifica ninguém nem deixa histórico;
 *  - com o email de cliente desligado em Admin → Definições de Email, a
 *    resposta dizia «Stage updated successfully» e a GC não sabia que o
 *    cliente não tinha sido avisado;
 *  - o aviso de falha do email ao cliente (LF-1133) acabava em «..».
 *
 * Porta real (as duas rotas PATCH de etapa), mailer real «array»: conta-se o
 * que chegou de facto ao transporte, não o que um fake diz que se pediu.
 */
class StageChangeNotificationGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Mensagens que chegaram ao transporte, por assunto. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // LF-100473: quem faz a mudança já não recebe o aviso da sua própria
        // ação; um segundo CreditManager é a «equipa» que continua a ser avisada
        // (as âncoras positivas abaixo dependem de haver quem receba).
        User::factory()->create()->assignRole('CreditManager');

        Event::listen(MessageSending::class, function (MessageSending $event) {
            $this->sent[] = [
                'subject' => (string) $event->message->getSubject(),
                'to'      => array_map(fn ($a) => $a->getAddress(), $event->message->getTo()),
            ];
        });
    }

    private function makeProposal(string $stage, string $holderEmail = 'cliente@teste.pt'): Proposal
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
            'credit_manager_id'  => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => $holderEmail,
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holderEmail,
            'client_name'       => 'João Silva',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $proposal->fresh();
    }

    private function fromDetail(Proposal $proposal, string $stage)
    {
        return $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), [
                'stage' => $stage,
                'notes' => '',
            ]);
    }

    private function fromKanbanApi(Proposal $proposal, string $stage)
    {
        return $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => $stage]);
    }

    /** Tudo o que uma mudança de etapa pode deixar para trás. */
    private function footprint(Proposal $proposal): array
    {
        return [
            'mails'         => count($this->sent),
            'email_log'     => ProposalEmailLog::where('proposal_id', $proposal->id)->count(),
            'bell'          => DB::table('notifications')->count(),
            // Nenhuma das rotas PATCH de etapa escreve ProposalStatusHistory
            // (nem antes deste PR): o rasto de uma mudança de financiamento são
            // o registo de emails e o sino. Fica só como armadilha.
            'stage_history' => ProposalStatusHistory::where('proposal_id', $proposal->id)->count(),
        ];
    }

    private function disable(string $typeKey): void
    {
        EmailNotificationSetting::where(
            'email_notification_type_id',
            EmailNotificationType::where('key', $typeKey)->value('id')
        )->update(['is_enabled' => false]);
    }

    // ——— Achado 2: gravar a mesma etapa ———

    public function test_saving_the_same_stage_from_the_detail_sends_nothing_and_writes_no_history(): void
    {
        $proposal = $this->makeProposal('Banco Selecionado');

        // Âncora positiva: a mudança A SÉRIO para «Crédito Aprovado» notifica a
        // equipa (funding_stage_changed) e o cliente, e deixa rasto.
        $this->fromDetail($proposal, 'Crédito Aprovado')->assertSessionHasNoErrors();
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $afterRealChange = $this->footprint($proposal);
        $subjects = array_column($this->sent, 'subject');
        $this->assertContains('Estado do Financiamento: Crédito Aprovado', $subjects, 'a mudança real avisa a equipa');
        $this->assertGreaterThan(0, $afterRealChange['email_log']);
        $this->assertGreaterThan(0, $afterRealChange['bell']);

        // A mesma etapa outra vez: nem um email, nem uma linha.
        $response = $this->fromDetail($proposal->fresh(), 'Crédito Aprovado');

        $response->assertSessionHasNoErrors();
        $response->assertSessionMissing('warning');
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertSame($afterRealChange, $this->footprint($proposal), 'gravar a mesma etapa não notifica nem regista nada');
    }

    public function test_saving_the_same_stage_from_the_kanban_sends_nothing_and_says_so(): void
    {
        $proposal = $this->makeProposal('Crédito Aprovado');
        $updatedAt = $proposal->updated_at;

        // Âncora positiva: a mesma rota, numa mudança real, notifica a equipa.
        $other = $this->makeProposal('Banco Selecionado');
        $this->fromKanbanApi($other, 'Crédito Aprovado')->assertOk()->assertJsonMissing(['unchanged' => true]);
        $this->assertContains('Estado do Financiamento: Crédito Aprovado', array_column($this->sent, 'subject'));

        $before = $this->footprint($proposal);
        $mailsBefore = count($this->sent);
        $this->travel(5)->minutes();

        $this->fromKanbanApi($proposal, 'Crédito Aprovado')
            ->assertOk()
            ->assertJson(['success' => true, 'unchanged' => true, 'warning' => null,
                'message' => 'O processo já estava em «Crédito Aprovado»: a etapa não mudou.']);

        $this->assertSame($mailsBefore, count($this->sent), '0 emails');
        $this->assertSame($before, $this->footprint($proposal));
        $this->assertTrue($proposal->fresh()->updated_at->equalTo($updatedAt), 'nada foi gravado');
    }

    /**
     * «RGPD enviado» → «RGPD enviado» com confirmação é o reenvio do pedido de
     * RGPD (handleRgpdResendOnStageChange): esse tem de continuar a sair. O que
     * deixa de sair é o aviso de mudança de etapa à equipa.
     */
    public function test_the_rgpd_resend_on_the_same_stage_still_goes_out_but_the_team_is_not_told_of_a_stage_change(): void
    {
        $proposal = $this->makeProposal('RGPD enviado');
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => null]);

        $response = $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), [
                'stage'              => 'RGPD enviado',
                'notes'              => '',
                'confirm_resend_rgpd' => true,
            ]);

        $response->assertSessionHasNoErrors();
        // Âncora positiva: o pedido de RGPD saiu para o cliente.
        $toClient = array_filter($this->sent, fn ($m) => in_array('cliente@teste.pt', $m['to'], true));
        $this->assertNotEmpty($toClient, 'o reenvio do RGPD saiu');
        $this->assertTrue(ProposalRgpdConsent::where('proposal_id', $proposal->id)->first()->sent_at->isToday());

        $this->assertNotContains('Estado do Financiamento: RGPD enviado', array_column($this->sent, 'subject'));
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_stage_changed')->count());
    }

    // ——— Achado 3: email de cliente desligado ———

    public function test_a_stage_change_with_the_client_email_type_disabled_warns_that_the_client_was_not_told(): void
    {
        // Âncora positiva: com o tipo ligado, o cliente recebe e não há aviso.
        $on = $this->makeProposal('Banco Selecionado');
        $this->fromDetail($on, 'Crédito Aprovado')
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning')
            ->assertSessionHas('success');
        $this->assertNotEmpty(array_filter($this->sent, fn ($m) => in_array('cliente@teste.pt', $m['to'], true)));

        $this->disable('funding_approved_client');
        $this->sent = [];
        $off = $this->makeProposal('Banco Selecionado');

        $response = $this->fromDetail($off, 'Crédito Aprovado');

        $response->assertSessionHasNoErrors();
        $this->assertSame('Crédito Aprovado', $off->fresh()->stage, 'a etapa muda na mesma');
        $response->assertSessionMissing('success');
        $response->assertSessionHas('warning');
        $warning = session('warning');
        $this->assertStringContainsString('email ao cliente NÃO foi enviado', $warning);
        $this->assertStringContainsString('"Crédito Aprovado (Cliente)"', $warning);
        $this->assertStringContainsString('desligado em Admin → Definições de Email', $warning);
        $this->assertEmpty(array_filter($this->sent, fn ($m) => in_array('cliente@teste.pt', $m['to'], true)), 'o cliente não recebeu mesmo');
    }

    public function test_the_kanban_route_carries_the_same_warning_for_a_disabled_client_type(): void
    {
        $this->disable('funding_cancelled_client');
        $proposal = $this->makeProposal('Banco Selecionado');

        $this->fromKanbanApi($proposal, 'Cancelado')->assertUnprocessable();

        $json = $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), [
                'stage'         => 'Cancelado',
                'cancel_reason' => 'Cliente desistiu do crédito.',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('Cancelado', $proposal->fresh()->stage);
        $this->assertIsString($json['warning']);
        $this->assertStringContainsString('"Financiamento Cancelado/Descontinuado (Cliente)"', $json['warning']);
        $this->assertStringContainsString('desligado em Admin → Definições de Email', $json['warning']);
    }

    // ——— LF-100438: três lacunas do aviso ———

    /** Lacuna 1: um processo sem titular também diz que o cliente não foi avisado. */
    public function test_a_stage_change_on_a_process_without_a_titular_warns_and_records_it(): void
    {
        $proposal = $this->makeProposal('Banco Selecionado');
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();
        AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))->delete();

        $json = $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), [
                'stage'         => 'Cancelado',
                'cancel_reason' => 'Cliente desistiu do crédito.',
            ])
            ->assertOk()
            ->json();

        $this->assertSame('Cancelado', $proposal->fresh()->stage);
        $this->assertIsString($json['warning']);
        $this->assertStringContainsString('NÃO foi enviado', $json['warning']);
        $this->assertStringContainsString('não tem titular', $json['warning']);
        $this->assertSame(1, ProposalEmailLog::pendingFor($proposal)
            ->filter(fn ($row) => ($row->context['attempted_type_key'] ?? null) === 'funding_cancelled_client')
            ->count());
    }

    /** Todas as linhas de falha ao cliente do processo, resolvidas ou não. */
    private function failedRows(Proposal $proposal)
    {
        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->get();
    }

    /**
     * Lacuna 2: com o tipo desligado, além do toast fica uma linha em «Emails
     * enviados» — o toast desaparece, a linha não. Uma segunda mudança não
     * duplica a linha.
     */
    public function test_a_disabled_client_type_leaves_a_persistent_row_once(): void
    {
        $this->disable('funding_approved_client');
        $proposal = $this->makeProposal('Banco Selecionado');

        $this->fromDetail($proposal, 'Crédito Aprovado')->assertSessionHas('warning');
        $warning = session('warning');
        $this->assertSame(1, substr_count($warning, 'NÃO foi enviado'), 'um só aviso, não dois');

        $rows = $this->failedRows($proposal);
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('funding_approved_client', $row->context['attempted_type_key']);
        $this->assertSame(ProposalEmailLog::REASON_TYPE_OFF, $row->context['reason']);
        $this->assertSame('cliente@teste.pt', $row->recipient_email);
        $this->assertStringContainsString('desligado em Admin → Definições de Email', $row->context['error']);

        // Recuar pela interface está vedado nesta etapa; é a segunda mudança
        // para «Crédito Aprovado» que interessa, não o recuo.
        Proposal::whereKey($proposal->id)->update(['stage' => 'Banco Selecionado']);
        $this->fromDetail($proposal, 'Crédito Aprovado');
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertCount(1, $this->failedRows($proposal));
        $this->assertSame(2, $this->failedRows($proposal)->first()->context['attempts']);
    }

    /**
     * Revisão do #702 (HIGH): o tipo desligado não é um email «não entregue».
     * O aviso vermelho do topo manda corrigir o email do titular — conselho
     * errado aqui, e nunca se limparia. A linha fica no histórico, lida como
     * «Não enviado — tipo desligado…», nunca como «Envio ao cliente falhou».
     */
    public function test_a_disabled_client_type_shows_no_red_banner_and_reads_as_not_sent(): void
    {
        $this->disable('funding_approved_client');
        $proposal = $this->makeProposal('Banco Selecionado');
        $this->fromDetail($proposal, 'Crédito Aprovado')->assertSessionHas('warning');

        $this->assertCount(0, ProposalEmailLog::pendingFor($proposal));

        $props = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertSame([], $props['proposal']['clientEmailFailures'], 'sem aviso vermelho');

        $label = 'Não enviado — tipo desligado em Admin → Definições de Email';
        $logRow = collect($props['proposal']['emailLogs'])->firstWhere('type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE);
        $this->assertNotNull($logRow, 'a linha fica em «Emails enviados»');
        $this->assertStringStartsWith($label, $logRow['type_name']);
        $this->assertStringNotContainsString('Envio ao cliente falhou', $logRow['type_name']);

        $item = collect($this->actingAs($this->creditManager)
            ->getJson(route('process.timeline', ['processId' => $proposal->id]))
            ->assertOk()
            ->json('items'))
            ->first(fn ($i) => ($i['meta']['type_key'] ?? null) === ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE);
        $this->assertNotNull($item, 'a linha aparece na cronologia');
        $this->assertStringStartsWith($label, $item['title']);
        $this->assertSame('Não enviado', $item['status']['label']);
    }

    /**
     * Revisão do #702 (MED): a linha «sem titular» guarda «—» como endereço;
     * a repetição tem de atualizar essa linha, não criar outra — e a linha
     * deixa de contar quando o processo passa a ter titular.
     */
    public function test_the_no_titular_row_is_updated_on_repeat_and_closes_once_a_titular_exists(): void
    {
        $proposal = $this->makeProposal('Banco Selecionado');
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();
        $fundingId = FundingProposal::where('proposal_id', $proposal->id)->value('id');
        AccountHolder::where('funding_proposal_id', $fundingId)->delete();

        $this->fromDetail($proposal, 'Crédito Aprovado');
        Proposal::whereKey($proposal->id)->update(['stage' => 'Banco Selecionado']);
        $this->fromDetail($proposal, 'Crédito Aprovado');
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);

        $rows = $this->failedRows($proposal);
        $this->assertCount(1, $rows, 'a repetição atualiza a mesma linha');
        $this->assertSame(2, $rows->first()->context['attempts']);
        $this->assertSame(ProposalEmailLog::REASON_NO_HOLDER, $rows->first()->context['reason']);
        $this->assertCount(1, ProposalEmailLog::pendingFor($proposal));

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $fundingId,
            'name'                => 'Maria Silva',
            'email'               => 'maria@teste.pt',
            'phone_number'        => '912345679',
            'first_holder'        => true,
        ])->save();

        $this->assertCount(0, ProposalEmailLog::pendingFor($proposal), 'com titular, o aviso «sem titular» fecha');
    }

    /**
     * Lacuna 3: um tipo inativo (ou inexistente) não tem interruptor na página
     * das Definições de Email — o aviso não pode mandar a GC procurá-lo lá.
     */
    public function test_an_inactive_client_type_is_not_reported_as_switched_off_in_the_settings_page(): void
    {
        EmailNotificationType::where('key', 'funding_approved_client')->update(['is_active' => false]);
        $proposal = $this->makeProposal('Banco Selecionado');

        $this->fromDetail($proposal, 'Crédito Aprovado')->assertSessionHas('warning');
        $warning = session('warning');

        $this->assertStringContainsString('NÃO foi enviado', $warning);
        $this->assertStringContainsString('inativo na plataforma', $warning);
        $this->assertStringNotContainsString('está desligado em Admin', $warning);
    }

    /**
     * O kanban usa router.patch (X-Inertia), não o JSON: é esse o ramo que
     * tem de levar o aviso, e o «a etapa não mudou» numa não-mudança.
     */
    public function test_the_kanban_inertia_branch_carries_the_warning_and_the_unchanged_notice(): void
    {
        $proposal = $this->makeProposal('Banco Selecionado');

        $kanban = fn (string $stage, ?Proposal $p = null) => $this->actingAs($this->creditManager)
            ->from('/processos/etapa/x')
            ->withHeaders(['X-Inertia' => 'true'])
            ->patch(route('process.update-stage', ['id' => ($p ?? $proposal)->id]), ['stage' => $stage]);

        $response = $kanban('Crédito Aprovado');
        // Âncora positiva: a etapa mudou e o cliente foi avisado — sem aviso.
        $response->assertRedirect()->assertSessionMissing('warning');
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertNotEmpty(array_filter($this->sent, fn ($m) => in_array('cliente@teste.pt', $m['to'], true)));

        $again = $kanban('Crédito Aprovado');
        $again->assertSessionMissing('warning');
        $again->assertSessionHas('success', 'O processo já estava em «Crédito Aprovado»: a etapa não mudou.');

        $this->disable('funding_approved_client');
        $off = $kanban('Crédito Aprovado', $this->makeProposal('Banco Selecionado'));
        $off->assertSessionHas('warning');
        $this->assertStringContainsString('"Crédito Aprovado (Cliente)"', session('warning'));
    }

    // ——— Achado 1: «..» ———

    public function test_the_client_email_failure_warning_has_no_double_full_stop(): void
    {
        $proposal = $this->makeProposal('Banco Selecionado', holderEmail: 'sem email');

        $response = $this->fromDetail($proposal, 'Crédito Aprovado');

        $response->assertSessionHas('warning');
        $warning = session('warning');
        // Âncora positiva: o motivo está lá, inteiro, e a frase continua.
        $this->assertStringContainsString('Endereço de email inválido: «sem email». Verifica o email do titular', $warning);
        $this->assertStringNotContainsString('..', $warning);
        // O histórico guarda o motivo tal como veio — só a frase o apara.
        $row = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->firstOrFail();
        $this->assertSame('Endereço de email inválido: «sem email».', $row->context['error']);
    }

    public function test_several_failures_are_joined_without_a_stop_before_the_semicolon(): void
    {
        $warning = ProposalEmailLog::failureWarning([
            ['proposal_id' => 1, 'type_key' => 'client_report_sent', 'email' => 'a@teste.pt',
             'error' => 'Expected response code "250" but got code "550", with message "550 User unknown".'],
            ['proposal_id' => 1, 'type_key' => 'process_note_alert', 'email' => null,
             'error' => 'O titular não tem email registado.'],
        ]);

        $this->assertStringContainsString('"550 User unknown"; «Nota do processo (email ao cliente)» — O titular não tem email registado. Verifica', $warning);
        $this->assertStringNotContainsString('..', $warning);
        $this->assertStringNotContainsString('.;', $warning);
    }
}
