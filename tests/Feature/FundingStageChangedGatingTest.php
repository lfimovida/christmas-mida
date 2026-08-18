<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingStageChangedNotification;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Auditoria de bypass de email (2026-08): os alertas de mudança de estado do
 * financiamento tinham de deixar de ser enviados com um `notify()` directo e
 * passar a ser encaminhados pela gestão central de Definições de Email
 * (EmailNotificationService), que respeita o toggle is_enabled do tipo e
 * resolve os destinatários configurados.
 *
 * Estes testes fixam o contrato que ambas as correcções (ProposalRgpdConsent e
 * FundingDocumentRequestService) passaram a usar: send('funding_stage_changed').
 */
class FundingStageChangedGatingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    /**
     * Cria o tipo gerido 'funding_stage_changed' com destinatário user_related
     * pelo creator_id — a mesma configuração-base do seeder.
     */
    private function seedType(bool $enabled): void
    {
        $type = EmailNotificationType::create([
            'key'         => 'funding_stage_changed',
            'name'        => 'Estado do Financiamento Alterado',
            'description' => 'teste',
            'category'    => 'financing',
            'is_active'   => true,
        ]);

        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => $enabled,
            'recipient_type'             => 'user_related',
            'recipient_roles'            => [],
            'recipient_emails'           => [],
            'user_related_field'         => 'creator_id',
            'include_supervisor'         => false,
            'include_assigned'           => false,
        ]);
    }

    private function makeProposal(User $creator): Proposal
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

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ]);
    }

    /**
     * Com o tipo desativado, o alerta NÃO deve sair — antes da correcção o
     * notify() directo ignorava o toggle e enviava sempre.
     */
    public function test_stage_change_alert_is_suppressed_when_type_disabled(): void
    {
        Notification::fake();
        $this->seedType(false);

        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $proposal = $this->makeProposal($creator);

        $this->assertFalse(EmailNotificationService::isEnabled('funding_stage_changed'));

        EmailNotificationService::send('funding_stage_changed', [
            'old_stage'       => 'Novo',
            'new_stage'       => 'RGPD enviado',
            'proposal_id'     => $proposal->id,
            'proposal_number' => $proposal->number,
            'client_name'     => 'Cliente Teste',
        ], $proposal);

        Notification::assertNothingSent();
    }

    /**
     * Com o tipo ativado, o serviço resolve o criador (creator_id) e envia-lhe
     * o FundingStageChangedNotification.
     */
    public function test_stage_change_alert_reaches_creator_when_type_enabled(): void
    {
        Notification::fake();
        $this->seedType(true);

        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $proposal = $this->makeProposal($creator);

        $this->assertTrue(EmailNotificationService::isEnabled('funding_stage_changed'));

        EmailNotificationService::send('funding_stage_changed', [
            'old_stage'       => 'RGPD enviado',
            'new_stage'       => 'Documentos requisitados',
            'proposal_id'     => $proposal->id,
            'proposal_number' => $proposal->number,
            'client_name'     => 'Cliente Teste',
        ], $proposal);

        Notification::assertSentTo($creator, FundingStageChangedNotification::class);
    }
}
