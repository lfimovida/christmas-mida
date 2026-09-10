<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Outros Documentos" available through the whole documental window (client
 * decision 19/08): both document sections show from "Documentos requisitados"
 * (RGPD accepted) onwards — terminals included — and the staff can file into
 * checklist categories at any point, not only while a validation cycle is open.
 *
 * The guarantees that must hold around it:
 *  - a staff file never enables the client's "Submeter" button on the public
 *    page (client_filled excludes created_by uploads);
 *  - a staff file outside the validation window (before submission / after
 *    approval) is outside_cycle: it never moves category_status/satisfied and
 *    carries a provenance badge instead of a verdict;
 *  - the moment the client submits, a pre-submission staff file joins the
 *    cycle like any other upload;
 *  - a failed upload answers 422 to a JSON request instead of the 302 that
 *    axios used to follow silently (the old false-success).
 */
class OtherDocumentsAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(string $stage = 'Documentos requisitados'): Proposal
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
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
        ]);
        $proposal->forceFill(['docs_request_token' => Str::random(64)])->save();

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        return $proposal->fresh();
    }

    private function makeHolder(Proposal $proposal, string $name = 'João Silva'): AccountHolder
    {
        $proposal->loadProposalDetails();

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id'    => $proposal->proposalDetails->id,
            'name'                   => $name,
            'email'                  => strtolower(explode(' ', $name)[0]) . '@teste.pt',
            'phone_number'           => '912345678',
            'first_holder'           => true,
            'identity_document_type' => 'cc',
        ])->save();

        // Todo o titular real passa pelo fluxo RGPD, e a página pública do
        // cliente fica fechada enquanto algum não tiver assinado. Sem esta linha
        // o fixture era um processo SEM consentimento nenhum — hoje um estado
        // bloqueado, e não a situação que este ficheiro quer exercitar (a janela
        // documental de um processo saudável).
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $holder->fresh();
    }

    /** A CC given at creation (front+back), as DocumentStorageService stores it. */
    private function giveCcAtCreation(Proposal $proposal, AccountHolder $holder): void
    {
        foreach (['front', 'back'] as $side) {
            (new Document())->forceFill([
                'proposal_id'            => $proposal->id,
                'account_holder_id'      => $holder->id,
                'name'                   => "cc-{$side}.pdf",
                'path'                   => 'identity/' . uniqid() . '.pdf',
                'document_type'          => 'cc',
                'identity_document_type' => 'cc',
                'document_side'          => $side,
                'is_sensitive'           => true,
                'encrypted'              => true,
            ])->save();
        }
    }

    /** A slot upload as the app stores it — staff (created_by set) or client. */
    private function makeSlotUpload(
        Proposal $proposal,
        FundingRequiredDocument $req,
        ?AccountHolder $holder,
        ?int $createdBy,
        bool $submitted = true
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder?->id,
            'funding_required_document_id' => $req->id,
            'name'                         => $req->title . '.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/required_documents/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => $submitted ? now() : null,
            'created_by'                   => $createdBy,
        ])->save();

        return $doc->fresh();
    }

    private function nonCcRequirement(): FundingRequiredDocument
    {
        return FundingRequiredDocument::forType('Crédito Pessoal')
            ->where('title', '!=', 'Cartão de Cidadão')
            ->where('is_per_holder', true)
            ->orderBy('order')
            ->firstOrFail();
    }

    private function detailProps(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function checklistRow(array $props, FundingRequiredDocument $req, AccountHolder $holder): ?array
    {
        foreach ($props['proposal']['fundingProposal']['accountHolders'] ?? [] as $h) {
            if (($h['id'] ?? null) !== $holder->id) {
                continue;
            }
            foreach ($h['required_documents'] ?? [] as $row) {
                if (($row['required_document_id'] ?? null) === $req->id) {
                    return $row;
                }
            }
        }

        return null;
    }

    // ——— Visibility window ———

    public function test_the_card_is_hidden_before_rgpd_is_accepted(): void
    {
        foreach (['Novo', 'RGPD enviado', 'RGPD Submetido'] as $stage) {
            $proposal = $this->makeProcess($stage);
            $this->makeHolder($proposal);

            $props = $this->detailProps($proposal);
            $this->assertFalse($props['showOtherDocuments'], "Não devia mostrar em '{$stage}'.");
        }
    }

    public function test_the_card_shows_from_documentos_requisitados_terminals_included(): void
    {
        foreach (['Documentos requisitados', 'Documentos em validação', 'Documentos Aprovados', 'Simulação banco', 'Escriturado', 'Cancelado', 'Descontinuado'] as $stage) {
            $proposal = $this->makeProcess($stage);
            $this->makeHolder($proposal);

            $props = $this->detailProps($proposal);
            $this->assertTrue($props['showOtherDocuments'], "Devia mostrar em '{$stage}'.");
        }
    }

    // ——— Slot uploads through the endpoint ———

    public function test_staff_can_file_into_a_category_before_the_client_submits(): void
    {
        Storage::fake('private');
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $req = $this->nonCcRequirement();

        $response = $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/documents", [
            'file'                         => UploadedFile::fake()->create('recibo.pdf', 100, 'application/pdf'),
            'holder_id'                    => $holder->id,
            'funding_required_document_id' => $req->id,
        ]);

        $response->assertStatus(200);

        $doc = Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $req->id)
            ->first();
        $this->assertNotNull($doc, 'O upload pré-submissão devia ter sido aceite.');
        $this->assertSame($this->creditManager->id, $doc->created_by);
        $this->assertNotNull($doc->submitted_at);

        // And it shows on the client's public page immediately.
        $public = $this->get('/publico/docs/' . $proposal->docs_request_token);
        $public->assertOk();
        $slots = collect($public->viewData('page')['props']['requiredDocuments'])
            ->firstWhere('id', $req->id);
        $uploadedIds = collect($slots['slots'])->flatMap(fn ($s) => collect($s['uploaded'])->pluck('id'))->all();
        $this->assertContains($doc->id, $uploadedIds);
    }

    public function test_staff_can_file_into_a_category_after_approval(): void
    {
        Storage::fake('private');
        $proposal = $this->makeProcess('Documentos Aprovados');
        $holder = $this->makeHolder($proposal);
        $proposal->forceFill(['docs_submitted_at' => now()->subDay(), 'docs_approved_at' => now()->subHour()])->save();
        $req = $this->nonCcRequirement();

        $response = $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/documents", [
            'file'                         => UploadedFile::fake()->create('extrato.pdf', 100, 'application/pdf'),
            'holder_id'                    => $holder->id,
            'funding_required_document_id' => $req->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('documents', [
            'proposal_id'                  => $proposal->id,
            'funding_required_document_id' => $req->id,
            'created_by'                   => $this->creditManager->id,
        ]);
    }

    public function test_an_invalid_upload_answers_422_to_a_json_request(): void
    {
        $proposal = $this->makeProcess();
        $this->makeHolder($proposal);

        // No file at all — must surface as a 422 the axios catch can read, not
        // as a 302 redirect that reads as success (the old §13.7 bug).
        $response = $this->actingAs($this->creditManager)
            ->postJson("/processos/{$proposal->id}/documents", [
                'funding_required_document_id' => $this->nonCcRequirement()->id,
            ]);

        $response->assertStatus(422);
    }

    // ——— outside_cycle: badge instead of verdict, no effect on the counter ———

    public function test_a_pre_submission_staff_file_stays_outside_the_cycle(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $req = $this->nonCcRequirement();
        $doc = $this->makeSlotUpload($proposal, $req, $holder, $this->creditManager->id);

        $row = $this->checklistRow($this->detailProps($proposal), $req, $holder);

        $file = collect($row['files'])->firstWhere('id', $doc->id);
        $this->assertTrue($file['outside_cycle']);
        $this->assertSame($this->creditManager->name, $file['uploaded_by']);
        // A staff upload is implicitly validated (the client emailed it to the
        // GC), so it satisfies the category as approved — never "por validar".
        $this->assertTrue($row['satisfied']);
        $this->assertSame('approved', $row['category_status']);
    }

    public function test_a_post_approval_staff_file_stays_outside_the_cycle(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $holder = $this->makeHolder($proposal);
        $req = $this->nonCcRequirement();

        // A client file validated inside the closed cycle…
        $approved = $this->makeSlotUpload($proposal, $req, $holder, null);
        $approved->forceFill(['review_status' => 'approved', 'reviewed_at' => now()->subHour()])->save();
        $proposal->forceFill(['docs_submitted_at' => now()->subDay(), 'docs_approved_at' => now()->subHour()])->save();

        // …and a staff file added after the approval.
        $late = $this->makeSlotUpload($proposal->fresh(), $req, $holder, $this->creditManager->id);

        $row = $this->checklistRow($this->detailProps($proposal->fresh()), $req, $holder);

        $lateFile = collect($row['files'])->firstWhere('id', $late->id);
        $approvedFile = collect($row['files'])->firstWhere('id', $approved->id);
        $this->assertTrue($lateFile['outside_cycle']);
        $this->assertFalse((bool) ($approvedFile['outside_cycle'] ?? false));
        $this->assertSame('approved', $row['category_status'], 'Um ficheiro pós-aprovação não pode reabrir a categoria.');
        $this->assertTrue($row['satisfied']);
    }

    public function test_a_staff_file_never_enters_the_cycle_even_with_it_open(): void
    {
        // Client decision 19/08: whatever the GC files was emailed to her by the
        // client — implicitly validated. It must never read "por validar", never
        // need a verdict, and never block closing the cycle.
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $req = $this->nonCcRequirement();
        $staffDoc = $this->makeSlotUpload($proposal, $req, $holder, $this->creditManager->id);

        $proposal->forceFill(['docs_submitted_at' => now(), 'stage' => 'Documentos em validação'])->save();

        $row = $this->checklistRow($this->detailProps($proposal->fresh()), $req, $holder);
        $file = collect($row['files'])->firstWhere('id', $staffDoc->id);

        $this->assertTrue((bool) $file['outside_cycle'], 'Um ficheiro da equipa nunca entra na validação.');
        $this->assertSame('approved', $row['category_status']);

        // And the validation summary never counts it — a staff file with no
        // verdict cannot keep the cycle open.
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();
        $summary = $proposal->fundingValidationSummary();
        $this->assertSame(0, $summary['total'], 'O ficheiro da equipa não pode entrar no ciclo de validação.');
        $this->assertSame(0, $summary['pending']);
    }

    // ——— The client's "Submeter" button ———

    public function test_staff_files_alone_do_not_enable_the_client_submit_button(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $req = $this->nonCcRequirement();

        // ccMet via staff-filed CC slot files (front+back), so the only thing
        // between the client and the button is who filled the slots.
        $ccReq = FundingRequiredDocument::forType('Crédito Pessoal')->where('title', 'Cartão de Cidadão')->firstOrFail();
        foreach (['front', 'back'] as $side) {
            $cc = $this->makeSlotUpload($proposal, $ccReq, $holder, $this->creditManager->id);
            $cc->forceFill(['document_side' => $side])->save();
        }
        $this->makeSlotUpload($proposal, $req, $holder, $this->creditManager->id);

        $public = $this->get('/publico/docs/' . $proposal->docs_request_token);
        $public->assertOk();
        $this->assertFalse(
            $public->viewData('page')['props']['canSubmit'],
            'Ficheiros da equipa não podem ativar o botão Submeter do cliente.'
        );
    }

    public function test_a_client_pending_upload_still_enables_the_submit_button(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $this->giveCcAtCreation($proposal, $holder);

        // A client upload not yet published (submitted_at null, no author).
        $this->makeSlotUpload($proposal, $this->nonCcRequirement(), $holder, null, false);

        $public = $this->get('/publico/docs/' . $proposal->docs_request_token);
        $public->assertOk();
        $this->assertTrue($public->viewData('page')['props']['canSubmit']);
    }

    public function test_the_client_cannot_remove_a_staff_uploaded_file(): void
    {
        // A staff file is implicitly validated (client decision 19/08): letting
        // the client hard-delete it from his public page would silently undo
        // the team's work and reopen the slot in the reminders.
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $doc = $this->makeSlotUpload($proposal, $this->nonCcRequirement(), $holder, $this->creditManager->id);

        $response = $this->delete('/publico/docs/' . $proposal->docs_request_token . '/upload', [
            'document_id' => $doc->id,
        ]);

        $response->assertSessionHasErrors('file');
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);

        // And the page tells the client why there is no remove button.
        $public = $this->get('/publico/docs/' . $proposal->docs_request_token);
        $slots = collect($public->viewData('page')['props']['requiredDocuments'])
            ->firstWhere('id', $this->nonCcRequirement()->id);
        $file = collect($slots['slots'])->flatMap(fn ($s) => $s['uploaded'])->firstWhere('id', $doc->id);
        $this->assertTrue($file['staff_upload']);
    }

    public function test_a_returned_process_can_still_resubmit(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal);
        $this->giveCcAtCreation($proposal, $holder);

        // The client's own files survive a devolution with submitted_at set,
        // while docs_submitted_at goes back to null.
        $clientDoc = $this->makeSlotUpload($proposal, $this->nonCcRequirement(), $holder, null);
        $clientDoc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();
        $proposal->forceFill(['docs_last_rejection_at' => now(), 'docs_submitted_at' => null])->save();

        $public = $this->get('/publico/docs/' . $proposal->docs_request_token);
        $public->assertOk();
        $this->assertTrue(
            $public->viewData('page')['props']['canSubmit'],
            'A re-submissão pós-devolução tem de continuar possível.'
        );
    }
}
