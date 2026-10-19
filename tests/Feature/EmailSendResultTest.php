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
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100145 — EmailNotificationService::send() dizia sempre que sim.
 *
 * O método apanhava a excepção de cada destinatário, registava-a, e a seguir
 * escrevia "sent to N recipient(s)" com o número de destinatários PRETENDIDOS
 * e devolvia true — mesmo quando nenhum email tinha saído. Quem chama usa esse
 * retorno para decidir se o CLIENTE foi contactado, e o resultado é que uma
 * avaria de transporte (Postmark em baixo, token rodado) passava a ser
 * indistinguível de "o cliente não respondeu":
 *
 *  - o pedido de documentos marcava `docs_request_send_failed = false`, o
 *    relógio dos 30 dias arrancava de `docs_request_sent_at` (gravado ANTES do
 *    envio) e `docs:check-expired` cancelava o processo ao dia 31;
 *  - o pedido de RGPD mantinha `sent_at`, o processo era promovido a
 *    "RGPD enviado", os lembretes citavam um prazo ao cliente e o
 *    consentimento acabava por expirar.
 *
 * Estes testes fixam o contrato novo: send() só devolve true quando alguma
 * coisa saiu mesmo, e nunca quando o destinatário externo (o cliente) falhou.
 */
class EmailSendResultTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Endereços para os quais o transporte de email vai rebentar. */
    private array $failingAddresses = [];

    /** Mensagens escritas no log durante o teste: [level, message]. */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // Avaria de transporte selectiva por endereço. QUEUE_CONNECTION=sync
        // (phpunit.xml, e é também o que está em produção — não há serviço
        // queue:work no docker-compose), por isso a excepção do mailer sobe
        // mesmo até ao try/catch por destinatário do serviço.
        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                if (in_array(mb_strtolower($address->getAddress()), $this->failingAddresses, true)) {
                    throw new \RuntimeException('Falha de transporte simulada (Postmark em baixo)');
                }
            }
        });

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = [$event->level, $event->message];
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

    /** Mensagens de log de um nível que contenham $needle. */
    private function logLines(string $level, string $needle): array
    {
        return array_values(array_filter(
            $this->logged,
            fn (array $l) => $l[0] === $level && str_contains($l[1], $needle)
        ));
    }

    private function assertNoLogLine(string $level, string $needle, string $why): void
    {
        $this->assertSame([], $this->logLines($level, $needle), $why);
    }

    /**
     * Reconfigura um tipo gerido para 'mixed': uma cópia interna por
     * recipient_emails + o destinatário externo por form_email. É a forma
     * exacta em que um envio ao cliente leva staff à boleia, e a razão pela
     * qual "algum destinatário teve sucesso" não chega como critério.
     */
    private function configureMixed(string $typeKey, string $internalEmail): void
    {
        $type = EmailNotificationType::where('key', $typeKey)->firstOrFail();
        $type->setting->update([
            'is_enabled'         => true,
            'recipient_type'     => 'mixed',
            'recipient_roles'    => [],
            'recipient_emails'   => [$internalEmail],
            'user_related_field' => 'form_email',
            'include_supervisor' => false,
            'include_assigned'   => false,
        ]);
    }

    /** Reconfigura um tipo gerido para destinatários fixos, sem cliente. */
    private function configureInternalOnly(string $typeKey, array $emails): void
    {
        $type = EmailNotificationType::where('key', $typeKey)->firstOrFail();
        $type->setting->update([
            'is_enabled'         => true,
            'recipient_type'     => 'emails',
            'recipient_roles'    => [],
            'recipient_emails'   => $emails,
            'user_related_field' => null,
            'include_supervisor' => false,
            'include_assigned'   => false,
        ]);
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

    /** Consentimentos RGPD assinados — pré-requisito do pedido de documentos. */
    private function signRgpd(Proposal $proposal): void
    {
        $proposal->loadProposalDetails();
        foreach ($proposal->proposalDetails->accountHolders()->get() as $holder) {
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'  => $proposal->id,
                'client_email' => $holder->email,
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

    // ——— O contrato de send() ———

    public function test_send_returns_false_when_no_recipient_could_be_reached(): void
    {
        // Sem cliente envolvido, para isolar o critério "não saiu nada" do
        // critério do destinatário externo (testado a seguir).
        $proposal = $this->makeProposal();
        $this->configureInternalOnly('funding_stage_changed', ['interno1@lf.pt', 'interno2@lf.pt']);
        $this->failMailFor('interno1@lf.pt', 'interno2@lf.pt');

        $ok = EmailNotificationService::send(
            'funding_stage_changed',
            ['old_stage' => 'Novo', 'new_stage' => 'RGPD enviado', 'proposal_id' => $proposal->id],
            $proposal
        );

        $this->assertFalse($ok, 'Nenhum email saiu — send() não pode devolver true.');
        $this->assertNotSame([], $this->logLines('error', 'was not delivered to any of the 2 recipient(s)'));
        $this->assertNoLogLine('info', "'funding_stage_changed' sent to", 'Não pode haver linha de sucesso quando nada saiu.');
    }

    public function test_send_returns_false_when_only_the_client_copy_fails(): void
    {
        // O caso que interessa: as cópias internas saem, a do cliente não.
        // "Algum destinatário teve sucesso" devolveria true aqui e é
        // exactamente isso que faz o processo avançar sem o cliente.
        $proposal = $this->makeProposal();
        $this->configureMixed('funding_stage_changed', 'interno@lf.pt');
        $this->failMailFor('cliente@teste.pt');

        $ok = EmailNotificationService::send(
            'funding_stage_changed',
            ['old_stage' => 'Novo', 'new_stage' => 'RGPD enviado', 'proposal_id' => $proposal->id],
            $proposal,
            'cliente@teste.pt'
        );

        $this->assertFalse($ok, 'O destinatário externo é o interlocutor do processo; se falha, o envio falhou.');
        $this->assertNotSame([], $this->logLines('error', 'failed for the client recipient (1/2 delivered)'));
    }

    public function test_send_still_succeeds_when_only_an_internal_copy_fails(): void
    {
        // Decisão deliberada: o retorno responde "o interlocutor externo foi
        // contactado?". Devolver false aqui poria sent_at a null / levantaria
        // docs_request_send_failed num processo em que o cliente RECEBEU o
        // email — trocaria uma mentira por outra. A falha interna fica no log.
        $proposal = $this->makeProposal();
        $this->configureMixed('funding_stage_changed', 'interno@lf.pt');
        $this->failMailFor('interno@lf.pt');

        $ok = EmailNotificationService::send(
            'funding_stage_changed',
            ['old_stage' => 'Novo', 'new_stage' => 'RGPD enviado', 'proposal_id' => $proposal->id],
            $proposal,
            'cliente@teste.pt'
        );

        $this->assertTrue($ok);
        $this->assertNotSame(
            [],
            $this->logLines('warning', 'partially sent: 1 of 2 recipient(s) delivered, 1 failed'),
            'Um envio parcial tem de ficar registado como parcial.'
        );
        $this->assertNoLogLine(
            'info',
            "'funding_stage_changed' sent to 2",
            'A linha de sucesso não pode continuar a reportar o número de destinatários PRETENDIDOS.'
        );
    }

    public function test_send_logs_the_real_delivered_count_when_everything_works(): void
    {
        $proposal = $this->makeProposal();
        $this->configureMixed('funding_stage_changed', 'interno@lf.pt');

        $ok = EmailNotificationService::send(
            'funding_stage_changed',
            ['old_stage' => 'Novo', 'new_stage' => 'RGPD enviado', 'proposal_id' => $proposal->id],
            $proposal,
            'cliente@teste.pt'
        );

        $this->assertTrue($ok);
        $this->assertNotSame([], $this->logLines('info', "'funding_stage_changed' sent to 2 of 2 recipient(s)"));
        $this->assertNoLogLine('warning', 'partially sent', 'Nada falhou — não há envio parcial.');
    }

    // ——— A cascata do RGPD ———

    public function test_rgpd_transport_failure_does_not_promote_the_process_nor_start_the_clock(): void
    {
        $proposal = $this->makeProposal();
        $this->failMailFor('cliente@teste.pt');

        $dispatched = ProposalRgpdConsent::dispatchForProposal($proposal);

        $this->assertFalse($dispatched, 'Nenhum consentimento saiu.');

        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertNull($consent->sent_at, 'sent_at é o registo de que o cliente foi contactado.');
        $this->assertSame('Novo', $proposal->fresh()->stage, 'O processo não pode avançar para "RGPD enviado".');

        // O relógio dos 7 dias arranca de sent_at: ao dia 2 haveria lembrete.
        $this->stopFailing();
        $this->travel(2)->days();
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        $this->assertSame(
            0,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'rgpd_consent_reminder')->count(),
            'Não se manda um lembrete de um link que o cliente nunca recebeu.'
        );
    }

    /**
     * LF-100359: the RGPD day count is a calendar count in Lisbon, whatever the
     * app timezone. Tests run in UTC; in July Lisbon is UTC+1, so 23:30 UTC on
     * the 10th is already 00:30 on the 11th for the client.
     */
    public function test_rgpd_reminder_counts_days_in_lisbon_not_in_the_app_timezone(): void
    {
        // The app clock is Lisbon by default (EnvDefault); pin it to UTC the way
        // a UTC host would run, and restore it afterwards.
        $previous = date_default_timezone_get();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');

        try {
            $this->assertRgpdReminderDayIsCountedInLisbon();
        } finally {
            date_default_timezone_set($previous);
            config(['app.timezone' => $previous]);
        }
    }

    private function assertRgpdReminderDayIsCountedInLisbon(): void
    {
        $proposal = $this->makeProposal();
        // Sent 23:50 Lisbon on 9 July (22:50 UTC).
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'  => $proposal->id,
            'client_email' => 'cliente@teste.pt',
            'client_name'  => 'João Silva',
            'token'        => Str::random(48),
            'sent_at'      => '2026-07-09 22:50:00',
        ])->save();

        // 00:30 Lisbon on the 11th: Lisbon day 2 (a reminder day); the UTC
        // count would say day 1 (no reminder).
        $this->travelTo(Carbon::parse('2026-07-10 23:30:00', 'UTC'));
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        $keys = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'rgpd_consent_reminder')->pluck('dedupe_key')->all();
        $this->assertCount(1, $keys, 'Day 2 in Lisbon must send the reminder.');
        $this->assertStringEndsWith(':day:2', $keys[0]);
    }

    public function test_rgpd_transport_failure_shows_the_process_as_not_sent(): void
    {
        $proposal = $this->makeProposal();
        $this->failMailFor('cliente@teste.pt');

        ProposalRgpdConsent::dispatchForProposal($proposal);

        $consents = $this->detailProps($proposal->fresh())['proposal']['rgpdConsentsByHolder'] ?? [];

        $this->assertNotSame([], $consents, 'O detalhe tem de trazer um estado por titular.');
        $this->assertSame(
            'email_invalid',
            $consents[0]['status'],
            'O estado honesto — "o pedido não foi enviado" — já existe; a correcção é o que o torna alcançável.'
        );
    }

    public function test_rgpd_success_keeps_promoting_the_process(): void
    {
        $proposal = $this->makeProposal();

        $this->assertTrue(ProposalRgpdConsent::dispatchForProposal($proposal));
        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
        $this->assertNotNull(ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail()->sent_at);
    }

    // ——— A cascata dos documentos: o cancelamento automático ———

    public function test_docs_request_transport_failure_is_flagged_and_blocks_the_auto_cancellation(): void
    {
        $proposal = $this->makeProposal(stage: 'RGPD Submetido');
        $this->signRgpd($proposal);
        $this->failMailFor('cliente@teste.pt');

        FundingDocumentRequestService::dispatch($proposal);
        $proposal = $proposal->fresh();

        $this->assertTrue(
            (bool) $proposal->docs_request_send_failed,
            'A coluna existe exactamente para isto e nunca chegava a ser levantada.'
        );

        // A etapa avança na mesma — é a decisão de desenho do serviço, que a
        // correcção não altera (o token e a janela dependem dela). O que muda
        // é que o relógio deixa de terminar num cancelamento automático.
        $this->assertSame('Documentos requisitados', $proposal->stage);

        $this->travelLisbonDays(31);
        $this->assertSame(31, $proposal->fresh()->docsWindowDay(), 'o teste só diz algo se chegar mesmo ao dia 31');
        Artisan::call('docs:check-expired', ['--proposal' => $proposal->id]);

        $this->assertSame(
            'Documentos requisitados',
            $proposal->fresh()->stage,
            'Um processo não pode ser cancelado por não responder a um pedido que nunca lhe foi enviado.'
        );
    }

    public function test_docs_request_that_actually_left_still_ends_in_the_automatic_cancellation(): void
    {
        // Controlo do teste anterior: sem avaria, os 30 dias continuam a
        // cancelar. A correcção não desliga a regra, só a deixa de aplicar a
        // quem nunca foi avisado.
        $proposal = $this->makeProposal(stage: 'RGPD Submetido');
        $this->signRgpd($proposal);

        FundingDocumentRequestService::dispatch($proposal);
        $proposal = $proposal->fresh();

        $this->assertFalse((bool) $proposal->docs_request_send_failed);

        $this->travelLisbonDays(31);
        $this->assertSame(31, $proposal->fresh()->docsWindowDay(), 'o teste só diz algo se chegar mesmo ao dia 31');
        Artisan::call('docs:check-expired', ['--proposal' => $proposal->id]);

        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    /**
     * Avança N dias de CALENDÁRIO em Lisboa — o que a janela da documentação
     * conta (Proposal::docsWindowDay) — e não N × 24 h. Perto da meia-noite,
     * com o fim da hora de verão pelo meio, travel(31)->days() acabava no dia
     * 30 de calendário (LF-100415, seguimento).
     */
    private function travelLisbonDays(int $days): void
    {
        $this->travelTo(now()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->addDays($days)->setTimezone(config('app.timezone')));
    }
}
