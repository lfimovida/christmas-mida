<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Granular marketing consent for the credit-process RGPD flow (LF-225 follow-on).
 *
 * The RGPD "prova de consentimento" used to print a fabricated
 * "Comunicações de Marketing: Não Autorizado" the client was never asked.
 * André's decision: actually ASK, store the real answer, and print it.
 *
 * The contract these tests pin:
 *   - marketing checked    → stored true  → showDetail proof carries true
 *   - marketing unchecked  → stored false → showDetail proof carries false
 *   - a stray "on" (plain HTML checkbox) never 422s the mandatory form
 *   - the mandatory intermediação consent succeeds regardless of the box
 *   - a pre-feature consent → null → showDetail proof carries null
 *
 * The §3 label mapping (true→"Autorizado" / false→"Não Autorizado" /
 * null→"Não recolhido") lives in Detail.jsx and is deliberately NOT re-asserted
 * here in PHP — mirroring the JSX in a match() would only test the mirror. What
 * matters server-side, and what is asserted below, is that showDetail's $proof
 * actually carries the real marketing_consent value the JSX renders from.
 */
class RgpdMarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function fundingStatus(): ProposalStatus
    {
        // ProposalStatus guards slug/name → forceFill (mirror of the pattern
        // in FundingStageChangedGatingTest / OtherDocumentsAvailabilityTest).
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    private function makeProposal(): Proposal
    {
        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $this->fundingStatus()->id,
            'creator_id'         => $this->creditManager->id,
            // Neutral stage: not 'Novo'/'RGPD enviado' so accept() skips the
            // funnel-advance + docs-dispatch branch and we isolate the
            // marketing-consent behaviour under test.
            'stage'              => 'Em análise',
            'priority'           => 'media',
        ]);
    }

    /** A proposal that carries a FundingProposal + one first holder. */
    private function makeProcessWithHolder(): array
    {
        $proposal = $this->makeProposal();

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $proposal->loadProposalDetails();

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id'    => $proposal->proposalDetails->id,
            'name'                   => 'João Silva',
            'email'                  => 'joao@teste.pt',
            'phone_number'           => '912345678',
            'first_holder'           => true,
            'identity_document_type' => 'cc',
        ])->save();

        return [$proposal->fresh(), $holder->fresh()];
    }

    /** A signed consent tied to a holder, with an explicit marketing answer. */
    private function makeSignedConsent(Proposal $proposal, AccountHolder $holder, ?bool $marketing): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create([
            'proposal_id'          => $proposal->id,
            'account_holder_id'    => $holder->id,
            'client_email'         => $holder->email,
            'client_name'          => $holder->name,
            'client_nif'           => '123456789',
            'client_phone'         => $holder->phone_number,
            'sent_at'              => now()->subDay(),
            'signed_at'            => now(),
            'signed_ip'            => '203.0.113.9',
            'marketing_consent'    => $marketing,
            'marketing_consent_at' => $marketing === null ? null : now(),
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
            // Mandatory acceptance of the CGU + Política de Privacidade and of
            // the sharing with the partner banks (XD «Fluxo 1 — RGPD SEGUIMENTO»).
            // Server-enforced, so every signing payload carries it.
            'terms_accepted' => 'on',
        ], $overrides);
    }

    /** The $proof array showDetail builds for a given holder (or null). */
    private function proofForHolder(Proposal $proposal, AccountHolder $holder): ?array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        // rgpdConsentsByHolder is nested under the 'proposal' prop ($proposalData).
        $consents = $response->viewData('page')['props']['proposal']['rgpdConsentsByHolder'] ?? [];
        foreach ($consents as $row) {
            if (($row['account_holder_id'] ?? null) === $holder->id) {
                return $row['proof'];
            }
        }

        return null;
    }

    // ——— Storage: the accept flow records the real answer ———

    public function test_marketing_checked_is_stored_true(): void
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
    }

    public function test_marketing_unchecked_is_stored_false(): void
    {
        $consent = $this->makePendingConsent();

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => false])
        )->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $consent->refresh();

        $this->assertNotNull($consent->signed_at);
        $this->assertFalse($consent->marketing_consent);
        $this->assertNotNull($consent->marketing_consent_at);
    }

    public function test_a_stray_on_value_never_blocks_the_mandatory_form(): void
    {
        // A plain HTML checkbox submits the literal "on". marketing_consent is
        // read via $request->boolean() outside the strict validator, so "on"
        // coerces to true and can never 422 the (mandatory) intermediação form.
        $consent = $this->makePendingConsent();

        $this->post(
            route('public.rgpd.accept', ['token' => $consent->token]),
            $this->signPayload(['marketing_consent' => 'on'])
        )->assertRedirect(route('public.rgpd.show', ['token' => $consent->token]));

        $consent->refresh();

        $this->assertNotNull($consent->signed_at);
        $this->assertTrue($consent->marketing_consent);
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

    // ——— showDetail proof: the value the gestor's §3 table actually renders ———

    public function test_showdetail_proof_carries_marketing_true_when_authorized(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->makeSignedConsent($proposal, $holder, true);

        $proof = $this->proofForHolder($proposal, $holder);

        $this->assertNotNull($proof, 'A prova de um consentimento assinado não pode ser nula.');
        $this->assertArrayHasKey('marketing_consent', $proof);
        $this->assertTrue($proof['marketing_consent']);
    }

    public function test_showdetail_proof_carries_marketing_false_when_declined(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->makeSignedConsent($proposal, $holder, false);

        $proof = $this->proofForHolder($proposal, $holder);

        $this->assertNotNull($proof);
        $this->assertArrayHasKey('marketing_consent', $proof);
        $this->assertFalse($proof['marketing_consent']);
    }

    public function test_showdetail_proof_carries_null_for_a_pre_feature_consent(): void
    {
        // A consent signed before this feature: signed_at set, marketing_consent
        // never populated → null. showDetail must surface null (the JSX renders
        // "Não recolhido") and never a fabricated value.
        [$proposal, $holder] = $this->makeProcessWithHolder();
        $this->makeSignedConsent($proposal, $holder, null);

        $proof = $this->proofForHolder($proposal, $holder);

        $this->assertNotNull($proof);
        $this->assertArrayHasKey('marketing_consent', $proof);
        $this->assertNull($proof['marketing_consent']);
    }
}
