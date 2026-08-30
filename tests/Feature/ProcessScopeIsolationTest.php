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

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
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
     * The bulk-download endpoint is the reachable face of
     * canViewProposalDocuments. A Gestora de Crédito must not be able to ZIP
     * another team's client documentation.
     */
    public function test_out_of_scope_gc_cannot_download_another_teams_documents(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($otherGc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids={$document->id}")
            ->assertStatus(403);
    }

    /** The same request, from the GC the process is actually assigned to. */
    public function test_in_scope_gc_can_download_her_own_processs_documents(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($ownerGc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids={$document->id}")
            ->assertStatus(200);
    }

    // ---- canEditProposal('upload_document' / 'delete_document') (:266) ----

    public function test_out_of_scope_gc_cannot_upload_a_document_to_another_teams_process(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);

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
        $ownerGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);

        $this->actingAs($ownerGc)->post(
            route('process.upload-document', ['proposalId' => $proposal->id]),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        )->assertStatus(200); // non-Inertia POST returns JSON

        $this->assertDatabaseHas('documents', ['proposal_id' => $proposal->id]);
    }

    public function test_out_of_scope_gc_cannot_delete_another_teams_document(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);
        $document = $this->makeDocument($proposal);

        $this->actingAs($otherGc)
            ->delete(route('process.delete-document', ['documentId' => $document->id]))
            ->assertStatus(403);

        // The client's document is still there — the whole point.
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }

    public function test_in_scope_gc_can_delete_a_document_on_her_own_process(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);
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
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);

        $this->actingAs($otherGc)
            ->post(route('process.docs.finalize', ['proposalId' => $proposal->id]))
            ->assertStatus(403);
    }

    public function test_out_of_scope_gc_cannot_approve_selected_documents(): void
    {
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);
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
        $ownerGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $ownerGc);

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

        $gc = $this->makeUser('CreditTeamManager');
        $mine = $this->makeCreditProposal($this->makeUser('Consultant'), $gc);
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

        $cm = $this->makeUser('CreditManager');
        $mine = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));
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
