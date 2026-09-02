<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessNoteAlertMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\BaseNotification;
use App\Notifications\FundingApprovedClientNotification;
use App\Notifications\FundingDocumentsRejectedConsultantNotification;
use App\Notifications\GcProcessAssignedNotification;
use App\Notifications\PolicyCreatedClientNotification;
use App\Notifications\RgpdConsentReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100134 — os emails de CLIENTE de um processo de crédito mostram os
 * contactos (telefone + email) da Gestor(a) de Crédito ATRIBUÍDA no rodapé e
 * nos blocos de contacto, com fallback POR CAMPO para os contactos genéricos
 * da empresa. Emails de staff, seguros e restantes mantêm sempre os contactos
 * da empresa.
 */
class GcFooterContactsTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_PHONE = '+351 912 653 866';
    private const COMPANY_EMAIL = 'financiamento@lfimovida.pt';
    private const GC_PHONE = '+351 933 222 111';
    private const GC_EMAIL = 'gc.teste@lfimovida.example';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditTeamManager', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeGc(?string $phone = self::GC_PHONE, string $email = self::GC_EMAIL): User
    {
        $gc = User::factory()->create([
            'email' => $email,
            'phone_number' => $phone,
        ]);
        $gc->assignRole('CreditTeamManager');

        return $gc;
    }

    private function makeCreditProposal(?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage' => 'Crédito Aprovado',
            'priority' => 'media',
            'credit_manager_id' => $gc?->id,
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'requested_capital' => 150000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Cliente Teste',
            'email' => 'cliente.teste@example.invalid',
            'phone_number' => '910000000',
            'first_holder' => true,
        ])->save();

        return $proposal;
    }

    /**
     * Renderiza o HTML de uma notificação exatamente pelo caminho real:
     * BaseNotification::toMail() decide os dados da view (incl. a injeção de
     * $footerContact) e a view é renderizada com esses dados.
     */
    private function renderNotification(BaseNotification $notification): string
    {
        $mail = $notification->toMail(null);

        return view($mail->view, $mail->viewData)->render();
    }

    // ---------------------------------------------------------------
    // Proposal::footerContact()
    // ---------------------------------------------------------------

    public function test_footer_contact_uses_gc_fields_when_filled(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        $contact = $proposal->footerContact();

        $this->assertSame(self::GC_PHONE, $contact['phone']);
        $this->assertSame(self::GC_EMAIL, $contact['email']);
    }

    public function test_footer_contact_falls_back_per_field(): void
    {
        // GC sem telefone → telefone da empresa + email da GC (decisão 1).
        $proposal = $this->makeCreditProposal($this->makeGc(phone: ''));

        $contact = $proposal->footerContact();

        $this->assertSame(self::COMPANY_PHONE, $contact['phone']);
        $this->assertSame(self::GC_EMAIL, $contact['email']);
    }

    public function test_footer_contact_defaults_without_assigned_gc(): void
    {
        $proposal = $this->makeCreditProposal(null);

        $contact = $proposal->footerContact();

        $this->assertSame(self::COMPANY_PHONE, $contact['phone']);
        $this->assertSame(self::COMPANY_EMAIL, $contact['email']);
    }

    public function test_footer_contact_defaults_when_gc_no_longer_holds_the_role(): void
    {
        // A GC foi atribuída e depois desativada (papel trocado para
        // Inactive): credit_manager_id continua preenchido, mas os contactos
        // dela já não valem — caem os genéricos da empresa (re-verificação no
        // momento do uso, como em creditManagerOnCreate).
        Role::findOrCreate('Inactive', 'web');
        $gc = $this->makeGc();
        $proposal = $this->makeCreditProposal($gc);

        $gc->syncRoles(['Inactive']);

        $contact = $proposal->footerContact();

        $this->assertSame(self::COMPANY_PHONE, $contact['phone']);
        $this->assertSame(self::COMPANY_EMAIL, $contact['email']);
    }

    // ---------------------------------------------------------------
    // Emails-Notification de cliente (footer + contact-pills + help-contacts)
    // ---------------------------------------------------------------

    public function test_client_credit_email_renders_gc_contacts_in_footer_and_pills(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        // funding-approved-client usa o layout gold (footer) + contact-pills.
        $html = $this->renderNotification(new FundingApprovedClientNotification([
            'client_name' => 'Cliente Teste',
            'proposal_number' => 'LFS.08.001',
            'new_stage' => 'Crédito Aprovado',
        ], $proposal));

        $this->assertStringContainsString(self::GC_PHONE, $html);
        $this->assertStringContainsString(self::GC_EMAIL, $html);
        $this->assertStringNotContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringNotContainsString(self::COMPANY_EMAIL, $html);
    }

    public function test_client_credit_email_falls_back_per_field_in_render(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc(phone: ''));

        // rgpd-consent-reminder usa o layout gold (footer) + help-contacts.
        $html = $this->renderNotification(new RgpdConsentReminderNotification([
            'client_name' => 'Cliente Teste',
            'signing_url' => 'https://example.invalid/sign',
        ], $proposal));

        $this->assertStringContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringContainsString(self::GC_EMAIL, $html);
        $this->assertStringNotContainsString(self::COMPANY_EMAIL, $html);
    }

    public function test_client_credit_email_without_gc_keeps_company_contacts(): void
    {
        $proposal = $this->makeCreditProposal(null);

        $html = $this->renderNotification(new FundingApprovedClientNotification([
            'client_name' => 'Cliente Teste',
            'proposal_number' => 'LFS.08.001',
            'new_stage' => 'Crédito Aprovado',
        ], $proposal));

        $this->assertStringContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringContainsString(self::COMPANY_EMAIL, $html);
    }

    // ---------------------------------------------------------------
    // Emails de staff / seguros — NUNCA levam os contactos da GC
    // ---------------------------------------------------------------

    public function test_staff_credit_email_always_keeps_company_contacts(): void
    {
        // Mesmo com GC atribuída e com contactos preenchidos, um email de
        // STAFF (key fora de CLIENT_CREDIT_KEYS) mantém os contactos da
        // empresa no rodapé.
        $proposal = $this->makeCreditProposal($this->makeGc());

        $html = $this->renderNotification(new FundingDocumentsRejectedConsultantNotification([
            'client_name' => 'Cliente Teste',
            'proposal_number' => 'LFS.08.001',
        ], $proposal));

        $this->assertStringContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringContainsString(self::COMPANY_EMAIL, $html);
        $this->assertStringNotContainsString(self::GC_PHONE, $html);
        $this->assertStringNotContainsString(self::GC_EMAIL, $html);
    }

    public function test_staff_notification_never_gets_footer_contact_injected(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        $mail = (new GcProcessAssignedNotification([
            'proposal_number' => 'LFS.08.001',
            'gc_name' => 'GC Teste',
        ], $proposal))->toMail(null);

        $this->assertArrayNotHasKey('footerContact', $mail->viewData);
    }

    public function test_insurance_email_keeps_company_contacts(): void
    {
        // policy_created_client (seguros) usa contact-pills mas não está em
        // CLIENT_CREDIT_KEYS e o relatedModel não é um Proposal de crédito.
        $html = $this->renderNotification(new PolicyCreatedClientNotification([
            'client_name' => 'Cliente Teste',
            'policy_number' => 'AP-123',
        ], null));

        $this->assertStringContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringContainsString(self::COMPANY_EMAIL, $html);
    }

    // ---------------------------------------------------------------
    // Mailables (ClientReportMail / ProcessNoteAlertMail)
    // ---------------------------------------------------------------

    public function test_client_report_mail_shows_gc_contacts_for_the_client_leg(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        $html = (new ClientReportMail(
            bodyText: 'Segue o relatório.',
            processNumber: 'LFS.08.001',
            clientName: 'Cliente Teste',
            recipientName: 'Cliente Teste',
            audience: 'client',
            footerContact: $proposal->footerContact(),
        ))->render();

        $this->assertStringContainsString(self::GC_PHONE, $html);
        $this->assertStringContainsString(self::GC_EMAIL, $html);
        $this->assertStringNotContainsString(self::COMPANY_PHONE, $html);
    }

    public function test_client_report_mail_internal_copy_keeps_company_contacts(): void
    {
        // As cópias internas não recebem footerContact (call site passa null).
        $html = (new ClientReportMail(
            bodyText: 'Segue o relatório.',
            processNumber: 'LFS.08.001',
            clientName: 'Cliente Teste',
            recipientName: 'Consultor Teste',
            audience: 'internal',
            footerContact: null,
        ))->render();

        $this->assertStringContainsString(self::COMPANY_PHONE, $html);
        $this->assertStringContainsString(self::COMPANY_EMAIL, $html);
    }

    public function test_process_note_alert_mail_shows_gc_contacts_only_when_passed(): void
    {
        $proposal = $this->makeCreditProposal($this->makeGc());

        $clientHtml = (new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'Cliente Teste',
            footerContact: $proposal->footerContact(),
        ))->render();

        $internalHtml = (new ProcessNoteAlertMail(
            noteText: 'Nota de teste.',
            processNumber: 'LFS.08.001',
            recipientName: 'Consultor Teste',
        ))->render();

        $this->assertStringContainsString(self::GC_PHONE, $clientHtml);
        $this->assertStringContainsString(self::GC_EMAIL, $clientHtml);
        $this->assertStringContainsString(self::COMPANY_PHONE, $internalHtml);
        $this->assertStringNotContainsString(self::GC_PHONE, $internalHtml);
    }
}
