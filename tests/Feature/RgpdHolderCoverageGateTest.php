<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100147 — the RGPD gate counts TITULARES, not consent rows.
 *
 * The unit the gate is supposed to protect is the titular: no process may move
 * on until every titular has signed. Walking proposal_rgpd_consents instead
 * made a titular with no row at all invisible — nothing represented him, so
 * nothing could report him as pending. Combined with the kanban move to
 * «RGPD enviado», which used to create a consent for the 1.º titular only,
 * a two-titular process could sit with one row, satisfy the gate, and reach
 * «Escriturado» with the 2.º titular never contacted.
 *
 * Both halves are exercised here, and both through the HTTP layer: a gate that
 * demands everyone plus a dispatcher that invites one would deadlock every
 * two-titular process, so they are one change and one set of tests.
 */
class RgpdHolderCoverageGateTest extends TestCase
{
    use RefreshDatabase;

    /** Depois do corte: regime por titular, uma linha por titular. */
    private const POST_CUTOFF = '2026-07-01 10:00:00';

    /** Antes do corte: regime de consentimento único, uma linha por processo. */
    private const PRE_CUTOFF = '2026-05-10 10:00:00';

    private User $creditManager;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Notification::fake();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');
    }

    private function proposalStatus(string $slug = 'funding-pending-validation'): ProposalStatus
    {
        $status = ProposalStatus::where('slug', $slug)->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => $slug,
                'name'               => $slug,
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /**
     * A credit process with `$holderNames` titulares (the first one flagged as
     * 1.º titular), sitting at `$stage` and carrying no consent at all.
     */
    private function makeProcess(array $holderNames, string $stage = 'Documentos Aprovados'): Proposal
    {
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $this->proposalStatus()->id,
            'creator_id'         => $this->consultant->id,
            'credit_manager_id'  => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'docs_submitted_at'  => $stage === 'Novo' ? null : now()->subDays(3),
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
                'email'               => 'titular' . ($i + 1) . '@teste.pt',
                'phone_number'        => '91234567' . $i,
                'birth_date'          => '1990-01-01',
                'first_holder'        => $i === 0,
            ])->save();
        }

        return $proposal->fresh();
    }

    private function holder(Proposal $proposal, string $name): AccountHolder
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->where('name', $name)->firstOrFail();
    }

    /**
     * One consent row, written at `$writtenAt` — the timestamp is the whole
     * point of the legacy rule, so it is always explicit here.
     */
    private function consentFor(
        Proposal $proposal,
        AccountHolder $holder,
        string $writtenAt,
        bool $signed = true
    ): ProposalRgpdConsent {
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => $writtenAt,
            'signed_at'         => $signed ? $writtenAt : null,
            'created_at'        => $writtenAt,
            'updated_at'        => $writtenAt,
        ])->save();

        return $consent;
    }

    /** The kanban stage move, as the gestor(a) makes it. */
    private function moveStage(Proposal $proposal, string $stage, array $extra = [])
    {
        return $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), array_merge(['stage' => $stage], $extra));
    }

    // -- The gate ----------------------------------------------------------

    /**
     * The defect itself: one signed row for the 1.º titular used to be read as
     * "nobody is pending", because the 2.º titular had no row to be counted in.
     */
    public function test_a_two_titular_process_with_only_the_first_consent_does_not_pass_the_gate(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF);

        $response = $this->moveStage($proposal, 'Simulação banco');

        $response->assertSessionHasErrors('stage');
        $this->assertStringContainsString(
            'Maria Santos',
            (string) session('errors')->first('stage'),
            'the gate must name the titular who was never asked'
        );
        $this->assertSame('Documentos Aprovados', Proposal::find($proposal->id)->stage);
    }

    /** The same process, once the 2.º titular has signed too, moves normally. */
    public function test_the_process_advances_once_every_titular_has_a_signed_consent(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF);
        $this->consentFor($proposal, $this->holder($proposal, 'Maria Santos'), self::POST_CUTOFF);

        $this->moveStage($proposal, 'Simulação banco')->assertSessionHasNoErrors();

        $this->assertSame('Simulação banco', Proposal::find($proposal->id)->stage);
    }

    // -- The dispatcher ----------------------------------------------------

    /**
     * The other half. A gate that requires every titular with a dispatcher that
     * invites one would leave every two-titular process stuck at «RGPD enviado».
     */
    public function test_moving_a_two_titular_process_to_rgpd_enviado_creates_a_consent_for_both(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');

        $this->moveStage($proposal, 'RGPD enviado')->assertSessionHasNoErrors();

        foreach (['João Silva', 'Maria Santos'] as $name) {
            $holder = $this->holder($proposal, $name);
            $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)
                ->where('account_holder_id', $holder->id)
                ->first();

            $this->assertNotNull($consent, "{$name} ficou sem pedido de RGPD");
            $this->assertNotNull($consent->sent_at, "o pedido de RGPD nunca saiu para {$name}");
        }

        $this->assertSame(
            2,
            ProposalRgpdConsent::where('proposal_id', $proposal->id)->count(),
            'um pedido por titular, nem mais nem menos'
        );
    }

    /**
     * The trap that makes the two halves inseparable: keyed on the newest
     * consent row, "o cliente já aceitou" rejected exactly the resend that
     * would have created the missing 2.º titular's consent.
     */
    public function test_a_signed_first_titular_does_not_block_the_request_to_the_second(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');
        $first = $this->holder($proposal, 'João Silva');
        $firstConsent = $this->consentFor($proposal, $first, self::POST_CUTOFF);

        $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true])
            ->assertSessionHasNoErrors();

        $second = ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $this->holder($proposal, 'Maria Santos')->id)
            ->first();
        $this->assertNotNull($second, 'a 2.ª titular continuou sem pedido');
        $this->assertNotNull($second->sent_at);

        $firstConsent->refresh();
        $this->assertNotNull($firstConsent->signed_at, 'a assinatura do 1.º titular foi perdida');
        $this->assertSame(
            1,
            ProposalRgpdConsent::where('account_holder_id', $first->id)->count(),
            'não se volta a pedir a quem já assinou'
        );
    }

    // -- The refusal guard counts titulares too (LF-100156) -------------------

    /**
     * Titular B refused, titular A signed afterwards: the newest row was A's,
     * so the refusal guard (which read only the newest row) stayed quiet and
     * the send died later on the generic delivery failure. The gestora must be
     * told who refused.
     */
    public function test_a_refusal_followed_by_another_titular_signing_is_named(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');
        $refused = $this->consentFor($proposal, $this->holder($proposal, 'Maria Santos'), self::POST_CUTOFF, signed: false);
        $refused->forceFill(['rejected_at' => self::POST_CUTOFF])->save();
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), '2026-07-02 10:00:00');

        $response = $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true]);

        $response->assertSessionHasErrors('stage');
        $message = (string) session('errors')->first('stage');
        $this->assertStringContainsString('recusado', $message);
        $this->assertStringContainsString('Maria Santos', $message);
        $this->assertStringNotContainsString('Não foi possível enviar', $message);
        $this->assertSame('Novo', Proposal::find($proposal->id)->stage);
    }

    /** A titular who refused on his own keeps blocking, as before. */
    public function test_a_sole_titular_refusal_still_blocks_the_resend(): void
    {
        $proposal = $this->makeProcess(['João Silva'], 'Novo');
        $refused = $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF, signed: false);
        $refused->forceFill(['rejected_at' => self::POST_CUTOFF])->save();

        $response = $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true]);

        $response->assertSessionHasErrors('stage');
        $message = (string) session('errors')->first('stage');
        $this->assertStringContainsString('João Silva', $message);
        $this->assertStringContainsString('Crie uma nova proposta', $message);
    }

    /** A late-added titular (added_at) who refused: remove him, not a new proposal. */
    public function test_a_late_added_titular_refusal_asks_to_remove_that_titular(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF);
        $late = $this->holder($proposal, 'Maria Santos');
        $late->forceFill(['added_at' => '2026-07-02 09:00:00'])->save();
        $this->consentFor($proposal, $late, '2026-07-02 10:00:00', signed: false)
            ->forceFill(['rejected_at' => '2026-07-02 11:00:00'])->save();

        $response = $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true]);

        $response->assertSessionHasErrors('stage');
        $message = (string) session('errors')->first('stage');
        $this->assertStringContainsString('pelo titular Maria Santos', $message);
        $this->assertStringContainsString('Remova esse titular do processo antes de reenviar', $message);
        $this->assertStringNotContainsString('Crie uma nova proposta', $message);
    }

    /**
     * Two refusals — the original titular's and a late-added one's: the
     * original's is the one that blocks for good, so it is the one named, even
     * when the late one is the newer row.
     */
    public function test_with_two_refusals_the_original_titulars_is_named(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF, signed: false)
            ->forceFill(['rejected_at' => self::POST_CUTOFF])->save();
        $late = $this->holder($proposal, 'Maria Santos');
        $late->forceFill(['added_at' => '2026-07-02 09:00:00'])->save();
        $this->consentFor($proposal, $late, '2026-07-02 10:00:00', signed: false)
            ->forceFill(['rejected_at' => '2026-07-02 11:00:00'])->save();

        $response = $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true]);

        $response->assertSessionHasErrors('stage');
        $message = (string) session('errors')->first('stage');
        $this->assertStringContainsString('pelo titular João Silva', $message);
        $this->assertStringContainsString('Crie uma nova proposta', $message);
        $this->assertStringNotContainsString('Maria Santos', $message);
    }

    /** A withdrawn (anonymised) row never reads «pelo titular Removido». */
    public function test_a_withdrawn_refusal_is_worded_neutrally(): void
    {
        // A 2.ª titular ainda sem linha: com todos cobertos, o «já aceitou»
        // de cima responderia primeiro.
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Novo');
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF)
            ->forceFill([
                'rejected_at' => '2026-07-03 10:00:00',
                'client_name' => \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            ])->save();

        $response = $this->moveStage($proposal, 'RGPD enviado', ['confirm_resend_rgpd' => true]);

        $response->assertSessionHasErrors('stage');
        $message = (string) session('errors')->first('stage');
        $this->assertStringContainsString('recusado/expirado por um titular em', $message);
        $this->assertStringNotContainsString('Removido', $message);
    }

    /**
     * LF-100156: the zero-rows helper (#202) and the too-few-rows helper (#254)
     * are one helper now. Its three verdicts, through the public reader.
     */
    public function test_titulares_without_a_consent_row_one_helper_for_zero_and_too_few_rows(): void
    {
        // Zero rows, not exempt: every titular is pending.
        $none = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->assertSame(['João Silva', 'Maria Santos'], $none->pendingRgpdHolderNames());

        // Zero rows and zero titulares: never "clear to proceed".
        $empty = $this->makeProcess([]);
        $this->assertSame(['titular sem consentimento registado'], $empty->pendingRgpdHolderNames());

        // Too few rows under the per-holder regime: the uncovered titular.
        $partial = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->consentFor($partial, $this->holder($partial, 'João Silva'), self::POST_CUTOFF);
        $this->assertSame(['Maria Santos'], $partial->fresh()->pendingRgpdHolderNames());

        // Too few rows, all from the one-consent regime: nobody is missing.
        $legacy = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->consentFor($legacy, $this->holder($legacy, 'João Silva'), self::PRE_CUTOFF);
        $this->assertSame([], $legacy->fresh()->pendingRgpdHolderNames());
    }

    // -- Legacy: processes from before per-holder consent -------------------

    /**
     * Between 06/05/2026 and 22/05/2026 the flow wrote ONE consent per process,
     * for the 1.º titular, and never meant to write more. Such a process has
     * fewer rows than titulares on purpose and must keep moving — the exact
     * regression this rule exists to avoid.
     */
    public function test_a_process_from_before_per_holder_consent_still_advances(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos']);
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::PRE_CUTOFF);

        $this->moveStage($proposal, 'Simulação banco')->assertSessionHasNoErrors();

        $this->assertSame('Simulação banco', Proposal::find($proposal->id)->stage);
    }

    /**
     * The protection is "were ALL the rows written under the old regime", not
     * "is the process old": once any consent is written under the per-holder
     * regime the process is judged by it, and a titular still without a row
     * blocks it.
     */
    public function test_an_old_process_that_got_a_new_consent_is_judged_by_the_new_regime(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos', 'Rui Costa']);
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::PRE_CUTOFF);
        $this->consentFor($proposal, $this->holder($proposal, 'Maria Santos'), self::POST_CUTOFF);

        $response = $this->moveStage($proposal, 'Simulação banco');

        $response->assertSessionHasErrors('stage');
        $this->assertStringContainsString('Rui Costa', (string) session('errors')->first('stage'));
    }

    /**
     * Independence from PR #202, asserted rather than assumed.
     *
     * #202 owns the ZERO-row case (nothing on file at all), decided by
     * proposals.rgpd_consent_flow_exempt. This change owns the TOO-FEW-rows
     * case. Nothing here may touch the zero-row verdict — so a process with no
     * consent must behave identically whichever side of this fix's cutoff it
     * falls on. The assertion is written as "both runs agree", so it holds both
     * before and after #202 lands.
     */
    public function test_a_process_with_no_consent_at_all_is_left_to_the_pr_202_marker(): void
    {
        $withOldCutoff = $this->makeProcess(['João Silva', 'Maria Santos']);
        config(['lf.rgpd_per_holder_consent_live_at' => '2020-01-01 00:00:00']);
        $before = $this->moveStage($withOldCutoff, 'Simulação banco');

        $withFutureCutoff = $this->makeProcess(['João Silva', 'Maria Santos']);
        config(['lf.rgpd_per_holder_consent_live_at' => '2099-01-01 00:00:00']);
        $after = $this->moveStage($withFutureCutoff, 'Simulação banco');

        $this->assertSame(
            $before->getStatusCode(),
            $after->getStatusCode(),
            'a decisão sobre processos sem qualquer consentimento pertence ao PR #202 e não pode depender desta data'
        );
        $this->assertSame(
            Proposal::find($withOldCutoff->id)->stage,
            Proposal::find($withFutureCutoff->id)->stage,
            'a decisão sobre processos sem qualquer consentimento pertence ao PR #202 e não pode depender desta data'
        );
    }

    /**
     * A consent whose account_holder_id is null covers no titular. None exist in
     * practice — every creation path in this table's history writes a real
     * holder id, and the column is nullable only for the FK's nullOnDelete —
     * but the fail-closed reading is the one worth pinning down.
     */
    // -- Row-counting readers brought in line with the gate ------------------

    /**
     * rgpdFullyAccepted() judged only the rows on file, so a broken process
     * (1.º titular signed, 2.º titular with no row at all) read as "accepted by
     * everyone" — and the docs-request resend went out to a client whose upload
     * page the gate keeps shut. "Accepted by all holders" must mean HOLDERS.
     */
    public function test_docs_request_resend_is_refused_while_a_titular_has_no_consent_row(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'Documentos requisitados');
        $proposal->forceFill([
            'docs_request_token'   => bin2hex(random_bytes(32)),
            'docs_request_sent_at' => now()->subDay(),
            'docs_submitted_at'    => null,
        ])->save();
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF);

        $this->assertFalse($proposal->fresh()->rgpdFullyAccepted());

        $this->actingAs($this->creditManager)
            ->from(route('process.detail', ['processId' => $proposal->id]))
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('docs_resend');
    }

    /**
     * The public accept() endpoint used the same row count to decide "everyone
     * signed → dispatch the docs request". On the broken process that meant the
     * 1.º titular's signature advanced the stage, emailed an upload link the
     * public page then refuses, and logged "Todos os titulares aceitaram" —
     * with the 2.º titular never contacted.
     */
    public function test_signing_does_not_dispatch_the_docs_request_while_a_titular_has_no_consent_row(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'RGPD enviado');
        $proposal->forceFill(['docs_submitted_at' => null])->save();
        $consent = $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF, signed: false);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [
            'name'  => 'João Silva',
            'email' => 'titular1@teste.pt',
            'nif'   => '245678913',
            'phone' => '912345670',
            // Aceitação obrigatória das CGU + Política de Privacidade (LF-225).
            'terms_accepted' => 'on',
        ])->assertRedirect();

        $fresh = Proposal::find($proposal->id);
        $this->assertNotNull($consent->fresh()->signed_at, 'a assinatura do 1.º titular tem de ficar registada');
        $this->assertSame('RGPD enviado', $fresh->stage, 'o processo não pode avançar com a 2.ª titular por contactar');
        $this->assertNull($fresh->docs_request_token, 'o pedido de documentos não pode sair');
    }

    /** Control: with every titular carrying a signed row, the dispatch still fires. */
    public function test_signing_still_dispatches_the_docs_request_once_every_titular_signed(): void
    {
        $proposal = $this->makeProcess(['João Silva', 'Maria Santos'], 'RGPD enviado');
        $proposal->forceFill(['docs_submitted_at' => null])->save();
        $this->consentFor($proposal, $this->holder($proposal, 'João Silva'), self::POST_CUTOFF);
        $consent = $this->consentFor($proposal, $this->holder($proposal, 'Maria Santos'), self::POST_CUTOFF, signed: false);

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [
            'name'  => 'Maria Santos',
            'email' => 'titular2@teste.pt',
            'nif'   => '245678913',
            'phone' => '912345671',
            // Aceitação obrigatória das CGU + Política de Privacidade (LF-225).
            'terms_accepted' => 'on',
        ])->assertRedirect();

        $fresh = Proposal::find($proposal->id);
        $this->assertSame('Documentos requisitados', $fresh->stage, 'com todos assinados o funil avança como sempre');
        $this->assertNotNull($fresh->docs_request_token);
    }

    public function test_a_consent_without_a_titular_covers_nobody(): void
    {
        $proposal = $this->makeProcess(['João Silva']);
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => null,
            'client_email'      => 'orfao@teste.pt',
            'client_name'       => 'Órfão',
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => self::POST_CUTOFF,
            'signed_at'         => self::POST_CUTOFF,
            'created_at'        => self::POST_CUTOFF,
            'updated_at'        => self::POST_CUTOFF,
        ])->save();

        $this->assertContains('João Silva', $proposal->fresh()->pendingRgpdHolderNames());
    }
}
