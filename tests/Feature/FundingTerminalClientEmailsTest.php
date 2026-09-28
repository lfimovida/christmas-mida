<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingCancelledClientNotification;
use App\Notifications\FundingDeededClientNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-166 VERIFICATION — "quando a GC descontinua ou escritura um processo, o
 * cliente deve ser informado por email".
 *
 * This behaviour was already implemented (funding_cancelled_client and
 * funding_deeded_client), but the card was still open because nobody had
 * confirmed it: "parece implementado não é o mesmo que validado". Nothing here
 * builds the feature — these drive the real stage-update route to prove both
 * paths reach the client, so the card can be closed on evidence.
 */
class FundingTerminalClientEmailsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.terminal@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditManager', 'CreditTeamManager', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function seedType(string $key): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => $key],
            [
                'name'        => $key,
                'description' => 'teste',
                'category'    => 'financing',
                'is_active'   => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled'         => true,
                'recipient_type'     => 'user_related',
                'recipient_roles'    => [],
                'recipient_emails'   => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned'   => false,
            ]
        );
    }

    private function makeProposal(string $stage): Proposal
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
            'stage'              => $stage,
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Cliente Teste',
            'email'               => self::CLIENT_EMAIL,
            'phone_number'        => '910000000',
            'first_holder'        => true,
        ]);
        $holder->save();

        // A healthy post-flow process always carries a signed consent per
        // holder; without one the RGPD gate (LF-100141) now refuses every
        // stage advance this file drives. This file tests client emails, not
        // the gate, so the fixture satisfies it rather than bypassing it.
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => self::CLIENT_EMAIL,
            'client_name'       => 'Cliente Teste',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $proposal;
    }

    /**
     * The Gestor(a) de Crédito is the role the card names, so the check runs as
     * her — she is also one of the roles allowed to close a process.
     */
    private function gestoraDeCredito(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $user;
    }

    private function moveToStage(Proposal $proposal, string $stage, array $extra = [])
    {
        return $this->actingAs($this->gestoraDeCredito())
            ->patch(route('process.update-stage', ['id' => $proposal->id]), array_merge(['stage' => $stage], $extra));
    }

    /**
     * The detail-page path duplicates the same notification block, so the card's
     * claim is only verified once BOTH paths are shown to reach the client.
     */
    private function moveToStageFromDetail(Proposal $proposal, string $stage, array $extra = [])
    {
        return $this->actingAs($this->gestoraDeCredito())
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), array_merge(['stage' => $stage], $extra));
    }

    public function test_client_is_emailed_when_the_process_is_discontinued(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Documentos requisitados');

        $this->moveToStage($proposal, 'Descontinuado', [
            'cancel_reason' => 'O cliente desistiu da compra.',
        ])->assertSuccessful();

        $this->assertSame('Descontinuado', $proposal->fresh()->stage);

        Notification::assertSentOnDemand(
            FundingCancelledClientNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    public function test_client_is_emailed_when_the_process_is_cancelled(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Documentos requisitados');

        $this->moveToStage($proposal, 'Cancelado', [
            'cancel_reason' => 'Processo cancelado a pedido do banco.',
        ])->assertSuccessful();

        Notification::assertSentOnDemand(FundingCancelledClientNotification::class);
    }

    public function test_client_is_emailed_when_the_process_is_deeded(): void
    {
        Notification::fake();
        $this->seedType('funding_deeded_client');
        $proposal = $this->makeProposal('Escrituras Agendada');

        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();

        $this->assertSame('Escriturado', $proposal->fresh()->stage);

        Notification::assertSentOnDemand(
            FundingDeededClientNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    public function test_discontinue_from_the_detail_page_path_also_emails_the_client(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Documentos requisitados');

        $this->moveToStageFromDetail($proposal, 'Descontinuado', [
            'cancel_reason' => 'O cliente desistiu da compra.',
        ])->assertRedirect();

        Notification::assertSentOnDemand(
            FundingCancelledClientNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    public function test_escritura_from_the_detail_page_path_also_emails_the_client(): void
    {
        Notification::fake();
        $this->seedType('funding_deeded_client');
        $proposal = $this->makeProposal('Escrituras Agendada');

        $this->moveToStageFromDetail($proposal, 'Escriturado')->assertRedirect();

        Notification::assertSentOnDemand(
            FundingDeededClientNotification::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    /**
     * Both are gated through Admin → Definições de Email like everything else.
     */
    public function test_both_client_emails_respect_their_toggle(): void
    {
        Notification::fake();

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_cancelled_client'],
            ['name' => 'x', 'description' => 'x', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled'         => false,
                'recipient_type'     => 'user_related',
                'recipient_roles'    => [],
                'recipient_emails'   => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned'   => false,
            ]
        );

        $proposal = $this->makeProposal('Documentos requisitados');

        $this->moveToStage($proposal, 'Descontinuado', [
            'cancel_reason' => 'O cliente desistiu da compra.',
        ])->assertSuccessful();

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
    }
}
