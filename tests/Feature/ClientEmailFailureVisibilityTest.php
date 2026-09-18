<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1133 — falhas de envio dos emails de CLIENTE eram invisíveis para a GC.
 *
 * O relay recusa a mailbox do cliente (550, greylisting, endereço com lixo) e
 * o processo continuava a ler-se como "o cliente foi avisado": a Gestora de
 * Crédito ficava à espera de uma resposta que nunca chegaria, com os relógios
 * (RGPD 7 dias, documentos 30 dias) a correr contra um cliente que nunca foi
 * contactado. Do lado dos bancos já existia rasto (`bank_email_failed`,
 * LF-1118); do lado do cliente não havia nada.
 *
 * O contrato fixado aqui: cada falha para o cliente deixa uma linha
 * `client_email_failed` no histórico do processo (endereço, tipo tentado,
 * motivo), o detalhe mostra-a enquanto nenhum envio posterior do mesmo tipo
 * chegar ao cliente, e a acção que a disparou avisa a GC no momento.
 */
class ClientEmailFailureVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Endereços para os quais o transporte de email vai rebentar. */
    private array $failingAddresses = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // Avaria de transporte selectiva por endereço — o relay a recusar a
        // mailbox do cliente. QUEUE_CONNECTION=sync, por isso a excepção sobe
        // até ao try/catch por destinatário do serviço.
        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                if (in_array(mb_strtolower($address->getAddress()), $this->failingAddresses, true)) {
                    throw new \RuntimeException('550 5.1.1 <' . $address->getAddress() . '>: Recipient address rejected: User unknown');
                }
            }
        });
    }

    // ——— Utilitários ———

    private function failMailFor(string ...$addresses): void
    {
        $this->failingAddresses = array_map('mb_strtolower', $addresses);
    }

    private function stopFailing(): void
    {
        $this->failingAddresses = [];
    }

    private function makeProposal(string $stage = 'Novo', ?string $holderEmail = 'cliente@teste.pt'): Proposal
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

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => $holderEmail,
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    /** Consentimentos RGPD assinados — pré-requisito do pedido de documentos e das etapas seguintes. */
    private function signRgpd(Proposal $proposal): void
    {
        $proposal->loadProposalDetails();
        foreach ($proposal->proposalDetails->accountHolders()->get() as $holder) {
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'client_email'      => $holder->email,
                'client_name'  => $holder->name,
                'token'        => Str::random(48),
                'sent_at'      => now()->subDay(),
                'signed_at'    => now()->subDay(),
            ])->save();
        }
    }

    private function detailProps(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function failedRows(Proposal $proposal, ?string $attemptedKey = null)
    {
        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->get()
            ->when($attemptedKey, fn ($rows) => $rows->filter(
                fn ($r) => ($r->context['attempted_type_key'] ?? null) === $attemptedKey
            ))
            ->values();
    }

    // ——— Pedido de documentos ———

    public function test_docs_request_transport_failure_is_recorded_and_shown_to_the_gc(): void
    {
        $proposal = $this->makeProposal(stage: 'Documentos requisitados');
        $this->signRgpd($proposal);
        $proposal->forceFill(['docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay()])->save();
        $this->failMailFor('cliente@teste.pt');

        $response = $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]));

        // A acção avisa no momento, com o motivo do relay — não um genérico.
        $response->assertSessionHasErrors('docs_resend');
        $error = session('errors')->first('docs_resend');
        $this->assertStringContainsString('NÃO foi enviado', $error);
        $this->assertStringContainsString('cliente@teste.pt', $error);
        $this->assertStringContainsString('User unknown', $error);

        // A falha fica persistida no histórico do processo: endereço, tipo e motivo.
        $rows = $this->failedRows($proposal, 'funding_documents_request');
        $this->assertCount(1, $rows, 'Uma falha para o cliente deixa exactamente uma linha no histórico.');
        $this->assertSame('cliente@teste.pt', $rows[0]->recipient_email);
        $this->assertStringContainsString('User unknown', $rows[0]->context['error']);
        $this->assertNull($rows[0]->dedupe_key, 'Uma tentativa falhada nunca pode bloquear a retentativa pela chave de dedupe.');

        // E o detalhe mostra-a onde a GC olha: aviso no topo + linha "Falhou" no registo de emails.
        $props = $this->detailProps($proposal->fresh());
        $pending = $props['proposal']['clientEmailFailures'];
        $this->assertCount(1, $pending);
        $this->assertSame('funding_documents_request', $pending[0]['type_key']);
        $this->assertSame('cliente@teste.pt', $pending[0]['recipient_email']);
        $this->assertStringContainsString('User unknown', $pending[0]['error']);

        $logLine = collect($props['proposal']['emailLogs'])->firstWhere('type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE);
        $this->assertNotNull($logLine, 'A linha de falha tem de aparecer em «Emails enviados».');
        $this->assertTrue($logLine['failed']);
        $this->assertStringContainsString('Envio ao cliente falhou', $logLine['type_name']);
        $this->assertStringContainsString('User unknown', $logLine['error']);
    }

    public function test_docs_request_to_an_invalid_address_is_recorded_as_a_failure(): void
    {
        // A coluna email do titular é NOT NULL; lixo como isto é real em produção.
        $proposal = $this->makeProposal(stage: 'RGPD Submetido', holderEmail: 'sem email');
        $this->signRgpd($proposal);

        $this->assertFalse(FundingDocumentRequestService::dispatch($proposal));

        $rows = $this->failedRows($proposal, 'funding_documents_request');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('inválido', $rows[0]->context['error']);
        $this->assertStringContainsString('sem email', $rows[0]->context['error']);

        $this->assertCount(1, $this->detailProps($proposal->fresh())['proposal']['clientEmailFailures']);
    }

    // ——— Relatório ao cliente (envio directo, fora do EmailNotificationService) ———

    public function test_client_report_transport_failure_is_recorded_and_shown_to_the_gc(): void
    {
        $proposal = $this->makeProposal(stage: 'Documentos Aprovados');
        $this->signRgpd($proposal);
        FundingSimulationMap::create([
            'proposal_id'    => $proposal->id,
            'scenario_index' => 0,
            'scenario_name'  => 'Cenário 1',
            'bank_name'      => 'CGD',
            'prestacao'      => '750,00€',
            'duracao'        => '30',
            'seguro_vida'    => '40,00€',
            'multirriscos'   => '20,00€',
        ]);
        $this->failMailFor('cliente@teste.pt');

        $response = $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'   => 'Segue o relatório do processo.',
                'action' => 'send',
            ]);

        $response->assertSessionHasErrors('body');
        $error = session('errors')->first('body');
        $this->assertStringContainsString('NÃO foi enviado', $error);
        $this->assertStringContainsString('User unknown', $error);

        // O relatório continua por enviar — não há "enviado" sem cliente.
        $this->assertNotSame('sent', ProposalClientReport::where('proposal_id', $proposal->id)->first()?->status);
        $this->assertSame(
            0,
            ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'client_report_sent')->count(),
            'Sem linha de "enviado" quando o cliente não recebeu.'
        );

        $rows = $this->failedRows($proposal, 'client_report_sent');
        $this->assertCount(1, $rows);
        $this->assertSame('cliente@teste.pt', $rows[0]->recipient_email);
        $this->assertStringContainsString('User unknown', $rows[0]->context['error']);

        $pending = $this->detailProps($proposal->fresh())['proposal']['clientEmailFailures'];
        $this->assertCount(1, $pending);
        $this->assertSame('client_report_sent', $pending[0]['type_key']);
        $this->assertSame('Relatório ao cliente', $pending[0]['type_name']);
    }

    // ——— Mudança de etapa que notifica o cliente ———

    public function test_stage_change_that_notifies_the_client_warns_the_gc_when_the_email_fails(): void
    {
        $proposal = $this->makeProposal(stage: 'Banco Selecionado');
        $this->signRgpd($proposal);
        $this->failMailFor('cliente@teste.pt');

        $response = $this->actingAs($this->creditManager)
            ->from("/processos/detalhe/{$proposal->id}")
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), [
                'stage' => 'Crédito Aprovado',
                'notes' => '',
            ]);

        // A etapa muda na mesma (é a decisão de desenho existente) …
        $response->assertSessionHasNoErrors();
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);

        // … mas a resposta não pode ler-se como "guardado com sucesso" e ponto.
        $response->assertSessionHas('warning');
        $this->assertStringContainsString('NÃO foi enviado', session('warning'));
        $this->assertStringContainsString('cliente@teste.pt', session('warning'));
        $response->assertSessionMissing('success');

        $this->assertCount(1, $this->failedRows($proposal, 'funding_approved_client'));
    }

    // ——— Scheduler ———

    public function test_scheduled_reminder_failures_are_recorded_once_per_address_not_once_per_day(): void
    {
        $proposal = $this->makeProposal();
        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));
        $this->assertCount(0, $this->failedRows($proposal));

        // A mailbox morre depois do pedido ter saído.
        $this->failMailFor('cliente@teste.pt');

        $this->travel(2)->days();
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        $rows = $this->failedRows($proposal, 'rgpd_consent_reminder');
        $this->assertCount(1, $rows, 'O lembrete do dia 2 falhou e ficou registado.');
        $this->assertSame(1, $rows[0]->context['attempts']);

        $this->travel(2)->days();
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        $rows = $this->failedRows($proposal, 'rgpd_consent_reminder');
        $this->assertCount(1, $rows, 'O dia 4 actualiza a mesma linha em vez de encher o histórico.');
        $this->assertSame(2, $rows[0]->context['attempts']);

        $pending = $this->detailProps($proposal->fresh())['proposal']['clientEmailFailures'];
        $this->assertCount(1, $pending);
        $this->assertSame('rgpd_consent_reminder', $pending[0]['type_key']);
        $this->assertSame(2, $pending[0]['attempts']);
    }

    // ——— Resolução ———

    public function test_a_later_successful_send_of_the_same_email_clears_the_warning_but_keeps_the_history(): void
    {
        $proposal = $this->makeProposal(stage: 'RGPD Submetido');
        $this->signRgpd($proposal);
        $this->failMailFor('cliente@teste.pt');

        $this->assertFalse(FundingDocumentRequestService::dispatch($proposal));
        $this->assertCount(1, $this->detailProps($proposal->fresh())['proposal']['clientEmailFailures']);

        // A GC corrigiu o problema (ou o relay voltou) e reenviou.
        $this->stopFailing();
        $this->assertTrue(FundingDocumentRequestService::dispatch($proposal->fresh()));

        $props = $this->detailProps($proposal->fresh());
        $this->assertSame([], $props['proposal']['clientEmailFailures'], 'O aviso desaparece quando o email chega.');

        // A história não se reescreve: a falha continua no registo, ao lado do envio que a resolveu.
        $keys = collect($props['proposal']['emailLogs'])->pluck('type_key');
        $this->assertTrue($keys->contains(ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE));
        $this->assertTrue($keys->contains('funding_documents_request'));
    }

    public function test_a_failure_of_another_email_type_does_not_clear_the_pending_one(): void
    {
        $proposal = $this->makeProposal(stage: 'RGPD Submetido');
        $this->signRgpd($proposal);
        $this->failMailFor('cliente@teste.pt');
        FundingDocumentRequestService::dispatch($proposal);

        // Um lembrete que SAI não prova que o pedido chegou: são emails diferentes.
        $this->stopFailing();
        ProposalEmailLog::create([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'funding_documents_reminder',
            'recipient_email' => 'cliente@teste.pt',
            'sent_at'         => now()->addMinute(),
        ]);

        $pending = $this->detailProps($proposal->fresh())['proposal']['clientEmailFailures'];
        $this->assertCount(1, $pending);
        $this->assertSame('funding_documents_request', $pending[0]['type_key']);
    }
}
