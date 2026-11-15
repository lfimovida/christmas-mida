<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingApprovedClientNotification;
use App\Notifications\FundingStageChangedNotification;
use App\Support\GcSenderFallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\Concerns\SenderRejectingTransport;
use Tests\TestCase;

/**
 * Quando o relay recusa o endereço da GC como remetente («550 Verification
 * failed for <gc@…> … Sender verify failed», LF-1118), os emails de crédito
 * que saem em nome dela — ao cliente (decisão de 30/09) e aos bancos — são
 * reenviados UMA vez do endereço dos financiamentos, com um ERROR no log que
 * nomeia a GC (warning numa caixa de testes com o desvio de destinatário,
 * LF-1548). Aqui: os caminhos de CLIENTE e o critério de recusa; os dos
 * bancos estão em BankCommunicationTest.
 *
 * O transporte é real (SenderRejectingTransport), não Mail::fake(): o que se
 * testa é o que acontece quando o ENVIO falha.
 */
class GcSenderFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const GC_EMAIL = 'ana.sa@lfimovida.example';
    private const GC_NAME = 'Ana Sá';
    // Distinto de mail.footer_contacts (financiamento@): assim o rodapé com o
    // recurso é visível e não se confunde com o contacto genérico da empresa.
    private const FINANCING = 'recurso.credito@lfimovida.example';
    private const CLIENT = 'joao@teste.pt';
    private const PAYLOAD = [
        'client_name'     => 'João Silva',
        'proposal_id'     => 123,
        'proposal_number' => 'LFS.09.001',
        'financing_type'  => 'Crédito Pessoal',
        'old_stage'       => 'Banco Selecionado',
        'new_stage'       => 'Crédito Aprovado',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['mail.credit_from' => ['address' => self::FINANCING, 'name' => 'L&F Financiamentos']]);
    }

    private function makeGc(): User
    {
        $gc = User::factory()->create(['email' => self::GC_EMAIL, 'name' => self::GC_NAME]);
        $gc->assignRole('CreditManager');

        return $gc;
    }

    private function makeCreditProposal(?User $gc): Proposal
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

        $creator = User::factory()->create();
        $creator->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Documentos Aprovados',
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste: OutgoingSendGuardsTest).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        // O relatório recusa um mapa vazio (LF-100465): uma coluna comparável.
        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
            'bank_name' => 'CGD', 'prestacao' => '750,00€', 'duracao' => '30',
            'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'birth_date'          => '1980-01-01',
            'email'               => self::CLIENT,
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    private static function fromOf(Email $email): string
    {
        return $email->getFrom()[0]->getAddress();
    }

    /** @return array<int, string> */
    private static function replyTo(Email $email): array
    {
        return array_map(fn ($a) => $a->getAddress(), $email->getReplyTo());
    }

    private function assertReportedTheGc(): void
    {
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'Gestora de Crédito')
                && ($context['gc_email'] ?? null) === self::GC_EMAIL
                && ($context['gc_name'] ?? null) === self::GC_NAME)
            ->once();
    }

    /** O rodapé mostra o endereço que de facto enviou, não a mailbox recusada. */
    private function assertFooterShowsTheAddressUsed(Email $email): void
    {
        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString(self::FINANCING, $html, 'O rodapé mostra o endereço que enviou.');
        $this->assertStringNotContainsString(self::GC_EMAIL, $html, 'O rodapé não manda o cliente escrever à mailbox recusada.');
    }

    // ——— O critério de recusa ———

    public function test_only_a_rejection_that_names_the_senders_own_address_counts(): void
    {
        $own = new TransportException('550 Verification failed for <' . self::GC_EMAIL . '> 550 Sender verify failed');
        $this->assertTrue(GcSenderFallback::isSenderRejection($own, self::GC_EMAIL));

        // O mesmo texto sobre o DESTINATÁRIO não é culpa da mailbox da GC.
        $recipient = new TransportException('550 Verification failed for <gestor@bpi.pt> 550 Sender verify failed');
        $this->assertFalse(GcSenderFallback::isSenderRejection($recipient, self::GC_EMAIL));

        // Correspondência EXACTA: a GC ana@ não é culpada por uma recusa de joana@.
        $other = new TransportException('550-Verification failed for <joana.sa@lfimovida.example> 550 Sender verify failed');
        $this->assertFalse(GcSenderFallback::isSenderRejection($other, 'na.sa@lfimovida.example'));
        $this->assertTrue(GcSenderFallback::isSenderRejection($other, 'joana.sa@lfimovida.example'));

        $timeout = new TransportException('Connection to "smtp:587" timed out.');
        $this->assertFalse(GcSenderFallback::isSenderRejection($timeout, self::GC_EMAIL));
        $this->assertFalse(GcSenderFallback::isSenderRejection($own, null));
    }

    public function test_any_other_failure_is_not_retried(): void
    {
        $calls = [];
        $failure = new TransportException('Connection to "smtp:587" timed out.');

        try {
            GcSenderFallback::send(['address' => self::GC_EMAIL, 'name' => self::GC_NAME], function ($sender) use (&$calls, $failure) {
                $calls[] = $sender['address'];
                throw $failure;
            });
            $this->fail('A falha tinha de subir para o chamador.');
        } catch (TransportException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertSame([self::GC_EMAIL], $calls, 'Uma falha que não é do remetente não se repete.');
    }

    // ——— O nível do registo: error em produção, warning numa caixa de testes (LF-1548) ———

    /** @return array<int, string> os remetentes tentados */
    private function sendRejectedOnce(): array
    {
        $calls = [];
        GcSenderFallback::send(['address' => self::GC_EMAIL, 'name' => self::GC_NAME], function ($sender) use (&$calls) {
            $calls[] = $sender['address'];
            if (count($calls) === 1) {
                throw new TransportException('550 Verification failed for <' . self::GC_EMAIL . '> 550 Sender verify failed');
            }
        }, ['proposal_id' => 123]);

        return $calls;
    }

    public function test_without_the_recipient_override_the_fallback_is_an_error_for_glitchtip(): void
    {
        config(['mail.override.recipient' => '']);
        Log::spy();

        $this->assertSame([self::GC_EMAIL, self::FINANCING], $this->sendRejectedOnce());
        $this->assertReportedTheGc();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_on_a_test_box_with_the_recipient_override_the_fallback_is_a_warning(): void
    {
        // DEV: todo o email sai por uma só conta SMTP, que recusa qualquer GC
        // como remetente — o recurso é o previsto e não pode abrir cartões.
        config(['mail.override.recipient' => 'caixa-de-testes@lfimovida.example']);
        Log::spy();

        $this->assertSame([self::GC_EMAIL, self::FINANCING], $this->sendRejectedOnce(), 'O reenvio continua igual.');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'Gestora de Crédito')
                && ($context['gc_email'] ?? null) === self::GC_EMAIL)
            ->once();
        Log::shouldNotHaveReceived('error');
    }

    // ——— Notificações de cliente (canal mail) ———

    public function test_a_client_notification_whose_gc_is_rejected_goes_out_from_the_financing_mailbox(): void
    {
        Log::spy();
        $transport = SenderRejectingTransport::install([self::GC_EMAIL]);
        $proposal = $this->makeCreditProposal($this->makeGc());

        Notification::route('mail', self::CLIENT)->notifyNow(
            new FundingApprovedClientNotification(self::PAYLOAD, $proposal),
            ['mail']
        );

        $this->assertSame([self::GC_EMAIL], $transport->rejected, 'A 1.ª tentativa sai da GC e é recusada.');
        $delivered = $transport->deliveredTo(self::CLIENT);
        $this->assertCount(1, $delivered);
        $this->assertSame(self::FINANCING, self::fromOf($delivered[0]));
        $this->assertSame([self::FINANCING], self::replyTo($delivered[0]), 'Responder à mailbox recusada devolvia o email.');
        $this->assertFooterShowsTheAddressUsed($delivered[0]);
        $this->assertReportedTheGc();
    }

    public function test_a_client_notification_whose_gc_is_accepted_goes_out_from_her_once(): void
    {
        Log::spy();
        $transport = SenderRejectingTransport::install([]);
        $proposal = $this->makeCreditProposal($this->makeGc());

        Notification::route('mail', self::CLIENT)->notifyNow(
            new FundingApprovedClientNotification(self::PAYLOAD, $proposal),
            ['mail']
        );

        $delivered = $transport->deliveredTo(self::CLIENT);
        $this->assertCount(1, $delivered);
        $this->assertSame(self::GC_EMAIL, self::fromOf($delivered[0]));
        $this->assertStringContainsString(self::GC_EMAIL, $delivered[0]->getHtmlBody(), 'Aceite, o rodapé mostra a GC.');
        Log::shouldNotHaveReceived('error', fn ($message, $context = []) => isset($context['gc_email']));
    }

    public function test_a_staff_notification_is_not_touched(): void
    {
        $transport = SenderRejectingTransport::install([self::GC_EMAIL]);
        $proposal = $this->makeCreditProposal($this->makeGc());

        Notification::route('mail', 'staff@example.invalid')->notifyNow(
            new FundingStageChangedNotification(self::PAYLOAD, $proposal),
            ['mail']
        );

        $delivered = $transport->deliveredTo('staff@example.invalid');
        $this->assertCount(1, $delivered);
        $this->assertNotSame(self::GC_EMAIL, self::fromOf($delivered[0]));
        $this->assertSame([], $transport->rejected);
    }

    // ——— Relatório ao cliente (rota real) ———

    public function test_the_client_report_whose_gc_is_rejected_goes_out_from_the_financing_mailbox(): void
    {
        $ceo = User::factory()->create(['email' => 'ceo.copia@example.invalid']);
        $ceo->assignRole('CEO');
        EmailNotificationType::where('key', 'client_report_sent')->firstOrFail()->setting->update([
            'is_enabled'         => true,
            'recipient_type'     => 'roles',
            'recipient_roles'    => ['CEO'],
            'recipient_emails'   => [],
            'user_related_field' => null,
            'include_supervisor' => false,
        ]);
        $gc = $this->makeGc();
        $proposal = $this->makeCreditProposal($gc);

        Log::spy();
        $transport = SenderRejectingTransport::install([self::GC_EMAIL]);

        $this->actingAs($gc)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'   => 'Relatório de teste com as propostas dos bancos.',
                'action' => 'send',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $toClient = $transport->deliveredTo(self::CLIENT);
        $this->assertCount(1, $toClient, 'O cliente recebe o relatório uma vez.');
        $this->assertSame(self::FINANCING, self::fromOf($toClient[0]));
        $this->assertSame([self::FINANCING], self::replyTo($toClient[0]));
        $this->assertFooterShowsTheAddressUsed($toClient[0]);

        // A cópia interna nunca saiu da GC: segue uma vez, do remetente default.
        $toCeo = $transport->deliveredTo('ceo.copia@example.invalid');
        $this->assertCount(1, $toCeo);
        $this->assertSame([self::GC_EMAIL], $transport->rejected);

        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
        $this->assertReportedTheGc();
    }

    // ——— Alerta de nota ao cliente (rota real) ———

    public function test_the_client_note_alert_whose_gc_is_rejected_goes_out_from_the_financing_mailbox(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        $proposal = $this->makeCreditProposal($this->makeGc());
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        Log::spy();
        $transport = SenderRejectingTransport::install([self::GC_EMAIL]);

        $this->actingAs($ceo)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Precisamos das declarações em falta.',
            'assigned_to'       => 'cliente',
            'delivery_channels' => ['email'],
        ])->assertSessionHasNoErrors();

        $delivered = $transport->deliveredTo(self::CLIENT);
        $this->assertCount(1, $delivered);
        $this->assertSame(self::FINANCING, self::fromOf($delivered[0]));
        $this->assertSame([self::FINANCING], self::replyTo($delivered[0]));
        $this->assertFooterShowsTheAddressUsed($delivered[0]);
        $this->assertSame([self::GC_EMAIL], $transport->rejected);
        $this->assertReportedTheGc();
    }
}
