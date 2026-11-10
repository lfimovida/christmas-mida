<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Package R (LF-268): every automatic-email template should render on the shared
 * branded "gold" layout (emails.layouts.gold-email) matching the Adobe XD.
 *
 * The marker values below are RECONCILED against the extracted Adobe XD
 * (emails-template-0447 / emails-fluxo1-74e9, hi-res renders) — not guessed:
 *   - gold #E2A90C: sampled from the XD hi-res as RGB (226,169,12) = #E2A90C.
 *   - grey #E6E6E6: the page background and the "Olá" intro card, sampled as
 *     RGB (230,230,230) = #E6E6E6.
 *   - footer: the Banco de Portugal Intermediação de Crédito bar carries the
 *     single legal identity — NIF 517750201, Registo BdP n.º 0007611, Supervisão
 *     Banco de Portugal — verbatim as shown in the XD footer artwork.
 *
 * This test renders a representative sample of the converted templates and asserts
 * those markers are present. It also guards against the legacy blue design
 * (#00A4DF / #B8E6F5) leaking back in.
 */
class BrandedEmailTemplatesTest extends TestCase
{
    /** Markers that prove the shared gold-email layout wrapped the content. */
    private function assertBranded(string $html): void
    {
        // Header artwork from the shared layout.
        $this->assertStringContainsString('img/email/email-header.png', $html);
        // Gold brand colour from the XD (sampled (226,169,12)).
        $this->assertStringContainsString('#E2A90C', $html);
        // Neutral grey from the XD (page bg + "Olá" card, sampled (230,230,230)).
        $this->assertStringContainsString('#E6E6E6', $html);
        // Shared legal footer, verbatim from the XD's Banco de Portugal bar.
        $this->assertStringContainsString('Registo BdP', $html);
        $this->assertStringContainsString('0007611', $html);
        $this->assertStringContainsString('517750201', $html);
        $this->assertStringContainsString('Supervisão: Banco de Portugal', $html);
        // Legacy blue palette must be gone.
        $this->assertStringNotContainsString('#00A4DF', $html);
        $this->assertStringNotContainsString('#B8E6F5', $html);
    }

    public static function templateProvider(): array
    {
        return [
            // view name => sample data
            'password-reset' => ['emails.password-reset', [
                'user' => (object) ['name' => 'Ana', 'email' => 'ana@example.com'],
                'url' => 'https://app.example.com/reset/abc',
            ]],
            'set-password' => ['emails.notifications.set-password', [
                'user' => (object) ['name' => 'Ana', 'email' => 'ana@example.com'],
                'url' => 'https://app.example.com/set/abc',
            ]],
            'set-password-academy' => ['emails.notifications.set-password-academy', [
                'user' => (object) ['name' => 'Ana', 'email' => 'ana@example.com'],
                'url' => 'https://app.example.com/set/abc',
            ]],
            'quiz-available' => ['emails.notifications.quiz-available', [
                'data' => [
                    'trainee_name' => 'Ana',
                    'quiz_title' => 'Módulo 1',
                    'quiz_description' => 'Avaliação inicial',
                    'module_name' => 'Introdução',
                    'available_from' => 'Hoje',
                    'available_until' => 'Amanhã',
                    'quiz_url' => 'https://app.example.com/quiz/1',
                ],
            ]],
            'schedule-created' => ['emails.notifications.schedule-created', [
                'data' => [
                    'recipient_name' => 'Ana',
                    'schedule_title' => 'Sessão 1',
                    'schedule_description' => 'Formação presencial',
                    'sessions' => [
                        ['start_time' => '10:00', 'end_time' => '12:00'],
                    ],
                    'location' => 'Portimão',
                    'schedule_type' => 'Formação',
                    'module_name' => 'Introdução',
                    'class_name' => 'Turma A',
                ],
            ]],
            'trainee-registered' => ['emails.notifications.trainee-registered', [
                'data' => ['user_name' => 'Ana'],
            ]],
            'trainee-reproved' => ['emails.notifications.trainee-reproved', [
                'data' => [
                    'trainee_name' => 'Ana',
                    'quiz_name' => 'Módulo 1',
                    'score' => 4,
                    'max_score' => 10,
                    'date' => '01/01/2026',
                ],
            ]],
            'post-training-followup-form-sent' => ['emails.post-training-followup-form-sent', [
                'relatedModel' => null,
            ]],
            'post-training-followup-form-submitted' => ['emails.post-training-followup-form-submitted', [
                'data' => ['user_name' => 'Ana'],
                'relatedModel' => null,
            ]],
            'commission-generated' => ['emails.notifications.commission-generated', [
                'data' => ['month' => 6, 'year' => 2026, 'net_amount' => 1500.50],
            ]],
            'commission-status-changed' => ['emails.notifications.commission-status-changed', [
                'data' => ['period' => '06/2026', 'old_status' => 'Pendente', 'new_status' => 'Pago'],
            ]],
            'client-birthday-upcoming' => ['emails.notifications.client-birthday-upcoming', [
                'data' => ['lead_days' => 3, 'client_name' => 'Ana', 'birthday' => '01/01', 'turning_age' => 40, 'policies_count' => 2],
            ]],
            'contact' => ['emails.contact', [
                'data' => ['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '910000000', 'message' => 'Olá'],
            ]],
            'recrutamento' => ['emails.recrutamento', [
                'data' => ['nomeCompleto' => 'Ana', 'email' => 'ana@example.com', 'contacto' => '910000000'],
            ]],
            'contact-form-submitted' => ['emails.notifications.contact-form-submitted', [
                'data' => ['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '910000000', 'message' => 'Olá'],
            ]],
            'recruitment-form-submitted' => ['emails.notifications.recruitment-form-submitted', [
                'data' => ['nomeCompleto' => 'Ana', 'email' => 'ana@example.com', 'contacto' => '910000000'],
            ]],
            'recruitment-candidate-confirmation' => ['emails.notifications.recruitment-candidate-confirmation', [
                'data' => ['nomeCompleto' => 'Ana', 'email' => 'ana@example.com', 'contacto' => '910000000', 'submitted_at' => '01/01/2026'],
            ]],
            'lead-wants-contact' => ['emails.notifications.lead-wants-contact', [
                'data' => ['simulation_type' => 'auto', 'email' => 'ana@example.com', 'phone' => '910000000', 'premium_total' => 100.0, 'capital' => '10000'],
            ]],
            'new-lead-created' => ['emails.notifications.new-lead-created', [
                'data' => ['simulation_type' => 'auto', 'email' => 'ana@example.com', 'phone' => '910000000', 'premium_total' => 100.0, 'capital' => '10000'],
            ]],
            'new-insurance-proposal' => ['emails.notifications.new-insurance-proposal', [
                'data' => ['proposal_number' => 'LFS.01.001', 'insurance_type' => 'Auto'],
                'relatedModel' => null,
            ]],
            'proposal-approved' => ['emails.notifications.proposal-approved', [
                'data' => ['proposal_number' => 'LFS.01.001', 'proposal_id' => 1, 'agent_name' => 'Ana', 'status' => 'Aprovada', 'notes' => 'ok'],
            ]],
            'proposal-rejected' => ['emails.notifications.proposal-rejected', [
                'data' => ['proposal_number' => 'LFS.01.001', 'proposal_id' => 1, 'agent_name' => 'Ana', 'status' => 'Recusada', 'notes' => 'motivo'],
            ]],
            'proposal-status-changed' => ['emails.notifications.proposal-status-changed', [
                'data' => ['proposal_number' => 'LFS.01.001', 'proposal_id' => 1, 'client_name' => 'Ana', 'agent_name' => 'Rui', 'old_status' => 'A', 'new_status' => 'B', 'notes' => 'n'],
            ]],
            'policy-created' => ['emails.notifications.policy-created', [
                'data' => ['policy_number' => 'AP-1', 'base_api' => 100.0, 'complementary_api' => 50.0, 'proposal_number' => 'LFS.01.001'],
            ]],
            'policy-status-changed' => ['emails.notifications.policy-status-changed', [
                'data' => ['policy_number' => 'AP-1', 'proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'agent_name' => 'Rui', 'old_status' => 'A', 'new_status' => 'B', 'notes' => 'n'],
            ]],
            'policy-payment-at-risk' => ['emails.notifications.policy-payment-at-risk', [
                'data' => ['policy_number' => 'AP-1', 'holder_name' => 'Ana', 'status_label' => 'Em atraso', 'days_overdue' => 5, 'due_date' => '01/01/2026'],
            ]],
            'pdeads-eligible' => ['emails.notifications.pdeads-eligible', [
                'data' => ['consultant_name' => 'Ana', 'active_policies_count' => 5, 'eligible_since' => '01/01/2026'],
            ]],
            // LF-1654
            'pdeads-renewal' => ['emails.notifications.pdeads-renewal', [
                'data' => ['expired' => [['name' => 'Ana', 'role' => 'Consultor', 'course_on' => '01/09/2025', 'expires_on' => '01/09/2026']], 'entering' => [], 'validity_months' => 12, 'warning_days' => 60, 'url' => 'https://x'],
            ]],
            'gc-process-assigned' => ['emails.notifications.gc-process-assigned', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'gc_name' => 'Rui', 'assigned_by_name' => 'CM', 'detail_url' => 'https://x'],
            ]],
            'gc-process-assigned-agent' => ['emails.notifications.gc-process-assigned-agent', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'gc_name' => 'Rui', 'previous_gc_name' => 'Zé', 'detail_url' => 'https://x'],
            ]],
            'gc-process-assigned-cm-copy' => ['emails.notifications.gc-process-assigned-cm-copy', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'gc_name' => 'Rui', 'assigned_by_name' => 'CM', 'detail_url' => 'https://x'],
            ]],
            'gc-process-unassigned' => ['emails.notifications.gc-process-unassigned', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'submitted_by_name' => 'Rui', 'detail_url' => 'https://x'],
            ]],
            'process-assigned' => ['emails.notifications.process-assigned', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'assigned_to_name' => 'Rui', 'assigned_by_name' => 'CM', 'detail_url' => 'https://x'],
                'relatedModel' => null,
            ]],
            'process-note-added' => ['emails.notifications.process-note-added', [
                'data' => ['proposal_number' => 'LFS.01.001', 'client_name' => 'Ana', 'author_name' => 'Rui', 'note' => 'nota'],
                'relatedModel' => null,
            ]],
            'new-user-registered' => ['emails.notifications.new-user-registered', [
                'data' => ['user_name' => 'Ana', 'user_email' => 'ana@example.com', 'role' => 'Consultor'],
            ]],
            'user-role-changed' => ['emails.notifications.user-role-changed', [
                'data' => ['user_name' => 'Ana', 'old_role' => 'A', 'new_role' => 'B'],
            ]],
        ];
    }

    #[DataProvider('templateProvider')]
    public function test_template_renders_on_branded_layout(string $view, array $data): void
    {
        $html = View::make($view, $data)->render();
        $this->assertNotEmpty($html);
        $this->assertBranded($html);
    }

    /**
     * The shared footer now carries the group's single legal identity
     * (NIF 517750201). Templates that previously repeated a second, different
     * entity/NIF in-body (515326720) must no longer do so — otherwise the email
     * renders two conflicting legal entities. Footer stays the single source.
     */
    public function test_single_legal_identity_no_duplicate_entity(): void
    {
        $cases = [
            'emails.notifications.pdeads-eligible' => [
                'data' => ['consultant_name' => 'Ana', 'active_policies_count' => 5, 'eligible_since' => '01/01/2026'],
            ],
            'emails.notifications.trainee-reproved' => [
                'data' => ['trainee_name' => 'Ana', 'quiz_name' => 'Módulo 1', 'score' => 4, 'max_score' => 10, 'date' => '01/01/2026'],
            ],
        ];

        foreach ($cases as $view => $data) {
            $html = View::make($view, $data)->render();
            // The redundant in-body entity/NIF must be gone.
            $this->assertStringNotContainsString('515326720', $html, "$view still repeats the in-body NIF");
            // The footer's single legal identity must remain.
            $this->assertStringContainsString('517750201', $html, "$view is missing the footer legal identity");
        }
    }

    public static function realEstateTemplateProvider(): array
    {
        $data = ['data' => [
            'client_name' => 'Maria', 'consultant_name' => 'Ana', 'consultant_phone' => '912000000',
            'stage' => 'Consentimento RGPD', 'property_label' => 'Vila Real', 'process_number' => 'LFI.09.001',
            'pending_items' => ['Assinar o consentimento RGPD.'], 'signing_url' => 'https://app.example.com/s',
            'contract_url' => null, 'upload_url' => 'https://app.example.com/u',
        ]];

        return [
            'owner-reminder' => ['emails.notifications.real-estate-owner-reminder', $data],
            'rgpd-consent-request' => ['emails.notifications.real-estate-rgpd-consent-request', $data],
            'rgpd-consent-confirmed' => ['emails.notifications.real-estate-rgpd-consent-confirmed', $data],
            'rgpd-signed' => ['emails.notifications.real-estate-rgpd-signed', $data],
            'listing-contract-request' => ['emails.notifications.real-estate-listing-contract-request', $data],
            'property-documents-request' => ['emails.notifications.real-estate-property-documents-request', $data],
            'property-document-rejected' => ['emails.notifications.real-estate-property-document-rejected', $data],
            'property-documents-submitted' => ['emails.notifications.real-estate-property-documents-submitted', $data],
        ];
    }

    /**
     * Real-estate emails carry the mediation identity and the real-estate
     * team's contacts — not the credit intermediary's BdP bar, financiamento@
     * and the Portimão address they used to inherit (Ricardo, 23/09/2026).
     */
    #[DataProvider('realEstateTemplateProvider')]
    public function test_real_estate_emails_carry_the_real_estate_footer(string $view, array $data): void
    {
        $html = View::make($view, $data)->render();

        $this->assertStringContainsString('img/email/email-header.png', $html);
        $this->assertStringContainsString('imobiliaria@lfimovida.pt', $html);
        $this->assertStringContainsString('912 653 866', $html);
        $this->assertStringContainsString('wa.me/351912653866', $html);
        $this->assertStringContainsString('Mediação Imobiliária', $html);
        $this->assertStringContainsString('515326720', $html);

        $this->assertStringNotContainsString('Registo BdP', $html);
        $this->assertStringNotContainsString('financiamento@lfimovida.pt', $html);
        $this->assertStringNotContainsString('Portimão', $html);
    }

    public function test_the_ami_licence_appears_only_once_it_is_known(): void
    {
        [$view, $data] = self::realEstateTemplateProvider()['owner-reminder'];

        $this->assertStringNotContainsString('AMI', View::make($view, $data)->render());

        config(['real_estate_mediator.ami_license' => '12345']);
        $this->assertStringContainsString('Licença AMI n.º 12345', View::make($view, $data)->render());
    }
}
