<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Two things at once, because they are the same file:
 *
 * 1. "Analisar FINE" does not only analyse — it also registers the PDF as a
 *    submitted FINE (BankFine), so the GC no longer has to upload the same
 *    document twice for it to appear under "FINEs submetidas".
 *
 * 2. LF-100074: that file lives on the PRIVATE disk. It used to land on the
 *    public one, where storage:link exposed it at /storage/fines/{proposal}/…
 *    to anyone at all — a FINE names the client and states their loan amount,
 *    spread and instalment. Reads now go through an authorization check:
 *    process.fines.view for internal users, the tokenized
 *    public.bank-choice.fine for the client.
 */
class FineSubmissionStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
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

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    private function stubExtractionSuccess(): void
    {
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted'    => ['bankName' => 'Banco Teste'],
                'confidence'   => ['bankName' => 0.9],
                'mapped'       => ['name' => 'Banco Teste'],
                'raw_response' => '{}',
            ]);
        });
    }

    /** Someone who may analyse a FINE on any process (canEditProposal 'simulation_map'). */
    private function analyst(): User
    {
        return $this->makeUser('CreditManager');
    }

    // ---- LF-100151: o flag services.fine.enabled ------------------------
    //
    // O interruptor que mantém todo o pipeline de IA da FINE inerte. Estava
    // verificado em 1 de 3 endpoints (process.client-report.ai-draft, em
    // FineReportWriterTest): o teste de mutação de 30/08 removeu o abort(404)
    // de analyzeFine e de submitAnalysedFine e a suite ficou VERDE. São
    // precisamente os dois que recebem um PDF e o publicam ao cliente.

    /**
     * Flag desligado → o upload da FINE nem sequer é aceite: 404, nenhuma
     * FineExtraction criada e nada escrito no disco privado. Se o abort cair,
     * o endpoint devolve 200 e o ficheiro entra no sistema.
     */
    public function test_analyze_fine_is_404_when_feature_flag_off(): void
    {
        config(['services.fine.enabled' => false]);
        Storage::fake('private');
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // multipart (é um upload), mas com Accept: application/json — é assim
        // que o frontend chama este endpoint, e é o ramo do handler que
        // devolve o 404 como JSON em vez de uma página Inertia.
        $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'scenario_index'  => 0,
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ],
            ['Accept' => 'application/json']
        )->assertNotFound();

        // Inerte de verdade: sem extração, sem ficheiro, sem FINE submetida.
        $this->assertSame(0, FineExtraction::where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * Flag desligado → a publicação ao cliente também não passa. Analisamos
     * com o flag LIGADO (a mesma chamada devolve 200 nos outros testes deste
     * ficheiro), desligamos, e o submit tem de dar 404 sem criar BankFine —
     * que é a linha que gera o link de download e o anexo do email ao cliente.
     */
    public function test_submit_analysed_fine_is_404_when_feature_flag_off(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $analyst = $this->analyst();

        $extractionId = $this->actingAs($analyst)->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ]
        )->json('extraction_id');

        // A extração existe e está pronta a submeter: o 404 abaixo só pode vir
        // do flag, não de um firstOrFail sobre uma extração inexistente.
        $this->assertNotNull($extractionId);
        $this->assertSame('completed', FineExtraction::findOrFail($extractionId)->status);

        config(['services.fine.enabled' => false]);

        $this->actingAs($analyst)->postJson(
            route('process.fines.submit-analysed', $proposal->id),
            ['extraction_id' => $extractionId, 'bank_contact_id' => $bank->id, 'bank_name' => 'Banco Teste']
        )->assertNotFound();

        // Nada publicado ao cliente.
        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
    }

    // ---- HIGH-1: analysing PREVIEWS, it does not PUBLISH ------------------

    /**
     * The core of HIGH-1 (#187 review): "Analisar FINE" extracts and previews but
     * creates NO BankFine. Nothing is published to the client until the explicit,
     * confirmed submit step (submitAnalysedFine).
     */
    public function test_analyze_fine_previews_without_creating_a_bank_fine(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $response = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'scenario_index'  => 0,
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ]
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        // Preview only: it returns an extraction_id to submit later, and NO bank_fine.
        $this->assertNotNull($response->json('extraction_id'));
        $this->assertNull($response->json('bank_fine'));

        // Nothing published: no BankFine exists at all.
        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());

        // The extraction is completed and its file sits on the PRIVATE disk only,
        // unreferenced by any BankFine (so no route can stream it yet).
        $extraction = \App\Models\FineExtraction::findOrFail($response->json('extraction_id'));
        $this->assertSame('completed', $extraction->status);
        Storage::disk('private')->assertExists($extraction->stored_path);
        Storage::disk('public')->assertMissing($extraction->stored_path);
    }

    /**
     * The proven exploit: before this fix an anonymous GET on the bank-choice token
     * returned a merely-analysed FINE, 200. With analysing no longer publishing,
     * there is no BankFine, so the client stream route (the exact URL that was
     * exploited) has nothing to serve — anonymous or not.
     */
    public function test_analyse_does_not_expose_the_fine_to_the_client_token(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $proposal->forceFill(['bank_choice_token' => 'tok-' . uniqid()])->save();

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->assertStatus(200)->json('extraction_id');

        // Nothing was published.
        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());

        // The exploited URL — anonymous GET on the token — now 404s for every id an
        // attacker could try (there is simply no BankFine to stream).
        foreach ([$extractionId, 1, 999] as $guess) {
            $this->get(route('public.bank-choice.fine', [
                'token'  => $proposal->bank_choice_token,
                'fineId' => $guess,
            ]))->assertNotFound();
        }
    }

    // ---- HIGH-2: failure persists nothing; retries do not duplicate -------

    public function test_failed_extraction_persists_nothing_and_retries_do_not_duplicate(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andThrow(new \RuntimeException('boom'));
        });

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // Three failed analyses of the same PDF — the action the toast tells the GC
        // to retry. None of them may leave a BankFine or a stray private file.
        for ($i = 0; $i < 3; $i++) {
            $response = $this->actingAs($this->analyst())->post(
                route('process.analyze-fine', $proposal->id),
                ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
            );
            $response->assertStatus(422);
            $response->assertJson(['success' => false]);
            $this->assertNull($response->json('bank_fine'));
        }

        // Zero BankFines (no dup client links / email attachments), and every
        // extraction is marked failed with its file removed.
        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, count(Storage::disk('private')->allFiles('fines/' . $proposal->id)));
        foreach (\App\Models\FineExtraction::where('proposal_id', $proposal->id)->get() as $ex) {
            $this->assertSame('failed', $ex->status);
            $this->assertNull($ex->stored_path);
        }
    }

    // ---- submitAnalysedFine: the explicit SUBMIT half --------------------

    /** Analyse, then confirm → BankFine created on the private disk, bank linkage kept. */
    public function test_submit_analysed_fine_creates_bank_fine_on_private_disk_with_bank_linkage(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ]
        )->json('extraction_id');

        $response = $this->actingAs($this->analyst())->postJson(
            route('process.fines.submit-analysed', $proposal->id),
            ['extraction_id' => $extractionId, 'bank_contact_id' => $bank->id, 'bank_name' => 'Banco Teste']
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('bank_fine.bank_contact_id', $bank->id);

        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame($bank->id, $fine->bank_contact_id);
        $this->assertSame('Banco Teste', $fine->bank_name);
        $this->assertStringStartsWith('fines/' . $proposal->id, $fine->path);

        // LF-100074: on the private disk only, and the URL is the authenticated stream.
        Storage::disk('private')->assertExists($fine->path);
        Storage::disk('public')->assertMissing($fine->path);
        $response->assertJsonPath(
            'bank_fine.url',
            route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id])
        );
        $this->assertStringNotContainsString('/storage/', $response->json('bank_fine.url'));

        // Reuses the analysed file — the BankFine path IS the extraction's stored_path.
        $extraction = \App\Models\FineExtraction::findOrFail($extractionId);
        $this->assertSame($extraction->stored_path, $fine->path);
    }

    public function test_submit_analysed_fine_free_text_bank_without_contact(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Livre']
        )->json('extraction_id');

        $this->actingAs($this->analyst())->postJson(
            route('process.fines.submit-analysed', $proposal->id),
            ['extraction_id' => $extractionId, 'bank_name' => 'Banco Livre']
        )->assertStatus(200);

        $this->assertDatabaseHas('bank_fines', [
            'proposal_id'     => $proposal->id,
            'bank_contact_id' => null,
            'bank_name'       => 'Banco Livre',
        ]);
    }

    /** HIGH-2 dedup: submitting the same analysis twice yields ONE BankFine. */
    public function test_submitting_the_same_analysis_twice_does_not_duplicate(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_contact_id' => $bank->id]
        )->json('extraction_id');

        $payload = ['extraction_id' => $extractionId, 'bank_contact_id' => $bank->id];
        $first = $this->actingAs($this->analyst())->postJson(route('process.fines.submit-analysed', $proposal->id), $payload);
        $second = $this->actingAs($this->analyst())->postJson(route('process.fines.submit-analysed', $proposal->id), $payload);

        $first->assertStatus(200);
        $second->assertStatus(200);
        // Same row returned both times, and the file still exists.
        $this->assertSame($first->json('bank_fine.id'), $second->json('bank_fine.id'));
        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->count());
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);
    }

    /** HIGH-2 dedup: a new FINE for the same bank REPLACES the previous one (file + row). */
    public function test_submitting_a_second_analysis_replaces_the_fine_for_the_same_bank(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $submit = function (array $choice = []) use ($proposal, $bank) {
            $extractionId = $this->actingAs($this->analyst())->post(
                route('process.analyze-fine', $proposal->id),
                ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_contact_id' => $bank->id]
            )->json('extraction_id');
            return $this->actingAs($this->analyst())->postJson(
                route('process.fines.submit-analysed', $proposal->id),
                ['extraction_id' => $extractionId, 'bank_contact_id' => $bank->id] + $choice
            );
        };

        $first = $submit();
        $oldFine = BankFine::findOrFail($first->json('bank_fine.id'));
        $oldPath = $oldFine->path;

        // LF-100380: substituir é uma escolha da GC no diálogo, não automático.
        $second = $submit(['fine_action' => 'replace', 'replace_fine_id' => $oldFine->id]);

        // One row for the bank, and it is the NEW one; the old file is gone.
        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertNotSame($first->json('bank_fine.id'), $second->json('bank_fine.id'));
        Storage::disk('private')->assertMissing($oldPath);
    }

    public function test_cannot_submit_an_extraction_belonging_to_another_proposal(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $a = $this->makeCreditProposal($this->makeUser('Consultant'));
        $b = $this->makeCreditProposal($this->makeUser('Consultant'));

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $a->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->json('extraction_id');

        // Submitting proposal A's extraction under proposal B must not work.
        $this->actingAs($this->analyst())
            ->postJson(route('process.fines.submit-analysed', $b->id), ['extraction_id' => $extractionId])
            ->assertNotFound();
        $this->assertSame(0, BankFine::where('proposal_id', $b->id)->count());
    }

    // ---- MED-3: the Gestora de Crédito can use her own feature -----------

    public function test_gc_can_analyse_and_submit_on_her_own_process(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $gc);

        // Previously canEditProposal('simulation_map') gave the GC a 403 here.
        $extractionId = $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->assertStatus(200)->json('extraction_id');

        $this->actingAs($gc)->postJson(
            route('process.fines.submit-analysed', $proposal->id),
            ['extraction_id' => $extractionId, 'bank_name' => 'Banco Teste']
        )->assertStatus(200);

        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->count());
    }

    // ---- LF-100074: private storage + authenticated streaming -------------

    public function test_upload_fine_stores_on_the_private_disk_only(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertRedirect();

        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);
        Storage::disk('public')->assertMissing($fine->path);
    }

    /**
     * The pre-fix leak: /storage/fines/... served the PDF to anyone. With the
     * file off the public disk there is nothing behind that path any more.
     */
    public function test_old_public_storage_url_no_longer_serves_a_fine(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );

        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        // Nothing is published under the web-served public root...
        Storage::disk('public')->assertMissing($fine->path);
        // ...and the app itself refuses the request when nobody is logged in.
        $this->get('/storage/' . $fine->path)->assertNotFound();
    }

    public function test_internal_stream_route_serves_the_pdf_to_an_authorized_user(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        $response = $this->actingAs($this->makeUser('CEO'))->get(
            route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id])
        );

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    public function test_internal_stream_route_requires_authentication(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // Built directly, NOT through an authenticated upload: actingAs would
        // stay in effect for the rest of the test and the guest case would
        // silently never be exercised.
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/fine.pdf',
            'original_name' => 'fine.pdf',
            'size'          => 1024,
        ]);
        Storage::disk('private')->put($fine->path, '%PDF-1.4 fake');

        $this->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertRedirect(route('login'));
    }

    public function test_gc_can_stream_a_fine_of_her_own_process_but_not_another_teams(): void
    {
        Storage::fake('private');

        $hers = $this->makeCreditProposal($this->makeUser('Consultant'), $gc = $this->makeUser('CreditTeamManager'));
        $theirs = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $uploader = $this->makeUser('CreditManager');
        foreach ([$hers, $theirs] as $proposal) {
            $this->actingAs($uploader)->post(
                route('process.fines.upload', $proposal->id),
                ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
            );
        }

        $mine = BankFine::where('proposal_id', $hers->id)->firstOrFail();
        $other = BankFine::where('proposal_id', $theirs->id)->firstOrFail();

        $this->actingAs($gc)
            ->get(route('process.fines.view', ['id' => $hers->id, 'fineId' => $mine->id]))
            ->assertStatus(200);

        $this->actingAs($gc)
            ->get(route('process.fines.view', ['id' => $theirs->id, 'fineId' => $other->id]))
            ->assertStatus(403);
    }

    public function test_a_fine_cannot_be_streamed_through_another_proposal(): void
    {
        Storage::fake('private');

        $a = $this->makeCreditProposal($this->makeUser('Consultant'));
        $b = $this->makeCreditProposal($this->makeUser('Consultant'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $a->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $a->id)->firstOrFail();

        // The fine belongs to $a — asking for it under $b must not work.
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('process.fines.view', ['id' => $b->id, 'fineId' => $fine->id]))
            ->assertNotFound();
    }

    public function test_consultant_cannot_stream_a_fine(): void
    {
        Storage::fake('private');

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        // Even on their own process: FINEs are the bank managers' section.
        $this->actingAs($consultant)
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertStatus(403);
    }

    public function test_delete_fine_removes_the_private_file(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $manager = $this->makeUser('CreditManager');

        $this->actingAs($manager)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('private')->assertExists($fine->path);

        $this->actingAs($manager)
            ->delete(route('process.fines.delete', ['fineId' => $fine->id]))
            ->assertRedirect();

        Storage::disk('private')->assertMissing($fine->path);
        $this->assertDatabaseMissing('bank_fines', ['id' => $fine->id]);
    }

    /**
     * The client-facing page keeps working: the bank-choice token is the
     * authorization, and the PDF is streamed out of the private disk.
     */
    public function test_public_bank_choice_streams_the_fine_from_the_private_disk(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $proposal->forceFill(['bank_choice_token' => 'tok-' . uniqid()])->save();

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        // LF-100480: só se serve a FINE de um banco que o Mapa oferece.
        $proposal->forceFill(['bank_choice_scenario_index' => 0])->save();
        $fine->forceFill(['bank_name' => 'CGD'])->save();
        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
            'scenario_type' => $fine->scenario_type,
            'bank_name' => $fine->bank_name, 'prestacao' => '350,00€', 'duracao' => '30', 'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);

        $response = $this->get(route('public.bank-choice.fine', [
            'token'  => $proposal->bank_choice_token,
            'fineId' => $fine->id,
        ]));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');

        // A wrong token gets nothing.
        $this->get(route('public.bank-choice.fine', ['token' => 'nope', 'fineId' => $fine->id]))
            ->assertNotFound();
    }

    // ---- fines:move-to-private (the backfill for FINEs already uploaded) --

    public function test_move_command_relocates_existing_public_fines(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // A FINE as it existed before the fix: row + file on the public disk.
        $legacy = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Antigo',
            'path'          => 'fines/' . $proposal->id . '/legacy.pdf',
            'original_name' => 'legacy.pdf',
            'size'          => 1024,
        ]);
        Storage::disk('public')->put($legacy->path, '%PDF-1.4 legacy');

        $this->artisan('fines:move-to-private')->assertExitCode(0);

        Storage::disk('private')->assertExists($legacy->path);
        Storage::disk('public')->assertMissing($legacy->path);
        // The emptied public directory goes too, so the old URL has nothing behind it.
        $this->assertFalse(Storage::disk('public')->exists('fines'));
        // The path is disk-relative, so the row needs no repointing.
        $this->assertSame('fines/' . $proposal->id . '/legacy.pdf', $legacy->fresh()->path);

        // And the moved file is now readable through the authenticated route.
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $legacy->id]))
            ->assertStatus(200);
    }

    public function test_move_command_is_idempotent_and_clears_stale_public_copies(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/both.pdf',
            'original_name' => 'both.pdf',
            'size'          => 1024,
        ]);
        // Already migrated, but a copy was left behind on the public disk.
        Storage::disk('private')->put($fine->path, '%PDF-1.4 private');
        Storage::disk('public')->put($fine->path, '%PDF-1.4 stale');

        $this->artisan('fines:move-to-private')->assertExitCode(0);
        $this->artisan('fines:move-to-private')->assertExitCode(0);

        Storage::disk('public')->assertMissing($fine->path);
        $this->assertSame('%PDF-1.4 private', Storage::disk('private')->get($fine->path));
    }

    /**
     * MED-1 (#187 review): a stray public file with NO BankFine row (its row was
     * deleted without the file) must not stay publicly readable — the sweep moves
     * it into private quarantine.
     */
    public function test_move_command_quarantines_orphan_public_files(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        // An orphan: file on the public disk, no BankFine row pointing at it.
        Storage::disk('public')->put('fines/' . $proposal->id . '/orphan.pdf', '%PDF-1.4 orphan');

        $this->artisan('fines:move-to-private')->assertExitCode(0);

        Storage::disk('public')->assertMissing('fines/' . $proposal->id . '/orphan.pdf');
        Storage::disk('private')->assertExists('fines-quarantine/' . $proposal->id . '/orphan.pdf');
        $this->assertSame('%PDF-1.4 orphan', Storage::disk('private')->get('fines-quarantine/' . $proposal->id . '/orphan.pdf'));
    }

    /**
     * HIGH-3 (#187 review): the security migration must FAIL LOUDLY on an
     * incomplete move, not swallow it into a log line. An anomalous row (file gone
     * from both disks) makes the command exit non-zero; the migration must throw.
     */
    public function test_the_security_migration_throws_when_the_move_is_incomplete(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));

        $migration = require base_path('database/migrations/2026_08_22_120000_move_fines_to_private_disk.php');

        // Happy path first: nothing to move → the migration does NOT throw.
        $migration->up();

        // Now an incomplete move: a row whose file is missing on both disks.
        BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => 'fines/' . $proposal->id . '/gone.pdf',
            'original_name' => 'gone.pdf',
            'size'          => 1024,
        ]);

        $this->expectException(\RuntimeException::class);
        $migration->up();
    }

    /**
     * The deploy trap no Storage::fake() test can see.
     *
     * docker/entrypoint.sh runs 
                                                                                
                           APPLICATION IN PRODUCTION.                           
                                                                                

   WARN  Command cancelled.   as ROOT while apache
     * serves as www-data, and the private disk is visibility=private (0600). If
     * the ownership fix-up runs BEFORE the artisan block, every FINE this
     * migration moves ends up root-owned and unreadable by the application:
     * each one 404s after the deploy while the migration reports success, and
     * every new upload 500s. The failure is silent end to end, so pin the
     * ordering in the script itself.
     */
    public function test_the_entrypoint_fixes_ownership_after_running_artisan(): void
    {
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        $migrate = strrpos($entrypoint, 'php artisan migrate --force');
        $chown = strrpos($entrypoint, 'chown -R www-data:www-data storage bootstrap/cache');

        $this->assertNotFalse($migrate, 'entrypoint no longer runs migrations');
        $this->assertNotFalse($chown, 'entrypoint no longer fixes storage ownership');
        $this->assertGreaterThan(
            $migrate,
            $chown,
            'storage ownership must be re-applied AFTER artisan runs as root, '
                . 'or the FINEs moved by fines:move-to-private are unreadable by www-data'
        );
    }

    /** The moved FINE has to come back through the disk, and be locked down. */
    public function test_moved_fine_is_readable_back_and_locked_down_on_the_real_disk(): void
    {
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $relative = 'fines/' . $proposal->id . '/real-' . uniqid() . '.pdf';

        Storage::disk('public')->put($relative, '%PDF-1.4 real');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'Banco Teste',
            'path'          => $relative,
            'original_name' => 'real.pdf',
            'size'          => 13,
        ]);

        try {
            $this->artisan('fines:move-to-private')->assertExitCode(0);

            $this->assertFalse(Storage::disk('public')->exists($relative));
            $this->assertTrue(Storage::disk(ProcessManagementController::FINE_DISK)->exists($relative));
            $this->assertSame(
                '%PDF-1.4 real',
                Storage::disk(ProcessManagementController::FINE_DISK)->get($relative)
            );
            $this->assertSame('0600', substr(sprintf(
                '%o',
                fileperms(Storage::disk(ProcessManagementController::FINE_DISK)->path($relative))
            ), -4));
        } finally {
            Storage::disk(ProcessManagementController::FINE_DISK)->delete($relative);
            Storage::disk('public')->delete($relative);
        }
    }

    // ---- #185 scope must survive #187 (validation findings F1/F2) ------------

    /**
     * analyzeFine used to be scoped per process via canEditProposal('simulation_map')
     * (#185); switching to the role gate alone let a GC analyse a FINE on any
     * process. assertBankManagerProcessScope restores the per-process rule.
     */
    public function test_gc_cannot_analyse_a_fine_on_another_teams_process(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $gc = $this->makeUser('CreditTeamManager');
        $theirs = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($gc)->post(
            route('process.analyze-fine', $theirs->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->assertStatus(403);

        $this->assertSame(0, FineExtraction::count());
    }

    public function test_gc_cannot_submit_an_analysed_fine_on_another_teams_process(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $gc = $this->makeUser('CreditTeamManager');
        $theirs = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $extractionId = $this->actingAs($this->analyst())->post(
            route('process.analyze-fine', $theirs->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->assertStatus(200)->json('extraction_id');

        $this->actingAs($gc)->postJson(
            route('process.fines.submit-analysed', $theirs->id),
            ['extraction_id' => $extractionId, 'bank_name' => 'Banco Teste']
        )->assertStatus(403);

        $this->assertSame(0, BankFine::count());
    }

    /**
     * viewFine must not decide on getRoleNames()->first(): a CEO who also holds
     * the CreditTeamManager role is still global (LF-100071).
     */
    public function test_a_ceo_who_also_holds_the_gc_role_can_stream_any_fine(): void
    {
        Storage::fake('private');

        $boss = $this->makeUser('CreditTeamManager');
        $boss->assignRole('CEO');
        $theirs = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.fines.upload', $theirs->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::firstOrFail();

        $this->actingAs($boss)
            ->get(route('process.fines.view', ['id' => $theirs->id, 'fineId' => $fine->id]))
            ->assertStatus(200);
    }

    // ---- validation finding F4: a '%' in the file name must not 500 ----------

    public function test_a_fine_named_with_a_percent_sign_still_streams(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $uploader = $this->makeUser('CreditManager');

        $this->actingAs($uploader)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('FINE LTV 80%.pdf', 10, 'application/pdf')]
        );
        $fine = BankFine::firstOrFail();
        $this->assertSame('FINE LTV 80%.pdf', $fine->original_name);

        $response = $this->actingAs($uploader)
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('FINE LTV 80_.pdf', $response->headers->get('Content-Disposition'));
    }

    /**
     * Replacing a bank's FINE on re-submit must not leave the previous
     * extraction pointing at the file that was just deleted (mirrors deleteFine).
     */
    public function test_replacing_a_fine_clears_the_previous_extractions_stored_path(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubExtractionSuccess();

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'));
        $analyst = $this->analyst();

        $first = $this->actingAs($analyst)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->json('extraction_id');
        $firstFine = $this->actingAs($analyst)->postJson(route('process.fines.submit-analysed', $proposal->id), ['extraction_id' => $first, 'bank_name' => 'Banco Teste'])->assertStatus(200)->json('bank_fine.id');

        $second = $this->actingAs($analyst)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('v2.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        )->json('extraction_id');
        $this->actingAs($analyst)->postJson(route('process.fines.submit-analysed', $proposal->id), ['extraction_id' => $second, 'bank_name' => 'Banco Teste', 'fine_action' => 'replace', 'replace_fine_id' => $firstFine])->assertStatus(200);

        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertNull(FineExtraction::findOrFail($first)->stored_path);
        $this->assertNotNull(FineExtraction::findOrFail($second)->stored_path);
    }
}
