<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAForeignTenant;
use Tests\TestCase;

/**
 * The scope half of ProcessManagementController, with a SECOND team in the
 * fixture (LF-100150).
 *
 * Four guards on this controller could be deleted on main without a single
 * test turning red:
 *
 *   canViewProposalDocuments()  :1448  — `&& proposalAssignedToGc(...)`
 *                                        (external users only — see the note
 *                                        at the bottom of this docblock)
 *   canEditProposal('upload_document' / 'delete_document')  :266
 *   canManageDocsValidation()   :660
 *   getFilteredProposalsQuery() :177   — the CreditTeamManager branch
 *
 * They survived for one reason: nothing in the suite ever put a
 * CreditTeamManager in front of ANOTHER team's process. The only cross-process
 * download test used a Consultant, who is refused by a different branch
 * entirely, and no test requested route('processes') at all — the whole process
 * list was unscoped by omission.
 *
 * Shape copied from SimulationMapFineAccessTest: $ownerGc / $otherGc, assert
 * 403, and a matching in-scope case so "deny everything" cannot pass instead.
 *
 * ---------------------------------------------------------------------------
 * READ THIS BEFORE QUOTING ANY OF THE DOWNLOAD TESTS BELOW.
 *
 * Document DOWNLOAD is NOT scoped today. An internal Gestora de Crédito CAN
 * ZIP another team's client documentation. Verified against unmutated code on
 * this branch:
 *
 *   is_interno = true   ->  download 200   delete 403  upload 403  finalize 403
 *   is_interno = false  ->  download 403   delete 403  upload 403  finalize 403
 *
 * The cause is the last line of canViewProposalDocuments() (:1462),
 * `return (bool) $user->is_interno;` — a yes/no about the USER, with no
 * relation to the PROCESS being requested. It is reached whenever the
 * `&& proposalAssignedToGc(...)` conjunct at :1448 does NOT match, so that
 * conjunct only ever changes the answer for an EXTERNAL CreditTeamManager.
 * In production GCs are internal, so in production the conjunct is dead code
 * and the fallback decides.
 *
 * This matters for how the two download tests must be read:
 *
 *   - test_out_of_scope_external_gc_cannot_download_another_teams_documents()
 *     pins is_interno=false ON PURPOSE. It is a genuine mutation test for the
 *     :1448 conjunct — the external user is the only configuration in which
 *     that conjunct is observable at all — but it is NOT evidence that a real
 *     GC is refused. An earlier revision of this file made exactly that claim,
 *     by name, while only ever exercising external users (User::factory()
 *     leaves is_interno at its column default of false), which read as a
 *     guarantee the application does not provide.
 *
 *   - test_internal_gc_downloading_another_teams_documents_is_an_open_hole()
 *     is the production shape, and it is the honest one. It is marked
 *     INCOMPLETE for as long as the hole is open, and starts passing on its
 *     own the day the hole is closed.
 *
 * The fix belongs to PR #202 (claude/pkg-o-security), which turns that line
 * into `return (bool) $user->is_interno
 *          && $this->getFilteredProposalsQuery()->whereKey($proposal->id)->exists();`
 * That is an application-behaviour change with consequences for other internal
 * roles (TeamDirector, Coordinator, NationalCoordinator), so it is deliberately
 * NOT made here: this file is tests-only.
 * ---------------------------------------------------------------------------
 */
class ProcessScopeIsolationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsAForeignTenant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        // Client documents live on the private disk (LF-100089). Faked once
        // here so no test writes real bytes into storage/app.
        Storage::fake('private');
    }

    /**
     * $isInterno is REQUIRED on purpose. User::factory() leaves is_interno at
     * the column default (false, see 2025_12_12_160010), i.e. "rede comercial",
     * and several branches of canViewProposalDocuments()/canEditProposal() turn
     * on exactly that flag. A test that takes the default silently picks the
     * external world; every caller below therefore has to say which world it
     * means, and staff roles (GC, Super Gestora, CEO) mean true.
     */
    private function makeUser(string $role, bool $isInterno): User
    {
        $user = User::factory()->create(['is_interno' => $isInterno]);
        $user->assignRole($role);

        return $user;
    }

    /** A Gestora de Crédito as she exists in production: internal staff. */
    private function makeInternalGc(): User
    {
        return $this->makeUser('CreditTeamManager', true);
    }

    /** A Consultant — rede comercial, external by definition. */
    private function makeConsultant(): User
    {
        return $this->makeUser('Consultant', false);
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->first();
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
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Documentos em validação',
            'priority'           => 'media',
        ]);
    }

    private function makeDocument(Proposal $proposal): Document
    {
        $req = FundingRequiredDocument::query()->first();

        $path = 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 teste');

        return Document::create([
            'proposal_id'                  => $proposal->id,
            'funding_required_document_id' => $req?->id,
            'name'                         => 'recibo.pdf',
            'path'                         => $path,
            'size'                         => 14,
            'submitted_at'                 => now(),
        ]);
    }

    // ---- canViewProposalDocuments (:1448) --------------------------------

    /**
     * NOT a guarantee that a real Gestora de Crédito is refused — see the note
     * in the class docblock. This is the EXTERNAL case, and it is pinned
     * external (is_interno=false) deliberately.
     *
     * What it buys: the `&& proposalAssignedToGc(...)` conjunct at :1448 is
     * only observable on an external CreditTeamManager, because an internal one
     * is waved through by the `return (bool) $user->is_interno` fallback at
     * :1462 whether the conjunct matches or not. So this pair (out-of-scope 403
     * / in-scope 200, both external) is what kills the mutation that deletes
     * the conjunct. It says nothing about production, where GCs are internal;
     * that case is
     * test_internal_gc_downloading_another_teams_documents_is_an_open_hole().
     */
    public function test_out_of_scope_external_gc_cannot_download_another_teams_documents(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager', false);
        $otherGc = $this->makeUser('CreditTeamManager', false);

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($otherGc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids={$document->id}")
            ->assertStatus(403);
    }

    /**
     * The same request, from the external GC the process IS assigned to. Stops
     * the test above from passing on a "deny every external user" rule: the
     * only difference between the two is the assignment, so the 200 here can
     * only come from the :1448 conjunct matching.
     */
    public function test_in_scope_external_gc_can_download_her_own_processs_documents(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager', false);

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($ownerGc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids={$document->id}")
            ->assertStatus(200);
    }

    /**
     * THE PRODUCTION SHAPE, AND AN OPEN SECURITY HOLE.
     *
     * A Gestora de Crédito is internal staff (is_interno = true). In that
     * configuration she can download the complete client dossier — cartão de
     * cidadão, recibos de vencimento, extratos bancários — of a credit process
     * belonging to ANOTHER team, by changing the id in the URL of
     * GET /processos/{id}/docs/download-selected.
     *
     * Cause: canViewProposalDocuments() (ProcessManagementController) ends at
     * :1462 with `return (bool) $user->is_interno;`. downloadSelectedDocs()
     * loads the proposal with no scope at all
     * (Proposal::where('business_sector_id', 2)->findOrFail($proposalId)), so
     * nothing else narrows it either. The per-process check at :1448 is skipped
     * for exactly the users who have the flag.
     *
     * Fix: PR #202 (claude/pkg-o-security) replaces that line with
     *   return (bool) $user->is_interno
     *       && $this->getFilteredProposalsQuery()->whereKey($proposal->id)->exists();
     * which is the same scope the process LIST and canEditProposal() already
     * use. It is not applied here because this branch (#253) is tests-only and
     * that change tightens access for other internal roles too — a product
     * decision that belongs to #202's review, not to a test PR.
     *
     * This test is written to SELF-HEAL: the moment the hole is closed it stops
     * being incomplete and becomes an ordinary passing regression test. Do not
     * "fix" it by deleting it or by asserting 200 forever.
     */
    public function test_internal_gc_downloading_another_teams_documents_is_an_open_hole(): void
    {
        $ownerGc = $this->makeInternalGc();
        $otherGc = $this->makeInternalGc();

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $status = $this->actingAs($otherGc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids={$document->id}")
            ->getStatusCode();

        if ($status === 403) {
            // The hole is closed (PR #202 or equivalent has landed). From here
            // on this is a plain regression test — leave it exactly as it is.
            $this->assertSame(403, $status);

            return;
        }

        $this->assertSame(
            200,
            $status,
            'Unexpected status from the bulk-download endpoint for an out-of-scope '
            . 'internal GC. This test knows about two answers: 403 (fixed) and 200 '
            . '(the known hole). Anything else means the endpoint moved — re-read '
            . 'canViewProposalDocuments() before touching this test.'
        );

        $this->markTestIncomplete(
            'KNOWN SECURITY HOLE, NOT A FLAKE. An out-of-scope INTERNAL Gestora de '
            . 'Credito downloaded another team\'s client documents and got HTTP 200. '
            . 'Cause: ProcessManagementController::canViewProposalDocuments() ends '
            . 'with `return (bool) $user->is_interno;` (~:1462), so the per-process '
            . 'check `&& proposalAssignedToGc(...)` (~:1448) only ever refuses '
            . 'EXTERNAL users, and downloadSelectedDocs() loads the proposal '
            . 'unscoped. Fix lives in PR #202 (claude/pkg-o-security): '
            . '`return (bool) $user->is_interno && $this->getFilteredProposalsQuery()'
            . '->whereKey($proposal->id)->exists();`. When that merges this test '
            . 'goes green on its own with no edit.'
        );
    }

    // ---- canEditProposal('upload_document' / 'delete_document') (:266) ----

    public function test_out_of_scope_gc_cannot_upload_a_document_to_another_teams_process(): void
    {
        $ownerGc = $this->makeInternalGc();
        $otherGc = $this->makeInternalGc();
        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);

        $this->actingAs($otherGc)->post(
            route('process.upload-document', ['proposalId' => $proposal->id]),
            ['file' => UploadedFile::fake()->create('intruso.pdf', 10, 'application/pdf')]
        )->assertStatus(403);

        $this->assertDatabaseMissing('documents', [
            'proposal_id' => $proposal->id,
            'name'        => 'intruso.pdf',
        ]);
    }

    public function test_in_scope_gc_can_upload_a_document_to_her_own_process(): void
    {
        $ownerGc = $this->makeInternalGc();
        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);

        $this->actingAs($ownerGc)->post(
            route('process.upload-document', ['proposalId' => $proposal->id]),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        )->assertStatus(200); // non-Inertia POST returns JSON

        $this->assertDatabaseHas('documents', ['proposal_id' => $proposal->id]);
    }

    public function test_out_of_scope_gc_cannot_delete_another_teams_document(): void
    {
        $ownerGc = $this->makeInternalGc();
        $otherGc = $this->makeInternalGc();

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($otherGc)
            ->delete(route('process.delete-document', ['documentId' => $document->id]))
            ->assertStatus(403);

        // The client's document is still there — the whole point.
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    public function test_in_scope_gc_can_delete_a_document_on_her_own_process(): void
    {
        $ownerGc = $this->makeInternalGc();

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($ownerGc)
            ->delete(route('process.delete-document', ['documentId' => $document->id]))
            ->assertStatus(200); // non-Inertia DELETE returns JSON

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
    }

    // ---- canManageDocsValidation (:660) ----------------------------------

    /**
     * Closing the validation cycle is the action that EMAILS the client
     * ("documentação aprovada" / "documentação devolvida"). An out-of-scope GC
     * reaching it would write to another team's client on her own initiative.
     */
    public function test_out_of_scope_gc_cannot_finalize_another_teams_docs_validation(): void
    {
        $ownerGc = $this->makeInternalGc();
        $otherGc = $this->makeInternalGc();
        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);

        $this->actingAs($otherGc)
            ->post(route('process.docs.finalize', ['proposalId' => $proposal->id]))
            ->assertStatus(403);
    }

    public function test_out_of_scope_gc_cannot_approve_selected_documents(): void
    {
        $ownerGc = $this->makeInternalGc();
        $otherGc = $this->makeInternalGc();

        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($otherGc)->post(
            route('process.docs.approve-selected', ['proposalId' => $proposal->id]),
            ['document_ids' => [$document->id]]
        )->assertStatus(403);

        $this->assertDatabaseMissing('documents', [
            'id'            => $document->id,
            'review_status' => 'approved',
        ]);
    }

    /**
     * The in-scope GC gets past the gate (whatever the validation summary then
     * decides — the point here is that 403 is not the answer).
     */
    public function test_in_scope_gc_reaches_the_docs_validation_gate(): void
    {
        $ownerGc = $this->makeInternalGc();
        $proposal = $this->makeCreditProposal($this->makeConsultant(), $ownerGc);

        $this->actingAs($ownerGc)
            ->post(route('process.docs.finalize', ['proposalId' => $proposal->id]))
            ->assertStatus(302);
    }

    // ---- getFilteredProposalsQuery, CreditTeamManager branch (:177) ------

    /**
     * No test requested route('processes') at all, so replacing the whole GC
     * branch with `return $baseQuery` — every credit process in the company —
     * changed nothing anywhere.
     *
     * The page's props are all derived from that query, so they are what proves
     * the scoping: the counters, the "issuers" grouping and the credit-manager
     * grouping must all be about HER processes only.
     */
    public function test_the_process_list_shows_a_gc_only_her_own_processes(): void
    {
        $foreign = $this->seedForeignTenant(); // priority alta, "Documentos em validação"

        $gc = $this->makeInternalGc();
        $mine = $this->makeCreditProposal($this->makeConsultant(), $gc);
        // Deliberately a different stage AND a different priority from the
        // foreign process, so every counter on the page can tell them apart.
        $mine->priority = 'baixa';
        $mine->stage = 'Simulação banco';
        $mine->save();

        $this->withoutVite()
            ->actingAs($gc)
            ->get(route('processes'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($foreign) {
                // One process in view, and it is hers: her 'baixa', not the
                // foreign 'alta'.
                $page->where('priorities.baixa', 1)
                     ->where('priorities.alta', 0)
                     ->where('priorities.media', 0);

                // The other team's owner must not appear in either grouping.
                $names = array_column($page->toArray()['props']['issuers'] ?? [], 'name');
                $this->assertNotContains(self::FOREIGN_USER_NAME, $names);

                $gcNames = array_column($page->toArray()['props']['creditManagers'] ?? [], 'name');
                $this->assertNotContains(self::FOREIGN_USER_NAME, $gcNames);

                // Her own stage counts one; the foreign team's stage counts zero.
                $stages = collect($page->toArray()['props']['stages'] ?? []);
                $this->assertSame(
                    1,
                    (int) ($stages->firstWhere('label', 'Simulação banco')['count'] ?? -1)
                );
                $this->assertSame(
                    0,
                    (int) ($stages->firstWhere('label', 'Documentos em validação')['count'] ?? -1),
                    'a process of another team must not be counted on this GC\'s board'
                );

                $this->assertNotNull($foreign['proposal']->id);
            });
    }

    /**
     * The counterpart that stops the previous test from passing on a query that
     * simply returns nothing: the CreditManager (Super Gestora) does see both.
     */
    public function test_the_credit_manager_still_sees_every_process(): void
    {
        $this->seedForeignTenant();

        $cm = $this->makeUser('CreditManager', true);
        $mine = $this->makeCreditProposal($this->makeConsultant(), $this->makeInternalGc());
        $mine->priority = 'baixa';
        $mine->save();

        $this->withoutVite()
            ->actingAs($cm)
            ->get(route('processes'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('priorities.baixa', 1)
                ->where('priorities.alta', 1));
    }
}
