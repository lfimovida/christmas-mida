<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessNoteAlertMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\BaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Decisão do André (30/09), revendo a LF-308: os emails de CLIENTE do
 * processo de crédito saem em nome da Gestor(a) de Crédito ATRIBUÍDA — From e
 * Reply-To = a GC —, como os emails aos bancos já saíam. Sem GC (ou com um
 * email inválido, ou uma GC que perdeu o papel) caem no endereço dos
 * financiamentos (config mail.credit_from). As cópias de staff mantêm o
 * remetente default.
 *
 * Caminhos cobertos: as 13 notificações de CLIENT_CREDIT_KEYS
 * (BaseNotification::toMail), o relatório ao cliente (ClientReportMail, pela
 * rota) e o alerta de nota ao cliente (ProcessNoteAlertMail, pela rota).
 */
class CreditClientGcSenderTest extends TestCase
{
    use RefreshDatabase;

    // O último carácter do nome e do endereço importa: um From com o nome de
    // outra pessoa ou o endereço dos financiamentos falha a comparação.
    private const GC_EMAIL = 'ana.sa@lfimovida.example';
    private const GC_NAME = 'Ana Sá';
    private const FINANCING = 'financiamento@lfimovida.pt';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'Inactive'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['mail.credit_from' => ['address' => self::FINANCING, 'name' => 'L&F Financiamentos']]);
    }

    private function makeGc(string $email = self::GC_EMAIL, string $role = 'CreditManager'): User
    {
        $gc = User::factory()->create(['email' => $email, 'name' => self::GC_NAME, 'phone_number' => '933222111']);
        $gc->assignRole($role);

        return $gc;
    }

    private function makeCreditProposal(?User $gc, int $sector = 2): Proposal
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
            'business_sector_id' => $sector,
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
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    private function payload(): array
    {
        return [
            'client_name'     => 'João Silva',
            'proposal_id'     => 123,
            'proposal_number' => 'LFS.08.001',
            'financing_type'  => 'Crédito Pessoal',
            'old_stage'       => 'Banco Selecionado',
            'new_stage'       => 'Crédito Aprovado',
        ];
    }

    private function notificationFor(string $key, ?Proposal $proposal): BaseNotification
    {
        $class = 'App\\Notifications\\' . str_replace('_', '', ucwords($key, '_')) . 'Notification';
        $this->assertTrue(class_exists($class), "Falta a classe de notificação para a key {$key}.");

        return new $class($this->payload(), $proposal);
    }

    // ——— Proposal::clientCreditSender (a resolução única) ———

    public function test_the_sender_is_the_assigned_gc(): void
    {
        $sender = $this->makeCreditProposal($this->makeGc())->clientCreditSender();

        $this->assertSame(['address' => self::GC_EMAIL, 'name' => self::GC_NAME, 'is_gc' => true], $sender);
    }

    public function test_the_sender_falls_back_to_the_financing_mailbox_when_the_gc_cannot_sign(): void
    {
        // Âncora positiva: uma GC válida assina.
        $this->assertSame(self::GC_EMAIL, $this->makeCreditProposal($this->makeGc())->clientCreditSender()['address']);

        $fallback = ['address' => self::FINANCING, 'name' => 'L&F Financiamentos', 'is_gc' => false];

        // Sem GC atribuída.
        $this->assertSame($fallback, $this->makeCreditProposal(null)->clientCreditSender());
        // GC com um email inválido.
        $this->assertSame($fallback, $this->makeCreditProposal($this->makeGc('sem-arroba'))->clientCreditSender());
        // GC com espaços à volta do email: assina com o endereço aparado, como
        // o rodapé (From e Reply-To não podem divergir).
        $this->assertSame('espacos@lfimovida.example', $this->makeCreditProposal($this->makeGc(' espacos@lfimovida.example '))->clientCreditSender()['address']);
        // GC que perdeu o papel (desativada → Inactive).
        $this->assertSame($fallback, $this->makeCreditProposal($this->makeGc('ex.gc@lfimovida.example', 'Inactive'))->clientCreditSender());
    }

    // ——— Notificações de cliente (BaseNotification) ———

    public function test_every_client_credit_notification_comes_from_and_replies_to_the_gc(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        foreach (BaseNotification::CLIENT_CREDIT_KEYS as $key) {
            $mail = $this->notificationFor($key, $proposal)->toMail('joao@teste.pt');

            $this->assertSame([self::GC_EMAIL, self::GC_NAME], $mail->from, "A key {$key} tem de sair em nome da GC.");
            $this->assertSame([[self::GC_EMAIL, self::GC_NAME]], $mail->replyTo, "A key {$key} tem de responder à GC.");
        }
    }

    public function test_without_a_gc_every_client_credit_notification_uses_the_financing_mailbox(): void
    {
        $proposal = $this->makeCreditProposal(null);

        foreach (BaseNotification::CLIENT_CREDIT_KEYS as $key) {
            $mail = $this->notificationFor($key, $proposal)->toMail('joao@teste.pt');

            $this->assertSame([self::FINANCING, 'L&F Financiamentos'], $mail->from, "A key {$key} sem GC sai dos financiamentos.");
            // Reply-To = o contacto do rodapé, que sem GC é o da empresa.
            $this->assertSame([[config('mail.footer_contacts.email'), null]], $mail->replyTo, "A key {$key}: Reply-To do rodapé.");
        }
    }

    public function test_staff_notifications_of_a_process_with_a_gc_keep_the_default_sender(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        // Âncora positiva: no MESMO processo, a key de cliente sai da GC.
        $this->assertSame(
            [self::GC_EMAIL, self::GC_NAME],
            $this->notificationFor('funding_documents_rejected', $proposal)->toMail('joao@teste.pt')->from
        );

        foreach (['funding_stage_changed', 'funding_documents_rejected_consultant', 'gc_process_assigned'] as $key) {
            $mail = $this->notificationFor($key, $proposal)->toMail('staff@example.invalid');

            $this->assertSame([], (array) $mail->from, "A key de staff {$key} mantém o remetente default.");
            $this->assertSame([], (array) $mail->replyTo, "A key de staff {$key} não tem Reply-To.");
        }
    }

    // ——— Relatório ao cliente (rota real) ———

    private function enableReportWithCeoCopy(): User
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

        return $ceo;
    }

    private function sendReport(User $author, Proposal $proposal): void
    {
        $this->actingAs($author)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body'   => 'Relatório de teste com as propostas dos bancos.',
                'action' => 'send',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    public function test_the_client_report_goes_out_from_the_gc_and_the_internal_copy_does_not(): void
    {
        $this->enableReportWithCeoCopy();
        $gc = $this->makeGc();
        $proposal = $this->makeCreditProposal($gc);

        Mail::fake();
        $this->sendReport($gc, $proposal);

        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $envelope = $mail->envelope();

            return $mail->hasTo('joao@teste.pt')
                && $envelope->from?->address === self::GC_EMAIL
                && $envelope->from?->name === self::GC_NAME
                && count($envelope->replyTo) === 1
                && $envelope->replyTo[0]->address === self::GC_EMAIL
                && $envelope->replyTo[0]->name === self::GC_NAME;
        });

        // A cópia interna ao CEO mantém o remetente default e não tem Reply-To.
        Mail::assertSent(ClientReportMail::class, function (ClientReportMail $mail) {
            $envelope = $mail->envelope();

            return $mail->hasTo('ceo.copia@example.invalid')
                && $mail->audience === 'internal'
                && $envelope->from === null
                && $envelope->replyTo === [];
        });
    }

    public function test_the_client_report_without_a_gc_goes_out_from_the_financing_mailbox(): void
    {
        $this->enableReportWithCeoCopy();
        $author = $this->makeGc('autora@lfimovida.example');
        $proposal = $this->makeCreditProposal(null);

        Mail::fake();
        $this->sendReport($author, $proposal);

        // Quem ENVIA não é a GC do processo: sem GC atribuída, o remetente é o
        // dos financiamentos, nunca o utilizador que carregou em "Enviar".
        Mail::assertSent(ClientReportMail::class, fn (ClientReportMail $mail) => $mail->hasTo('joao@teste.pt')
            && $mail->envelope()->from?->address === self::FINANCING);
    }

    // ——— Alerta de nota ao cliente (rota real) ———

    private function addClientNote(User $author, Proposal $proposal): void
    {
        $this->actingAs($author)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Precisamos das declarações em falta.',
            'assigned_to'       => 'cliente',
            'delivery_channels' => ['email'],
        ])->assertSessionHasNoErrors();
    }

    public function test_the_client_note_alert_goes_out_from_the_gc(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        $proposal = $this->makeCreditProposal($this->makeGc());
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        Mail::fake();
        $this->addClientNote($ceo, $proposal);

        Mail::assertSent(ProcessNoteAlertMail::class, function (ProcessNoteAlertMail $mail) {
            $envelope = $mail->envelope();

            return $mail->hasTo('joao@teste.pt')
                && $envelope->from?->address === self::GC_EMAIL
                && $envelope->from?->name === self::GC_NAME
                && $envelope->replyTo[0]->address === self::GC_EMAIL
                && $envelope->replyTo[0]->name === self::GC_NAME;
        });
    }

    public function test_the_client_note_alert_without_a_gc_goes_out_from_the_financing_mailbox(): void
    {
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
        $proposal = $this->makeCreditProposal(null);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        Mail::fake();
        $this->addClientNote($ceo, $proposal);

        Mail::assertSent(ProcessNoteAlertMail::class, fn (ProcessNoteAlertMail $mail) => $mail->hasTo('joao@teste.pt')
            && $mail->envelope()->from?->address === self::FINANCING);
    }

    public function test_internal_note_and_report_legs_ignore_a_gc_sender_passed_by_mistake(): void
    {
        $gcSender = ['address' => self::GC_EMAIL, 'name' => self::GC_NAME, 'is_gc' => true];

        // Âncora positiva: na perna do cliente, o remetente passado é usado.
        $client = new ProcessNoteAlertMail(noteText: 'n', processNumber: 'P', forClient: true, clientSender: $gcSender);
        $this->assertSame(self::GC_EMAIL, $client->envelope()->from?->address);

        $note = new ProcessNoteAlertMail(noteText: 'n', processNumber: 'P', forClient: false, clientSender: $gcSender);
        $this->assertNull($note->envelope()->from);
        $this->assertSame([], $note->envelope()->replyTo);

        $report = new ClientReportMail(bodyText: 'b', processNumber: 'P', audience: 'internal', clientSender: $gcSender);
        $this->assertNull($report->envelope()->from);
        $this->assertSame([], $report->envelope()->replyTo);
    }
}
