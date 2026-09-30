<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessNoteAlertMail;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\BaseNotification;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * LF-308 — os emails de CLIENTE do processo de crédito saem do endereço dos
 * financiamentos (config mail.credit_from, default financiamento@lfimovida.pt
 * / "L&F Financiamentos") em vez do noreply genérico (mail.from) QUANDO o
 * processo não tem GC atribuída; com GC, saem em nome dela (decisão de 30/09,
 * ver CreditClientGcSenderTest).
 *
 * O âmbito é a mesma audiência da LF-100134: as 12 notificações de cliente
 * (BaseNotification::CLIENT_CREDIT_KEYS) e as pernas de CLIENTE de
 * ClientReportMail / ProcessNoteAlertMail. Emails de staff, bancos e seguros
 * mantêm o remetente default.
 */
class CreditFinancingSenderTest extends TestCase
{
    use RefreshDatabase;

    /** Payload genérico que satisfaz os getSubject() de todas as keys. */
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

    private function notificationFor(string $key): BaseNotification
    {
        // A mesma resolução de EmailNotificationService::getNotificationClass.
        $class = 'App\\Notifications\\' . str_replace('_', '', ucwords($key, '_')) . 'Notification';
        $this->assertTrue(class_exists($class), "Falta a classe de notificação para a key {$key}.");

        return new $class($this->payload());
    }

    public function test_every_client_credit_notification_uses_the_financing_sender(): void
    {
        config(['mail.credit_from' => ['address' => 'financiamento@lfimovida.pt', 'name' => 'L&F Financiamentos']]);

        foreach (BaseNotification::CLIENT_CREDIT_KEYS as $key) {
            $mail = $this->notificationFor($key)->toMail('cliente@example.invalid');

            $this->assertSame(
                ['financiamento@lfimovida.pt', 'L&F Financiamentos'],
                $mail->from,
                "A key de cliente {$key} tem de sair do endereço dos financiamentos."
            );
        }
    }

    public function test_staff_and_insurance_notifications_keep_the_default_sender(): void
    {
        config(['mail.credit_from' => ['address' => 'financiamento@lfimovida.pt', 'name' => 'L&F Financiamentos']]);

        // Staff do crédito, cópia interna da devolução e um email de cliente de
        // SEGUROS — nenhum está em CLIENT_CREDIT_KEYS, nenhum muda de remetente.
        foreach (['funding_stage_changed', 'funding_documents_rejected_consultant', 'policy_created_client'] as $key) {
            $mail = $this->notificationFor($key)->toMail('destinatario@example.invalid');

            $this->assertSame([], (array) $mail->from, "A key {$key} tem de manter o remetente default (noreply).");
        }
    }

    /**
     * O override tem de funcionar pela ENV real, não só por config() num teste:
     * é `env()` dentro de config/mail.php que decide, e é isso que um staging
     * usa. Reavaliamos o ficheiro de configuração com a variável posta.
     */
    public function test_the_sender_is_configurable_via_the_real_env_variables(): void
    {
        $this->withCreditFromEnv('credito@teste.pt', 'Equipa de Crédito');

        $this->assertSame('credito@teste.pt', config('mail.credit_from.address'));
        $this->assertSame('Equipa de Crédito', config('mail.credit_from.name'));

        $mail = $this->notificationFor('funding_documents_rejected')->toMail('cliente@example.invalid');

        $this->assertSame(['credito@teste.pt', 'Equipa de Crédito'], $mail->from);
    }

    /**
     * A armadilha do Coolify: uma variável NÃO DEFINIDA chega ao contentor
     * como STRING VAZIA (o compose interpola `${VAR}` para ""), e nesse caso
     * env() devolve "" em vez do default — o remetente cairia silenciosamente
     * no noreply genérico em produção. Por isso config/mail.php usa `?:`.
     */
    public function test_an_empty_env_value_falls_back_to_the_financing_default(): void
    {
        $this->withCreditFromEnv('', '');

        $this->assertSame('financiamento@lfimovida.pt', config('mail.credit_from.address'));
        $this->assertSame('L&F Financiamentos', config('mail.credit_from.name'));

        $mail = $this->notificationFor('funding_documents_rejected')->toMail('cliente@example.invalid');

        $this->assertSame(['financiamento@lfimovida.pt', 'L&F Financiamentos'], $mail->from);
    }

    /**
     * O override documentado só é real se as variáveis chegarem ao contentor.
     * O docker-compose.yml enumera as variáveis de ambiente uma a uma: uma que
     * não esteja na lista NÃO passa, e o `app`/`scheduler` de qualquer staging
     * mandaria emails de cliente com o From do endereço REAL de produção
     * (MAIL_OVERRIDE_RECIPIENT reescreve o destinatário, nunca o remetente).
     */
    public function test_docker_compose_passes_the_credit_sender_vars_to_app_and_scheduler(): void
    {
        $compose = Yaml::parseFile(base_path('docker-compose.yml'));

        foreach (['app', 'scheduler'] as $service) {
            $env = $compose['services'][$service]['environment'] ?? [];

            foreach (['MAIL_CREDIT_FROM_ADDRESS', 'MAIL_CREDIT_FROM_NAME'] as $var) {
                $this->assertArrayHasKey(
                    $var,
                    $env,
                    "O serviço {$service} tem de passar {$var} — sem isso o override por ambiente é letra morta."
                );
            }
        }
    }

    /** Repõe config('mail.credit_from') a partir da ENV, como no arranque real. */
    private function withCreditFromEnv(string $address, string $name): void
    {
        putenv("MAIL_CREDIT_FROM_ADDRESS={$address}");
        putenv("MAIL_CREDIT_FROM_NAME={$name}");
        $_ENV['MAIL_CREDIT_FROM_ADDRESS'] = $address;
        $_ENV['MAIL_CREDIT_FROM_NAME'] = $name;
        $_SERVER['MAIL_CREDIT_FROM_ADDRESS'] = $address;
        $_SERVER['MAIL_CREDIT_FROM_NAME'] = $name;

        $fresh = require config_path('mail.php');
        config(['mail.credit_from' => $fresh['credit_from']]);
    }

    protected function tearDown(): void
    {
        foreach (['MAIL_CREDIT_FROM_ADDRESS', 'MAIL_CREDIT_FROM_NAME'] as $var) {
            putenv($var);
            unset($_ENV[$var], $_SERVER[$var]);
        }

        parent::tearDown();
    }

    // ——— Reply-To (revisão: "responder" e "o contacto indicado" tinham de coincidir) ———

    private function proposalWithCreditManager(?string $gcEmail): Proposal
    {
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $gc = null;
        if ($gcEmail !== null) {
            $gc = User::factory()->create(['email' => $gcEmail, 'phone_number' => '912000000']);
            $gc->assignRole('CreditManager');
        }

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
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
            'creator_id'         => $gc?->id ?? User::factory()->create()->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Documentos requisitados',
            'priority'           => 'media',
        ]);
    }

    public function test_client_credit_notifications_with_a_gc_come_from_and_reply_to_the_gc(): void
    {
        $proposal = $this->proposalWithCreditManager('gestora@lfimovida.pt');
        $gcName = $proposal->creditManager()->first()->name;

        $class = 'App\\Notifications\\FundingDocumentsRejectedNotification';
        $mail = (new $class($this->payload(), $proposal))->toMail('cliente@example.invalid');

        // Decisão de 30/09 (revê a LF-308): com GC atribuída o email sai em
        // nome dela — From e "Responder" = a GC, como os emails aos bancos.
        $this->assertSame(['gestora@lfimovida.pt', $gcName], $mail->from);
        $this->assertSame([['gestora@lfimovida.pt', $gcName]], $mail->replyTo);
    }

    public function test_without_a_credit_manager_the_sender_falls_back_to_the_financing_mailbox(): void
    {
        $proposal = $this->proposalWithCreditManager(null);

        $class = 'App\\Notifications\\FundingDocumentsRejectedNotification';
        $mail = (new $class($this->payload(), $proposal))->toMail('cliente@example.invalid');

        $this->assertSame(['financiamento@lfimovida.pt', 'L&F Financiamentos'], $mail->from);
    }

    public function test_without_a_credit_manager_the_reply_to_falls_back_to_the_financing_mailbox(): void
    {
        $proposal = $this->proposalWithCreditManager(null);

        $class = 'App\\Notifications\\FundingDocumentsRejectedNotification';
        $mail = (new $class($this->payload(), $proposal))->toMail('cliente@example.invalid');

        $this->assertSame([['financiamento@lfimovida.pt', null]], $mail->replyTo);
    }

    public function test_staff_notifications_get_no_reply_to(): void
    {
        $proposal = $this->proposalWithCreditManager('gestora@lfimovida.pt');

        $class = 'App\\Notifications\\FundingDocumentsRejectedConsultantNotification';
        $mail = (new $class($this->payload(), $proposal))->toMail('consultor@example.invalid');

        $this->assertSame([], (array) $mail->replyTo);
        $this->assertSame([], (array) $mail->from);
    }

    public function test_client_report_client_copy_uses_the_financing_sender(): void
    {
        $mail = new ClientReportMail(
            bodyText: 'Relatório de teste.',
            processNumber: 'LFS.08.001',
            clientName: 'João Silva',
            recipientName: 'João Silva',
            audience: 'client',
        );

        $from = $mail->envelope()->from;
        $this->assertNotNull($from, 'A cópia do cliente tem de definir o remetente dos financiamentos.');
        $this->assertSame('financiamento@lfimovida.pt', $from->address);
        $this->assertSame('L&F Financiamentos', $from->name);
    }

    public function test_client_report_internal_copy_keeps_the_default_sender(): void
    {
        $mail = new ClientReportMail(
            bodyText: 'Relatório de teste.',
            processNumber: 'LFS.08.001',
            clientName: 'João Silva',
            recipientName: 'Consultor Teste',
            audience: 'internal',
        );

        $this->assertNull($mail->envelope()->from, 'As cópias internas mantêm o remetente default.');
    }

    public function test_process_note_client_leg_uses_the_financing_sender(): void
    {
        $mail = new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'João Silva',
            forClient: true,
        );

        $from = $mail->envelope()->from;
        $this->assertNotNull($from);
        $this->assertSame('financiamento@lfimovida.pt', $from->address);
    }

    public function test_process_note_internal_and_partner_legs_keep_the_default_sender(): void
    {
        $mail = new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'Consultor Teste',
            forClient: false,
        );

        $this->assertNull($mail->envelope()->from);
    }

    public function test_client_report_client_copy_replies_to_the_footer_contact(): void
    {
        $mail = new ClientReportMail(
            bodyText: 'Relatório de teste.',
            processNumber: 'LFS.08.001',
            clientName: 'João Silva',
            recipientName: 'João Silva',
            audience: 'client',
            footerContact: ['phone' => '912000000', 'email' => 'gestora@lfimovida.pt'],
        );

        $replyTo = $mail->envelope()->replyTo;
        $this->assertCount(1, $replyTo);
        $this->assertSame('gestora@lfimovida.pt', $replyTo[0]->address);
    }

    public function test_client_report_internal_copy_has_no_reply_to(): void
    {
        $mail = new ClientReportMail(
            bodyText: 'Relatório de teste.',
            processNumber: 'LFS.08.001',
            clientName: 'João Silva',
            recipientName: 'Consultor Teste',
            audience: 'internal',
            footerContact: ['phone' => '912000000', 'email' => 'gestora@lfimovida.pt'],
        );

        $this->assertSame([], $mail->envelope()->replyTo);
    }

    public function test_process_note_client_leg_replies_to_the_footer_contact(): void
    {
        $mail = new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'João Silva',
            footerContact: ['phone' => '912000000', 'email' => 'gestora@lfimovida.pt'],
            forClient: true,
        );

        $replyTo = $mail->envelope()->replyTo;
        $this->assertCount(1, $replyTo);
        $this->assertSame('gestora@lfimovida.pt', $replyTo[0]->address);
    }

    public function test_process_note_internal_leg_has_no_reply_to(): void
    {
        $mail = new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'Consultor Teste',
            forClient: false,
        );

        $this->assertSame([], $mail->envelope()->replyTo);
    }
}
