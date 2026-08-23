<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Granular marketing consent for the credit-process RGPD flow (LF-225 follow-on).
 *
 * The RGPD "prova de consentimento" used to print a fabricated
 * "Comunicações de Marketing: Não Autorizado" the client was never asked.
 * André's decision: actually ASK, store the real answer, and print it.
 *
 * These tests fix the contract:
 *   - marketing checked   → stored true  → proof reads "Autorizado"
 *   - marketing unchecked  → stored false → proof reads "Não Autorizado"
 *   - the mandatory intermediação consent succeeds regardless of the box
 *   - a pre-feature consent → null → proof reads "Não recolhido"
 */
class RgpdMarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    private function makeProposal(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        // ProposalStatus guards slug/name → forceFill (mirror of the pattern
        // in FundingStageChangedGatingTest).
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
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
            // Neutral stage: not 'Novo'/'RGPD enviado' so accept() skips the
            // funnel-advance + docs-dispatch branch and we isolate the
            // marketing-consent behaviour under test.
            'stage'              => 'Em análise',
            'priority'           => 'media',
        ]);
    }

    private function makePendingConsent(): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create([
            'proposal_id'  => $this->makeProposal()->id,
            'client_email' => 'cliente@example.com',
            'client_name'  => 'Cliente Teste',
            'sent_at'      => now(),
        ]);
    }

    private function signPayload(array $overrides = []): array
    {
        return array_merge([
            'name'  => 'Cliente Teste',
            'email' => 'cliente@example.com',
            'nif'   => '123456789',
            'phone' => '912345678',
        ], $overrides);
    }

    public function test_marketing_checked_is_stored_true_and_proof_reads_autorizado(): void
    {
        $consent = $this->makePendingConsent();

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => true])
        )->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $consent->refresh();

        // Mandatory intermediação consent still succeeded.
        $this->assertNotNull($consent->signed_at);
        // Real marketing answer recorded as an Art. 7 fact.
        $this->assertTrue($consent->marketing_consent);
        $this->assertNotNull($consent->marketing_consent_at);

        // Proof payload reads the stored value → §3 prints "Autorizado".
        $this->assertSame('Autorizado', $this->proofLabel($consent->marketing_consent));
    }

    public function test_marketing_unchecked_is_stored_false_and_proof_reads_nao_autorizado(): void
    {
        $consent = $this->makePendingConsent();

        // Checkbox left unchecked → Inertia omits it / sends false.
        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => false])
        )->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $consent->refresh();

        $this->assertNotNull($consent->signed_at);
        $this->assertFalse($consent->marketing_consent);
        $this->assertNotNull($consent->marketing_consent_at);

        $this->assertSame('Não Autorizado', $this->proofLabel($consent->marketing_consent));
    }

    public function test_mandatory_consent_succeeds_when_marketing_box_absent(): void
    {
        $consent = $this->makePendingConsent();

        // Field entirely absent from the request (belt-and-braces: the box is
        // optional and never gates "Autorizar e avançar").
        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload()
        )->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $consent->refresh();

        // Mandatory consent recorded...
        $this->assertNotNull($consent->signed_at);
        // ...and the missing box coerces to explicit false ("asked, declined").
        $this->assertFalse($consent->marketing_consent);
    }

    public function test_pre_feature_consent_reads_nao_recolhido(): void
    {
        // A consent signed before this feature: signed_at set, marketing_consent
        // never populated → null. Must NOT surface a fabricated value.
        $consent = ProposalRgpdConsent::create([
            'proposal_id'  => $this->makeProposal()->id,
            'client_email' => 'antigo@example.com',
            'client_name'  => 'Cliente Antigo',
            'sent_at'      => now()->subDays(30),
            'signed_at'    => now()->subDays(29),
            'signed_ip'    => '203.0.113.7',
        ]);

        $consent->refresh();

        $this->assertNull($consent->marketing_consent);
        $this->assertSame('Não recolhido', $this->proofLabel($consent->marketing_consent));
    }

    /**
     * Mirror of the §3 proof-modal mapping in Detail.jsx so the label logic the
     * gestor sees is asserted here in one place.
     */
    private function proofLabel(?bool $value): string
    {
        return match ($value) {
            true    => 'Autorizado',
            false   => 'Não Autorizado',
            default => 'Não recolhido',
        };
    }
}
