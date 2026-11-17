<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100849 (mutant C4) — Proposal::rgpdFullyAccepted() is the gate for two
 * things that must not happen without every titular's live consent: the AI
 * triage of a process's emails (EmailTriage::consentAllowsAi, the rule «IA só
 * depois do consentimento assinado», André 28/10) and the documents request.
 *
 * A titular who SIGNED and then WITHDREW keeps `signed_at` and gains
 * `rejected_at`. Only the `rejected_at` half of the loop catches that:
 * pendingRgpdHolderNames() looks at `signed_at` alone. Dropping it left the
 * whole suite green (mutant audit on main a824dfb6b), so a withdrawn titular
 * read as «accepted» would go unnoticed.
 */
class RgpdFullyAcceptedWithdrawnHolderTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNED_AT = '2026-07-01 10:00:00';

    private function process(array $holderNames): Proposal
    {
        Role::findOrCreate('Consultant', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $consultant->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
            'docs_submitted_at'  => now()->subDays(3),
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 150000,
        ]);
        foreach (array_values($holderNames) as $i => $name) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $name,
                'email'               => 'titular'.($i + 1).'@teste.pt',
                'phone_number'        => '91234567'.$i,
                'birth_date'          => '1990-01-01',
                'first_holder'        => $i === 0,
            ])->save();
        }

        return $proposal->fresh();
    }

    private function signedConsent(Proposal $proposal, string $holderName, ?string $rejectedAt = null): void
    {
        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->where('name', $holderName)->firstOrFail();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => 'rgpd'.uniqid(),
            'sent_at'           => self::SIGNED_AT,
            'signed_at'         => self::SIGNED_AT,
            'rejected_at'       => $rejectedAt,
            'created_at'        => self::SIGNED_AT,
            'updated_at'        => $rejectedAt ?? self::SIGNED_AT,
        ])->save();
    }

    public function test_every_titular_signed_and_none_withdrew_is_fully_accepted(): void
    {
        $proposal = $this->process(['João Silva', 'Maria Santos']);
        $this->signedConsent($proposal, 'João Silva');
        $this->signedConsent($proposal, 'Maria Santos');

        $this->assertTrue($proposal->fresh()->rgpdFullyAccepted());
    }

    public function test_a_titular_who_signed_and_then_withdrew_is_not_accepted(): void
    {
        $proposal = $this->process(['João Silva', 'Maria Santos']);
        $this->signedConsent($proposal, 'João Silva');
        $this->signedConsent($proposal, 'Maria Santos', rejectedAt: '2026-07-05 09:00:00');

        $fresh = $proposal->fresh();
        // The precondition that makes this the only guard: the withdrawn titular
        // is NOT pending (signed_at is set), so the holder count cannot catch it.
        $this->assertSame([], $fresh->pendingRgpdHolderNames());
        $this->assertFalse($fresh->rgpdFullyAccepted(),
            'a titular who withdrew consent must close the AI triage and the documents request (LF-100849 C4)');
    }

    public function test_a_single_titular_who_withdrew_is_not_accepted(): void
    {
        $proposal = $this->process(['João Silva']);
        $this->signedConsent($proposal, 'João Silva', rejectedAt: '2026-07-05 09:00:00');

        $this->assertFalse($proposal->fresh()->rgpdFullyAccepted());
    }

    /**
     * Mutant O1 (t3z, adversarial-2): without the `$consents->isEmpty()` →
     * false check the loop is skipped and the answer falls through to
     * pendingRgpdHolderNames(), which is [] for a legacy (pre-cutoff) process.
     * A legacy process with NO consent at all would then read «fully accepted»
     * and open the AI triage and the documents request.
     */
    public function test_a_legacy_process_with_no_consent_rows_is_not_accepted(): void
    {
        $proposal = $this->process(['João Silva']);
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();

        $fresh = $proposal->fresh();
        // Precondition that makes the isEmpty check the only guard.
        $this->assertTrue($fresh->predatesRgpdConsentFlow());
        $this->assertSame([], $fresh->pendingRgpdHolderNames());
        $this->assertFalse($fresh->rgpdFullyAccepted(),
            'no consent rows must never mean «accepted», legacy or not (LF-100849 O1)');
    }
}
