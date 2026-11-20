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
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Notifications\FundingCancelledClientNotification;
use App\Notifications\RgpdConsentRejectedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100861 — the rules of `rgpd:check-expired` that no test pinned (audit
 * round 2, mutants on main a824dfb6b): each test here fails with the mutant
 * named in its docblock applied.
 *
 * The command refuses a process whose RGPD consent was not signed in 7 days,
 * emails the client and warns the co-holders who did sign. Who gets refused
 * and who gets an email is the part that reaches clients.
 */
class RgpdConsentExpiryRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        foreach (['rgpd_consent_rejected', 'rgpd_consent_expired', 'funding_cancelled_client'] as $key) {
            $this->enableType($key);
        }
        $this->proposalStatus('funding-pending-validation');
        $this->proposalStatus('funding-rgpd-rejected');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');

        Notification::fake();
    }

    /**
     * Mutant E1 (stage filter removed). 23/07: the first live run refused
     * processes already past RGPD and emailed their clients; the client does
     * not want that. A stale unsigned consent on a process that moved on is
     * left alone.
     */
    public function test_a_stale_consent_on_a_process_past_the_rgpd_phase_is_left_alone(): void
    {
        $past = $this->process('Documentos Aprovados');
        $this->holder($past, 'past@example.invalid', sentDaysAgo: 20);

        $live = $this->process('RGPD enviado');
        $this->holder($live, 'live@example.invalid', sentDaysAgo: 20);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('Documentos Aprovados', $past->fresh()->stage);
        $this->assertNull(ProposalRgpdConsent::where('proposal_id', $past->id)->first()->rejected_at);
        $this->assertNotContains('past@example.invalid', $this->mailedTo(RgpdConsentRejectedNotification::class));

        // live control: the same consent on a process still in RGPD is refused
        $this->assertSame('Recusado RGPD', $live->fresh()->stage);
        $this->assertContains('live@example.invalid', $this->mailedTo(RgpdConsentRejectedNotification::class));
    }

    /**
     * Mutant E12 (`subDays($days + 1)` → `subDays($days)`). The client keeps
     * the whole of day 7 (it gets the «expira hoje» reminder); refusal only
     * from day 8.
     */
    public function test_the_client_keeps_the_whole_seventh_day(): void
    {
        $day7 = $this->process('RGPD enviado');
        $this->holder($day7, 'day7@example.invalid', sentDaysAgo: 7);

        $day8 = $this->process('RGPD enviado');
        $this->holder($day8, 'day8@example.invalid', sentDaysAgo: 8);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('RGPD enviado', $day7->fresh()->stage);
        $this->assertSame('Recusado RGPD', $day8->fresh()->stage);
    }

    /**
     * Mutant E11 (scope loses `whereNull('superseded_at')`). A consent that was
     * replaced (email corrected, request re-sent) is history: it must not
     * refuse the process while the new one is still inside its 7 days.
     */
    public function test_a_superseded_consent_does_not_refuse_the_process(): void
    {
        $proposal = $this->process('RGPD enviado');
        $holder = $this->holder($proposal, 'old@example.invalid', sentDaysAgo: 20, superseded: true);
        $this->consent($proposal, $holder, 'new@example.invalid', sentDaysAgo: 1);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
        $this->assertSame([], $this->mailedTo(RgpdConsentRejectedNotification::class));
    }

    /**
     * Mutant E14 (client email sent without the consent's address). The
     * refusal goes to the address the consent was sent to.
     * Mutant E10 (history row not written): the timeline says why it closed.
     */
    public function test_the_refusal_email_goes_to_the_consent_address_and_the_history_says_why(): void
    {
        $proposal = $this->process('RGPD enviado');
        $this->holder($proposal, 'cliente.rgpd@example.invalid', sentDaysAgo: 10);

        Artisan::call('rgpd:check-expired');

        $this->assertSame(['cliente.rgpd@example.invalid'], $this->mailedTo(RgpdConsentRejectedNotification::class));
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->get();
        $this->assertCount(1, $history);
        $this->assertSame(ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id'), (int) $history[0]->proposal_status_id);
        $this->assertStringContainsString('Consentimento RGPD não recebido em 10 dias', $history[0]->description);
    }

    /**
     * Mutants E3 / E4 / E7 / E5. The «process closed» warning goes only to the
     * co-holders who SIGNED and still stand (not withdrawn, not superseded),
     * once per process even when two consents expire on it.
     */
    public function test_only_standing_signers_are_warned_and_only_once(): void
    {
        $proposal = $this->process('RGPD enviado');
        $this->holder($proposal, 'signed@example.invalid', sentDaysAgo: 20, signed: true);
        $this->holder($proposal, 'withdrew@example.invalid', sentDaysAgo: 20, signed: true, rejected: true);
        $this->holder($proposal, 'replaced@example.invalid', sentDaysAgo: 20, signed: true, superseded: true);
        $this->holder($proposal, 'pending@example.invalid', sentDaysAgo: 1);
        $this->holder($proposal, 'late1@example.invalid', sentDaysAgo: 10);
        $this->holder($proposal, 'late2@example.invalid', sentDaysAgo: 10);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame(['signed@example.invalid'], $this->mailedTo(FundingCancelledClientNotification::class));
    }

    /**
     * Mutant E8 (`--proposal` ignored). The DEV reminder simulator expires ONE
     * process; without the filter it would refuse every stale process.
     */
    public function test_the_proposal_option_limits_the_run_to_that_process(): void
    {
        $target = $this->process('RGPD enviado');
        $this->holder($target, 'target@example.invalid', sentDaysAgo: 10);
        $other = $this->process('RGPD enviado');
        $this->holder($other, 'other@example.invalid', sentDaysAgo: 10);

        Artisan::call('rgpd:check-expired', ['--proposal' => $target->id]);

        $this->assertSame('Recusado RGPD', $target->fresh()->stage);
        $this->assertSame('RGPD enviado', $other->fresh()->stage);
    }

    // -- helpers ------------------------------------------------------------

    /** @return list<string> the mail addresses an on-demand notification of $class went to */
    private function mailedTo(string $class): array
    {
        $addresses = [];
        Notification::sent(new AnonymousNotifiable(), $class, function ($notification, $channels, $notifiable) use (&$addresses) {
            $route = $notifiable->routes['mail'] ?? null;
            $addresses[] = is_array($route) ? (string) array_key_first($route) : (string) $route;

            return true;
        });

        return $addresses;
    }

    private function enableType(string $key): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => $key],
            ['name' => $key, 'description' => 'teste', 'category' => 'financing', 'is_active' => true]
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

    private function proposalStatus(string $slug): ProposalStatus
    {
        $status = ProposalStatus::where('slug', $slug)->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => $slug, 'name' => $slug, 'business_sector_id' => 2])->save();
        }

        return $status;
    }

    private function process(string $stage): Proposal
    {
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $this->proposalStatus('funding-pending-validation')->id,
            'creator_id'         => $this->consultant->id,
            'stage'              => $stage,
            'priority'           => 'media',
        ]);
        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 150000,
        ]);

        return $proposal->fresh();
    }

    /** A titular from the start (added_at null) with one consent. */
    private function holder(Proposal $proposal, string $email, int $sentDaysAgo, bool $signed = false, bool $rejected = false, bool $superseded = false): AccountHolder
    {
        $details = FundingProposal::where('proposal_id', $proposal->id)->firstOrFail();
        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular ' . $email,
            'email'               => $email,
            'phone_number'        => '912345678',
            'birth_date'          => '1990-01-01',
            'first_holder'        => ! $details->accountHolders()->exists(),
        ])->save();

        $this->consent($proposal, $holder, $email, $sentDaysAgo, $signed, $rejected, $superseded);

        return $holder;
    }

    private function consent(Proposal $proposal, AccountHolder $holder, string $email, int $sentDaysAgo, bool $signed = false, bool $rejected = false, bool $superseded = false): ProposalRgpdConsent
    {
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $email,
            'client_name'       => 'Titular ' . $email,
            'token'             => 'rgpd' . uniqid('', true),
            'consultant_id'     => $this->consultant->id,
            'sent_at'           => now()->subDays($sentDaysAgo),
            'signed_at'         => $signed ? now()->subDays($sentDaysAgo - 1) : null,
            'rejected_at'       => $rejected ? now()->subDays(2) : null,
            'superseded_at'     => $superseded ? now()->subDays(2) : null,
        ])->save();

        return $consent;
    }
}
