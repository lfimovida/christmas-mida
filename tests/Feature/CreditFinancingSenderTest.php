<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessNoteAlertMail;
use App\Notifications\BaseNotification;
use Tests\TestCase;

/**
 * LF-308 — os emails de CLIENTE do processo de crédito saem do endereço dos
 * financiamentos (config mail.credit_from, default financiamento@lfimovida.pt
 * / "L&F Financiamentos") em vez do noreply genérico (mail.from).
 *
 * O âmbito é a mesma audiência da LF-100134: as 12 notificações de cliente
 * (BaseNotification::CLIENT_CREDIT_KEYS) e as pernas de CLIENTE de
 * ClientReportMail / ProcessNoteAlertMail. Emails de staff, bancos e seguros
 * mantêm o remetente default.
 */
class CreditFinancingSenderTest extends TestCase
{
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

    public function test_the_sender_is_configurable_via_env_override(): void
    {
        config(['mail.credit_from' => ['address' => 'credito@teste.pt', 'name' => 'Equipa de Crédito']]);

        $mail = $this->notificationFor('funding_documents_rejected')->toMail('cliente@example.invalid');

        $this->assertSame(['credito@teste.pt', 'Equipa de Crédito'], $mail->from);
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
}
