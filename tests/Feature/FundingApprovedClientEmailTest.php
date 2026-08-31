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
use App\Notifications\FundingApprovedClientNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-241 — "Email automático para crédito aprovado".
 *
 * Reaching "Crédito Aprovado" only fired the staff-facing
 * funding_stage_changed; the client learned about it from the consultant, if
 * and when the consultant remembered. These drive the real stage-update route
 * so the trigger condition itself is covered, not just the service call.
 */
class FundingApprovedClientEmailTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'cliente.teste@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditManager', 'CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function seedType(bool $enabled = true): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_approved_client'],
            [
                'name'        => 'Crédito Aprovado (Cliente)',
                'description' => 'teste',
                'category'    => 'financing',
                'is_active'   => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled'         => $enabled,
                'recipient_type'     => 'user_related',
                'recipient_roles'    => [],
                'recipient_emails'   => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned'   => false,
            ]
        );
    }

    private function makeProposal(string $stage = 'Banco Selecionado', string $email = self::CLIENT_EMAIL): Proposal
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
            'email'               => $email,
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
            'client_email'      => $email,
            'client_name'       => 'Cliente Teste',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $proposal;
    }

    private function creditManager(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $user;
    }

    private function moveToStage(Proposal $proposal, string $stage)
    {
        return $this->actingAs($this->creditManager())
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => $stage]);
    }

    /**
     * The second stage-write path. The notification block is duplicated
     * byte-for-byte between updateStage and updateStageFromDetail, so it has to
     * be exercised separately — a fix applied to only one of the two would pass
     * every test that drives just the first.
     */
    private function moveToStageFromDetail(Proposal $proposal, string $stage)
    {
        return $this->actingAs($this->creditManager())
            ->patch(route('process.update-stage-detail', ['id' => $proposal->id]), ['stage' => $stage]);
    }


    /**
     * Nothing at all left the building — asserted at the TRANSPORT, which is
     * the only layer that sees everything (LF-100150).
     *
     * Not Mail::fake(): Illuminate\Support\Testing\Fakes\MailFake::raw() is
     * an EMPTY METHOD. It records nothing, so Mail::assertNothingOutgoing()
     * is blind to exactly the call this test has to catch — a bare
     * Mail::raw() to the client, which is what a mutation of the
     * EmailNotificationService::send() call site produces. Verified: with that
     * mutation applied, Mail::fake() + assertNothingOutgoing() stayed green.
     *
     * phpunit.xml pins MAIL_MAILER=array, so the real mailer's Symfony
     * transport collects every message actually handed to it — raw text,
     * Mailable, anything. That is the assertion with no hole in it.
     */
    private function assertNoMailLeftTheBuilding(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        $this->assertInstanceOf(
            ArrayTransport::class,
            $transport,
            'MAIL_MAILER must be "array" (phpunit.xml) for this assertion to mean anything'
        );
        $this->assertCount(0, $transport->messages(), 'an email reached the mail transport');
    }

    private function flushMailTransport(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        if ($transport instanceof ArrayTransport) {
            $transport->flush();
        }
    }

    public function test_client_is_emailed_when_the_process_reaches_credito_aprovado(): void
    {
        Notification::fake();
        $this->seedType();
        $proposal = $this->makeProposal();

        $this->moveToStage($proposal, 'Crédito Aprovado')->assertSuccessful();

        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);

        Notification::assertSentOnDemand(
            FundingApprovedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    /**
     * The toggle in Admin → Definições de Email is the only switch: with the
     * type disabled nothing may reach the client.
     *
     * Asserted on the TRANSPORT, not on one notification class (LF-100150).
     * `assertNotSentTo(..., FundingApprovedClientNotification::class)` is
     * trivially satisfied by code that sends something ELSE: under a mutation
     * replacing the EmailNotificationService::send() call with a bare
     * Mail::raw() to the client, this test stayed green while the email left
     * the building — the toggle is checked INSIDE send(), so bypassing send()
     * bypasses the toggle. See assertNoMailLeftTheBuilding().
     */
    public function test_no_client_email_when_the_type_is_disabled(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        $this->seedType(false);
        $proposal = $this->makeProposal();

        $this->moveToStage($proposal, 'Crédito Aprovado')->assertSuccessful();

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
        $this->assertNoMailLeftTheBuilding();
    }

    public function test_other_stages_do_not_send_the_approved_email(): void
    {
        Notification::fake();
        $this->seedType();
        $proposal = $this->makeProposal();

        $this->moveToStage($proposal, 'Simulação de Bancos Enviada')->assertSuccessful();

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
    }

    /**
     * Re-saving a process that is already approved must not send a second copy.
     */
    public function test_email_is_not_resent_when_the_stage_is_written_again(): void
    {
        $this->seedType();
        $proposal = $this->makeProposal('Crédito Aprovado');

        Notification::fake();
        $this->moveToStage($proposal, 'Crédito Aprovado')->assertSuccessful();

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
    }

    public function test_nothing_is_sent_when_the_holder_email_is_invalid(): void
    {
        Notification::fake();
        $this->seedType();
        $proposal = $this->makeProposal('Banco Selecionado', 'nao-e-um-email');

        $this->moveToStage($proposal, 'Crédito Aprovado')->assertSuccessful();

        Notification::assertNothingSentTo(Notification::route('mail', 'nao-e-um-email'));
        Notification::assertCount(0);
    }

    public function test_client_is_emailed_from_the_detail_page_path_too(): void
    {
        Notification::fake();
        $this->seedType();
        $proposal = $this->makeProposal();

        $this->moveToStageFromDetail($proposal, 'Crédito Aprovado')->assertRedirect();

        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);

        Notification::assertSentOnDemand(
            FundingApprovedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    /** Same transport-level assertion for the second, duplicated write path. */
    public function test_detail_page_path_respects_the_toggle(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        $this->seedType(false);
        $proposal = $this->makeProposal();

        $this->moveToStageFromDetail($proposal, 'Crédito Aprovado')->assertRedirect();

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
        $this->assertNoMailLeftTheBuilding();
    }

    /**
     * The template has to render for real — it resolves the consultant and the
     * credit manager off the proposal, which is where a template like this
     * usually breaks.
     */
    public function test_template_renders(): void
    {
        $proposal = $this->makeProposal();

        $html = view('emails.notifications.funding-approved-client', [
            'data' => [
                'client_name'     => 'Cliente Teste',
                'proposal_number' => '5001',
                'new_stage'       => 'Crédito Aprovado',
            ],
            'relatedModel' => $proposal,
            'notifiable'   => null,
        ])->render();

        $this->assertStringContainsString('Crédito Aprovado', $html);
        $this->assertStringContainsString('Cliente Teste', $html);
        $this->assertStringContainsString('5001', $html);

        // Born on-design (LF-268): the branded XD "gold" shell, not a bespoke
        // layout. Asserted so the Package R redesign cannot silently un-style
        // this email — if the shared layout moves, this fails loudly.
        $this->assertStringContainsString('img/email/email-header.png', $html);
        $this->assertStringContainsString('lfimovida', $html);
    }
}
