<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\House;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100075 — client and staff documents are off the public disk.
 *
 * Every ad-hoc upload used to land under storage/app/public/, which
 * `storage:link` publishes at /storage/... with no authentication at all, and
 * the absolute URL was persisted in the row and shipped to the frontend. A
 * process document is the client's identity papers, payslips and bank
 * statements; an academy candidate's file adds the certidão de registo criminal
 * and IBAN proof. All of it was readable by anyone holding — or guessing — a
 * URL.
 *
 * What these tests pin down: writes go to the private disk, the old public URL
 * pattern serves nothing, the authenticated routes still serve the bytes to
 * users who may see them and refuse everyone else, the token-free is_public
 * route (an imóvel's brochure) keeps working from the private disk, and the
 * relocation command is idempotent.
 */
class DocumentsPrivateDiskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No production assets are built in the test environment, and an error
        // page renders app.blade.php — without this a genuine 404 surfaces as a
        // Vite-manifest 500.
        $this->withoutVite();

        foreach ([
            'CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator',
            'CreditManager', 'CreditTeamManager', 'Consultant', 'AcademyDirector',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(?User $creator = null, ?User $gc = null): Proposal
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
            'creator_id'         => ($creator ?? $this->makeUser('Consultant'))->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        return $proposal;
    }

    // ---- process documents ------------------------------------------------

    public function test_process_document_upload_lands_on_the_private_disk_only(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal();

        $response = $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.upload-document', $proposal->id),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        );
        $response->assertStatus(200)->assertJson(['success' => true]);

        $document = Document::where('proposal_id', $proposal->id)->firstOrFail();

        Storage::disk('private')->assertExists($document->path);
        Storage::disk('public')->assertMissing($document->path);

        // No absolute /storage URL is persisted any more, and the payload hands
        // the frontend the authenticated route instead.
        $this->assertNull($document->url);
        $response->assertJsonPath('document.url', route('documents.view', $document->id));
        $this->assertStringNotContainsString('/storage/', $response->json('document.url'));
    }

    /**
     * The pre-fix leak: /storage/documents/... served the file to anyone at all.
     */
    public function test_old_public_storage_url_no_longer_serves_a_process_document(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.upload-document', $proposal->id),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        );

        $document = Document::where('proposal_id', $proposal->id)->firstOrFail();

        // Nothing is published under the web-served public root...
        Storage::disk('public')->assertMissing($document->path);
        // ...and the app itself refuses the request when nobody is logged in.
        $this->get('/storage/' . $document->path)->assertNotFound();
    }

    public function test_authorized_user_streams_the_document_with_the_right_content_type(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.upload-document', $proposal->id),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        );
        $document = Document::where('proposal_id', $proposal->id)->firstOrFail();

        $response = $this->actingAs($this->makeUser('CEO'))
            ->get(route('documents.view', $document->id));

        $response->assertStatus(200);
        $this->assertStringContainsString('pdf', strtolower($response->headers->get('Content-Type')));
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    public function test_the_stream_route_requires_authentication(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();
        $document = Document::create([
            'name'        => 'recibo.pdf',
            'path'        => 'documents/recibo.pdf',
            'size'        => 1024,
            'url'         => null,
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('private')->put($document->path, '%PDF-1.4 fake');

        $this->get(route('documents.view', $document->id))->assertRedirect(route('login'));
        $this->get(route('documents.download', $document->id))->assertRedirect(route('login'));
    }

    public function test_a_consultant_outside_the_process_cannot_read_its_documents(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.upload-document', $proposal->id),
            ['file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf')]
        );
        $document = Document::where('proposal_id', $proposal->id)->firstOrFail();

        // A consultant with no relation to the process — the exact case the
        // public URL used to hand the file to.
        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('documents.view', $document->id))
            ->assertStatus(403);

        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('documents.download', $document->id))
            ->assertStatus(403);
    }

    // ---- the document library --------------------------------------------

    public function test_library_upload_lands_private_and_downloads_through_the_authenticated_route(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $admin = $this->makeUser('CEO');

        $this->actingAs($admin)->post(route('documents.store'), [
            'file'      => UploadedFile::fake()->create('politica.pdf', 10, 'application/pdf'),
            'name'      => 'Política Interna',
            'is_public' => false,
        ])->assertRedirect();

        $document = Document::where('name', 'Política Interna')->firstOrFail();

        Storage::disk('private')->assertExists($document->path);
        Storage::disk('public')->assertMissing($document->path);
        $this->assertNull($document->url);

        $this->actingAs($admin)
            ->get(route('documents.download', $document->id))
            ->assertStatus(200);
    }

    /**
     * The client-facing side of this: an imóvel's brochure is flagged is_public
     * and is served without a login. That flag — not the disk — is the
     * authorization, so the page keeps working while its non-public siblings
     * stop being reachable.
     */
    public function test_public_flagged_document_is_still_served_without_a_login(): void
    {
        Storage::fake('private');

        $public = Document::create([
            'name'      => 'Caderneta.pdf',
            'path'      => 'documents/caderneta.pdf',
            'size'      => 1024,
            'url'       => null,
            'is_public' => true,
        ]);
        $private = Document::create([
            'name'      => 'Contrato.pdf',
            'path'      => 'documents/contrato.pdf',
            'size'      => 1024,
            'url'       => null,
            'is_public' => false,
        ]);
        Storage::disk('private')->put($public->path, '%PDF-1.4 publico');
        Storage::disk('private')->put($private->path, '%PDF-1.4 privado');

        $this->get(route('documents.public.view', $public->id))->assertStatus(200);
        $this->get(route('documents.public.download', $public->id))->assertStatus(200);

        // Not flagged public: the same token-free route refuses it.
        $this->get(route('documents.public.view', $private->id))->assertNotFound();
        $this->get(route('documents.public.download', $private->id))->assertNotFound();
    }

    // ---- academy candidates ----------------------------------------------

    public function test_candidate_documents_land_on_the_private_disk(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $candidate = new AcademyCandidate();
        $candidate->forceFill([
            'nome_completo' => 'Ana Teste',
            'email'         => 'ana@teste.pt',
            'contacto'      => '912345678',
        ])->save();

        $this->actingAs($this->makeUser('AcademyDirector'))->post(
            route('academy.candidates.upload-document', $candidate->id),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'document_type' => 'certidao_criminal',
            ]
        );

        $document = Document::where('candidate_id', $candidate->id)->firstOrFail();

        Storage::disk('private')->assertExists($document->path);
        Storage::disk('public')->assertMissing($document->path);
        $this->assertNull($document->url);
        $this->get('/storage/' . $document->path)->assertNotFound();
    }

    // ---- vouchers ---------------------------------------------------------

    public function test_voucher_lands_private_and_only_its_owner_or_an_admin_downloads_it(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $owner = $this->makeUser('Consultant');
        $admin = $this->makeUser('CEO');

        $this->actingAs($admin)->post(route('vouchers.store'), [
            'file'    => UploadedFile::fake()->create('vale.pdf', 10, 'application/pdf'),
            'name'    => 'Vale de Natal',
            'user_id' => $owner->id,
        ])->assertRedirect();

        $voucher = Voucher::where('user_id', $owner->id)->firstOrFail();

        Storage::disk('private')->assertExists($voucher->path);
        Storage::disk('public')->assertMissing($voucher->path);
        $this->assertNull($voucher->url);

        $this->actingAs($owner)->get(route('vouchers.download', $voucher->id))->assertStatus(200);
        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('vouchers.download', $voucher->id))
            ->assertStatus(403);
    }

    // ---- documents:move-to-private ----------------------------------------

    public function test_move_command_relocates_public_files_clears_urls_and_is_idempotent(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        // A row exactly as the old code wrote it: file on the public disk, an
        // absolute /storage URL in the column.
        $document = Document::create([
            'name' => 'recibo.pdf',
            'path' => 'documents/recibo.pdf',
            'size' => 1024,
            'url'  => 'http://localhost/storage/documents/recibo.pdf',
        ]);
        Storage::disk('public')->put($document->path, '%PDF-1.4 conteudo');

        $voucher = Voucher::create([
            'name'    => 'vale.pdf',
            'path'    => 'vouchers/vale.pdf',
            'size'    => 512,
            'url'     => 'http://localhost/storage/vouchers/vale.pdf',
            'user_id' => $this->makeUser('Consultant')->id,
        ]);
        Storage::disk('public')->put($voucher->path, '%PDF-1.4 vale');

        Artisan::call('documents:move-to-private');

        Storage::disk('private')->assertExists($document->path);
        Storage::disk('public')->assertMissing($document->path);
        Storage::disk('private')->assertExists($voucher->path);
        Storage::disk('public')->assertMissing($voucher->path);

        // The bytes survived the move.
        $this->assertSame('%PDF-1.4 conteudo', Storage::disk('private')->get($document->path));

        // The stale absolute URL is gone — it no longer resolves anyway.
        $this->assertNull($document->fresh()->url);
        $this->assertNull($voucher->fresh()->url);

        // Re-running moves nothing and breaks nothing.
        Artisan::call('documents:move-to-private');
        $this->assertStringContainsString('Files moved: 0', Artisan::output());
        Storage::disk('private')->assertExists($document->path);
        $this->assertSame('%PDF-1.4 conteudo', Storage::disk('private')->get($document->path));
    }

    public function test_move_command_dry_run_touches_nothing(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $document = Document::create([
            'name' => 'recibo.pdf',
            'path' => 'documents/recibo.pdf',
            'size' => 1024,
            'url'  => 'http://localhost/storage/documents/recibo.pdf',
        ]);
        Storage::disk('public')->put($document->path, '%PDF-1.4 conteudo');

        Artisan::call('documents:move-to-private', ['--dry-run' => true]);

        Storage::disk('public')->assertExists($document->path);
        Storage::disk('private')->assertMissing($document->path);
        $this->assertNotNull($document->fresh()->url);
    }

    /**
     * Deploy order must not matter: while a file is still public the read path
     * serves it from there, so nothing 404s in the window between the code
     * deploy and the command finishing.
     */
    public function test_a_document_still_on_the_public_disk_is_served_through_the_authenticated_route(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal();
        $document = Document::create([
            'name'        => 'recibo.pdf',
            'path'        => 'documents/legacy.pdf',
            'size'        => 1024,
            'url'         => 'http://localhost/storage/documents/legacy.pdf',
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('public')->put($document->path, '%PDF-1.4 legacy');

        $this->actingAs($this->makeUser('CEO'))
            ->get(route('documents.view', $document->id))
            ->assertStatus(200);
    }

    // ---- deleteFine scope -------------------------------------------------

    /**
     * checkBankManagerAccess() only checks the role, and the delete route
     * carries no process id — so a Gestora de Crédito could delete the FINEs of
     * any process in the system, another team's included.
     */
    public function test_a_gc_cannot_delete_a_fine_of_a_process_that_is_not_hers(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $gc = $this->makeUser('CreditTeamManager');
        $hers = $this->makeCreditProposal(null, $gc);
        $theirs = $this->makeCreditProposal(null, $this->makeUser('CreditTeamManager'));

        $fines = [];
        foreach (['hers' => $hers, 'theirs' => $theirs] as $key => $proposal) {
            $fines[$key] = BankFine::create([
                'proposal_id'   => $proposal->id,
                'bank_name'     => 'Banco Teste',
                'path'          => 'fines/' . $proposal->id . '/fine.pdf',
                'original_name' => 'fine.pdf',
                'size'          => 1024,
            ]);
            Storage::disk('public')->put($fines[$key]->path, '%PDF-1.4 fine');
        }

        $this->actingAs($gc)
            ->delete(route('process.fines.delete', ['fineId' => $fines['theirs']->id]))
            ->assertStatus(403);
        $this->assertDatabaseHas('bank_fines', ['id' => $fines['theirs']->id]);

        // Her own process is unaffected.
        $this->actingAs($gc)
            ->delete(route('process.fines.delete', ['fineId' => $fines['hers']->id]))
            ->assertRedirect();
        $this->assertDatabaseMissing('bank_fines', ['id' => $fines['hers']->id]);
        Storage::disk('public')->assertMissing($fines['hers']->path);
    }

    public function test_a_credit_manager_can_still_delete_any_fine(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal(null, $this->makeUser('CreditTeamManager'));
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/fine.pdf',
            'original_name' => 'fine.pdf',
            'size'          => 1024,
        ]);
        Storage::disk('private')->put($fine->path, '%PDF-1.4 fine');

        $this->actingAs($this->makeUser('CreditManager'))
            ->delete(route('process.fines.delete', ['fineId' => $fine->id]))
            ->assertRedirect();

        $this->assertDatabaseMissing('bank_fines', ['id' => $fine->id]);
        Storage::disk('private')->assertMissing($fine->path);
    }
}
