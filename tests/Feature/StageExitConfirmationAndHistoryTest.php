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
use App\Models\ProposalEmailLog;
use App\Models\ProposalStatusHistory;
use App\Notifications\FundingApprovedClientNotification;
use App\Notifications\FundingDeededClientNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100483 — sair de uma etapa final pede confirmação; re-entrar numa etapa
 * cujo email ao cliente já saiu não o repete; toda a mudança manual de etapa
 * escreve «Etapa alterada de X para Y por <nome>» no histórico.
 */
class StageExitConfirmationAndHistoryTest extends TestCase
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

    private function histories(Proposal $p)
    {
        return ProposalStatusHistory::where('proposal_id', $p->id)->pluck('description');
    }

    public function test_leaving_a_final_stage_without_confirmation_is_refused_on_both_paths(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Escriturado');

        $this->actingAs($this->gestoraDeCredito())
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_leave_final']);
        $this->assertSame('Escriturado', $proposal->fresh()->stage);

        // «Simulação banco» is not auto-managed: the only thing that can refuse
        // it here is the final-stage confirmation (a review found the old
        // target 'Documentos Aprovados' refused by rejectIfAutoManagedTarget).
        $this->actingAs($this->gestoraDeCredito())
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasErrors('confirm_leave_final');
        $this->assertSame('Escriturado', $proposal->fresh()->stage);
        $this->assertCount(0, $this->histories($proposal));
    }

    public function test_leaving_a_final_stage_with_confirmation_works_on_both_paths(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Escriturado');

        $this->moveToStage($proposal, 'Simulação banco', ['confirm_leave_final' => true])->assertSuccessful();
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);

        $other = $this->makeProposal('Descontinuado');
        $this->moveToStageFromDetail($other, 'Simulação banco', ['confirm_leave_final' => true])->assertSessionHasNoErrors();
        $this->assertSame('Simulação banco', $other->fresh()->stage);
    }

    public function test_non_final_moves_need_no_confirmation(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Documentos Aprovados');

        $this->moveToStage($proposal, 'Simulação banco')->assertSuccessful();
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_reentering_escriturado_does_not_resend_the_client_email_but_staff_still_gets_it(): void
    {
        Mail::fake();
        $this->seedType('funding_deeded_client');
        $this->seedType('funding_deeded');
        $proposal = $this->makeProposal('Escrituras Agendada');
        $count = fn (string $key) => ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', $key)->count();

        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();
        $this->assertSame(1, $count('funding_deeded_client'));

        $this->moveToStage($proposal, 'Escrituras Agendada', ['confirm_leave_final' => true])->assertSuccessful();
        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();

        $this->assertSame('Escriturado', $proposal->fresh()->stage);
        $this->assertSame(1, $count('funding_deeded_client'), 'client email resent on re-entry');
        $this->assertTrue($this->histories($proposal)->contains(fn ($d) => str_contains($d, 'Email ao cliente não reenviado (já enviado em ')));
    }

    public function test_staff_email_still_goes_on_reentry_when_the_client_one_was_already_sent(): void
    {
        Notification::fake();
        $this->seedType('funding_deeded_client');
        $this->seedType('funding_deeded');
        $type = EmailNotificationType::where('key', 'funding_deeded')->first();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['recipient_type' => 'emails', 'recipient_emails' => ['gc@example.invalid']]);
        $proposal = $this->makeProposal('Escrituras Agendada');
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'funding_deeded_client',
            'recipient_email' => self::CLIENT_EMAIL, 'subject' => 'x', 'sent_at' => now()->subDay(),
        ]);

        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();

        Notification::assertSentOnDemand(\App\Notifications\FundingDeededNotification::class);
        Notification::assertSentOnDemandTimes(\App\Notifications\FundingDeededClientNotification::class, 0);
    }

    public function test_reentering_credito_aprovado_does_not_resend_when_already_sent(): void
    {
        Notification::fake();
        $this->seedType('funding_approved_client');
        $proposal = $this->makeProposal('Banco Selecionado');
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'funding_approved_client',
            'recipient_email' => self::CLIENT_EMAIL, 'subject' => 'x', 'sent_at' => now()->subDay(),
        ]);

        $this->moveToStageFromDetail($proposal, 'Crédito Aprovado')->assertSessionHasNoErrors();

        Notification::assertNothingSentTo(new \Illuminate\Notifications\AnonymousNotifiable());
        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        $this->assertTrue($this->histories($proposal)->contains(fn ($d) => str_contains($d, 'não reenviado')));
    }

    public function test_first_entry_still_sends_the_client_email(): void
    {
        Notification::fake();
        $this->seedType('funding_approved_client');
        $proposal = $this->makeProposal('Banco Selecionado');

        $this->moveToStage($proposal, 'Crédito Aprovado')->assertSuccessful();

        Notification::assertSentOnDemand(FundingApprovedClientNotification::class);
    }

    public function test_every_manual_stage_move_writes_a_history_line_on_both_paths(): void
    {
        Notification::fake();
        $user = $this->gestoraDeCredito();
        $a = $this->makeProposal('Documentos Aprovados');
        $b = $this->makeProposal('Documentos Aprovados');

        $this->actingAs($user)->patch(route('process.update-stage', ['id' => $a->id]), ['stage' => 'Simulação banco'])->assertSuccessful();
        $this->actingAs($user)->patch(route('process.update-stage-detail', ['id' => $b->id]), ['stage' => 'Simulação banco'])->assertSessionHasNoErrors();

        foreach ([$a, $b] as $p) {
            $this->assertContains(
                'Etapa alterada de «Documentos Aprovados» para «Simulação banco» por ' . $user->name . '.',
                $this->histories($p)->all()
            );
        }
    }

    public function test_unchanged_stage_writes_no_history(): void
    {
        Notification::fake();
        $proposal = $this->makeProposal('Documentos Aprovados');

        $this->moveToStage($proposal, 'Documentos Aprovados')->assertSuccessful();

        $this->assertCount(0, $this->histories($proposal));
    }

    private function logClientEmail(Proposal $proposal, string $type, ?string $stage, string $subject = 'x', string $to = self::CLIENT_EMAIL): void
    {
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => $to, 'subject' => $subject,
            'context' => $stage ? ['new_stage' => $stage] : null,
            'sent_at' => now()->subDay(),
        ]);
    }

    public function test_the_log_records_the_stage_the_client_email_was_sent_for(): void
    {
        Mail::fake();
        $this->seedType('funding_deeded_client');
        $proposal = $this->makeProposal('Escrituras Agendada');

        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();

        $row = ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_deeded_client')->first();
        $this->assertSame('Escriturado', $row?->context['new_stage'] ?? null);
    }

    public function test_cancelled_then_discontinued_tells_the_client_both_times(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Simulação banco');
        $this->logClientEmail($proposal, 'funding_cancelled_client', 'Cancelado');

        $this->moveToStage($proposal, 'Descontinuado', ['cancel_reason' => 'o cliente desistiu da compra'])->assertSuccessful();

        Notification::assertSentOnDemand(\App\Notifications\FundingCancelledClientNotification::class);
        $this->assertFalse($this->histories($proposal)->contains(fn ($d) => str_contains($d, 'não reenviado')));
    }

    public function test_reentering_cancelado_does_not_resend_the_cancel_email(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Simulação banco');
        $this->logClientEmail($proposal, 'funding_cancelled_client', 'Cancelado');

        $this->moveToStage($proposal, 'Cancelado', ['cancel_reason' => 'o cliente desistiu da compra'])->assertSuccessful();

        Notification::assertSentOnDemandTimes(\App\Notifications\FundingCancelledClientNotification::class, 0);
        $this->assertTrue($this->histories($proposal)->contains(fn ($d) => str_contains($d, 'não reenviado')));
    }

    /** Rows written before the stage was logged: the subject says which stage it was. */
    public function test_a_legacy_discontinued_row_does_not_block_a_cancel_email(): void
    {
        Notification::fake();
        $this->seedType('funding_cancelled_client');
        $proposal = $this->makeProposal('Simulação banco');
        $this->logClientEmail($proposal, 'funding_cancelled_client', null, 'O teu financiamento foi descontinuado');

        $this->moveToStage($proposal, 'Cancelado', ['cancel_reason' => 'o cliente desistiu da compra'])->assertSuccessful();

        Notification::assertSentOnDemand(\App\Notifications\FundingCancelledClientNotification::class);
    }

    public function test_a_staff_copy_of_the_client_type_does_not_count_as_sent_to_the_client(): void
    {
        Notification::fake();
        $this->seedType('funding_deeded_client');
        $proposal = $this->makeProposal('Escrituras Agendada');
        $this->logClientEmail($proposal, 'funding_deeded_client', 'Escriturado', 'x', 'gestora@example.invalid');

        $this->moveToStage($proposal, 'Escriturado')->assertSuccessful();

        Notification::assertSentOnDemand(FundingDeededClientNotification::class);
    }

    public function test_the_explicit_resend_flag_sends_again_and_says_so_in_the_history(): void
    {
        Notification::fake();
        $this->seedType('funding_deeded_client');
        $user = $this->gestoraDeCredito();
        $proposal = $this->makeProposal('Escrituras Agendada');
        $this->logClientEmail($proposal, 'funding_deeded_client', 'Escriturado');

        $this->actingAs($user)
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), ['stage' => 'Escriturado', 'resend_client_email' => true])
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(FundingDeededClientNotification::class);
        $this->assertTrue($this->histories($proposal)->contains(
            fn ($d) => str_contains($d, 'Email ao cliente reenviado a pedido de ' . $user->name)
        ));
        $this->assertFalse($this->histories($proposal)->contains(fn ($d) => str_contains($d, 'não reenviado')));
    }

    /**
     * Mida drives the same route: the preview warns that the move leaves a
     * final stage, and the confirmed call carries confirm_leave_final — without
     * it every Mida move out of Escriturado/Cancelado/Descontinuado failed.
     */
    public function test_mida_warns_in_the_preview_and_confirms_on_the_real_call(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal('Escriturado');
        $this->actingAs($ceo);
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);

        $preview = $registry->execute('update_process_stage', ['process_id' => $proposal->id, 'stage' => 'Simulação banco'], $ceo);
        $this->assertTrue($preview['ok'], $preview['content']);
        $this->assertStringContainsString('Vai sair de uma etapa final («Escriturado»)', $preview['content']);
        $this->assertSame('Escriturado', $proposal->fresh()->stage);

        $done = $registry->execute('update_process_stage', ['process_id' => $proposal->id, 'stage' => 'Simulação banco', 'dry_run' => false], $ceo);
        $this->assertTrue($done['ok'], $done['content']);
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_mida_preview_has_no_final_stage_warning_for_an_ordinary_move(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal('Documentos Aprovados');
        $this->actingAs($ceo);

        $preview = app(\App\Services\Mida\MidaToolRegistry::class)
            ->execute('update_process_stage', ['process_id' => $proposal->id, 'stage' => 'Simulação banco'], $ceo);

        $this->assertTrue($preview['ok'], $preview['content']);
        $this->assertStringNotContainsString('etapa final', $preview['content']);
    }
}
