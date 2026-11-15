<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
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
 * LF-100089 — client and staff documents are off the public disk.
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

    /** The notice the user reads when a document's file is gone. */
    private const MISSING_FILE_NOTICE = 'Este documento já não tem ficheiro disponível. Contacte o suporte.';

    /** The notice when the RGPD withdrawal removed the file on purpose. */
    private const PURGED_FILE_NOTICE = 'Este documento foi removido ao abrigo do RGPD.';

    /** The notice (and logged-error wording) when the file exists but cannot be read. */
    private const UNREADABLE_FILE_NOTICE = 'Não foi possível abrir o ficheiro neste momento. Foi registado um erro; tente novamente mais tarde ou contacte o suporte.';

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
            'RealEstateManager', 'RealEstateAgent', 'MarketingDirector',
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

    /** A minimal imóvel, for the documents that are legitimately published. */
    private function makeHouse(?int $agentId = null): House
    {
        $house = new House();
        $house->forceFill([
            'agent_id'      => $agentId,
            'listing_type'  => 'buy',
            'location'      => 'Tomar',
            'city'          => 'Tomar',
            'property_type' => 'Apartamento',
            'price'         => 150000,
            'bedrooms'      => 2,
            'bathrooms'     => 1,
            'area'          => 90,
        ])->save();

        return $house;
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
     * LF-251 / LF-100575. A row whose file is gone, clicked from a screen (a
     * page navigation), sends the user back to that screen with a notice and is
     * logged by id; the old answer was the app's full-page 404, which reads
     * like a permissions problem and was logged nowhere.
     */
    public function test_a_document_without_its_file_returns_to_the_screen_with_a_notice_and_is_logged(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $ceo = $this->makeUser('CEO');
        $document = Document::create([
            'name' => 'Sem ficheiro', 'path' => 'documents/desaparecido.pdf', 'size' => 10, 'is_public' => false,
        ]);

        \Illuminate\Support\Facades\Log::spy();

        foreach (['documents.download', 'documents.view'] as $route) {
            $this->actingAs($ceo)
                ->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => route('documents')])
                ->get(route($route, $document->id))
                ->assertRedirect(route('documents'))
                ->assertSessionHas('error', self::MISSING_FILE_NOTICE);
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->with('Document file is missing', \Mockery::on(
                fn ($c) => $c['document_id'] === $document->id && $c['user_id'] === $ceo->id
                    && !in_array($document->path, $c, true) && !in_array($document->name, $c, true)
            ))
            ->twice();
    }

    /**
     * Without a screen to go back to (no Referer: a new tab opened with
     * rel=noreferrer or a typed URL; the failing URL itself; another site) the
     * page is the app's own error page (LF-100369 look) with the sentence and a
     * way home, never a redirect to some other URL:
     * the session's previous URL can be another document's preview, and
     * redirecting there would open the wrong file.
     */
    public function test_without_a_previous_screen_the_sentence_page_offers_the_homepage(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $ceo = $this->makeUser('CEO');
        $other = Document::create([
            'name' => 'Outro', 'path' => 'documents/outro.pdf', 'size' => 8, 'is_public' => false,
        ]);
        Storage::disk('private')->put($other->path, '%PDF-1.4');
        $document = Document::create([
            'name' => 'Sem ficheiro', 'path' => 'documents/desaparecido.pdf', 'size' => 10, 'is_public' => false,
        ]);
        $url = route('documents.download', $document->id);

        // The other document's preview is the last GET the session saw.
        $this->actingAs($ceo)->withHeaders(['Sec-Fetch-Dest' => 'iframe'])->get(route('documents.view', $other->id))->assertOk();

        foreach ([[], ['Referer' => $url], ['Referer' => 'https://example.com/documentos']] as $headers) {
            $this->actingAs($ceo)
                ->withHeaders(['Sec-Fetch-Dest' => 'document'] + $headers)
                ->get($url)
                ->assertNotFound()
                ->assertSee(self::MISSING_FILE_NOTICE)
                ->assertSee('Ficheiro indisponível')
                ->assertSee('Voltar à página inicial')
                ->assertSee('/img/logo-black.svg', false)
                ->assertSessionMissing('error');
        }
    }

    /**
     * A row the RGPD withdrawal purged (name «Removido», no path) has no file
     * on purpose: the user is told so, not sent to support, and nothing is
     * logged as a lost file.
     */
    public function test_a_document_purged_under_rgpd_says_so_and_is_not_logged_as_missing(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $ceo = $this->makeUser('CEO');
        $document = Document::create([
            'name' => 'Removido', 'path' => null, 'size' => null, 'is_public' => false,
        ]);
        $document->forceFill(['purged_at' => now()])->save();

        \Illuminate\Support\Facades\Log::spy();

        foreach (['documents.download', 'documents.view'] as $route) {
            $this->actingAs($ceo)
                ->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => route('documents')])
                ->get(route($route, $document->id))
                ->assertRedirect(route('documents'))
                ->assertSessionHas('error', self::PURGED_FILE_NOTICE);
        }

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning', ['Document file is missing', \Mockery::any()]);
    }

    /**
     * Inside a preview (iframe/image) a redirect would load the whole app in
     * the frame: the answer there is the short sentence with the error status.
     */
    public function test_a_preview_of_a_document_without_its_file_shows_the_short_sentence(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $ceo = $this->makeUser('CEO');
        $document = Document::create([
            'name' => 'Sem ficheiro', 'path' => 'documents/desaparecido.pdf', 'size' => 10, 'is_public' => false,
        ]);

        // No Sec-Fetch-Dest (a browser without fetch metadata) may be a preview
        // too: it gets the sentence, never the app inside the frame.
        foreach ([['Sec-Fetch-Dest' => 'iframe'], ['Sec-Fetch-Dest' => 'image'], []] as $headers) {
            $response = $this->actingAs($ceo)
                ->withHeaders($headers + ['Referer' => route('documents')])
                ->get(route('documents.view', $document->id));

            $response->assertNotFound()->assertSee(self::MISSING_FILE_NOTICE);
            $this->assertStringNotContainsString('Página não encontrada', $response->getContent());
            $this->assertStringNotContainsString('Voltar à página inicial', $response->getContent());
        }
    }

    /**
     * The permission check still runs before the file is looked at: someone
     * not allowed gets the 403 whether or not the file exists, so the notice
     * never tells them anything about a document they cannot open.
     */
    public function test_someone_not_allowed_gets_the_403_before_the_missing_file_notice(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $document = Document::create([
            'name' => 'Sem ficheiro', 'path' => 'documents/desaparecido.pdf', 'size' => 10, 'is_public' => false,
        ]);

        foreach (['documents.download', 'documents.view'] as $route) {
            $this->actingAs($consultant)
                ->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => route('documents')])
                ->get(route($route, $document->id))
                ->assertForbidden()
                ->assertSessionMissing('error');
        }
    }

    /**
     * Como root is_readable() não falha nunca: simula-se o www-data a não ler
     * (ficheiro escrito por root) pelo ponto de extensão do controlador.
     */
    private function bindUnreadableDocumentsController(): void
    {
        $this->app->bind(\App\Http\Controllers\DocumentsController::class, fn () => new class extends \App\Http\Controllers\DocumentsController {
            protected function isReadableFile(string $absolutePath): bool
            {
                return false;
            }
        });
    }

    public function test_an_unreadable_file_is_logged_and_answered_with_the_logged_error_wording_on_all_four_routes(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $this->bindUnreadableDocumentsController();

        $ceo = $this->makeUser('CEO');
        $house = $this->makeHouse();
        $library = Document::create([
            'name' => 'Ilegivel', 'path' => 'documents/root.pdf', 'size' => 8, 'is_public' => false,
        ]);
        $brochure = Document::create([
            'name' => 'Folheto', 'path' => 'documents/folheto.pdf', 'size' => 8, 'is_public' => true, 'house_id' => $house->id,
        ]);
        Storage::disk('private')->put($library->path, '%PDF-1.4');
        Storage::disk('private')->put($brochure->path, '%PDF-1.4');

        \Illuminate\Support\Facades\Log::spy();

        // Signed-in screens: back to the screen with the notice.
        foreach (['documents.download', 'documents.view'] as $route) {
            $this->actingAs($ceo)
                ->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => route('documents')])
                ->get(route($route, $library->id))
                ->assertRedirect(route('documents'))
                ->assertSessionHas('error', self::UNREADABLE_FILE_NOTICE);
        }
        // In a preview: the sentence, with the 500.
        $this->actingAs($ceo)
            ->withHeaders(['Sec-Fetch-Dest' => 'iframe'])
            ->get(route('documents.view', $library->id))
            ->assertStatus(500)
            ->assertSee(self::UNREADABLE_FILE_NOTICE);

        // Public routes (no session, out of this change): still the logged 500.
        foreach (['documents.public.view', 'documents.public.download'] as $route) {
            $response = $this->get(route($route, $brochure->id));
            $response->assertStatus(500);
            $this->assertStringNotContainsString('Ficheiro não encontrado', $response->getContent());
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->with('Document file exists but is not readable by the web user', \Mockery::on(
                fn ($c) => $c['document_id'] === $library->id && !in_array($library->path, $c, true) && !in_array($library->name, $c, true)
            ))
            ->times(3);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->with('Document file exists but is not readable by the web user', \Mockery::on(
                fn ($c) => $c['document_id'] === $brochure->id && !in_array($brochure->path, $c, true) && !in_array($brochure->name, $c, true)
            ))
            ->twice();
    }

    public function test_a_file_behind_a_folder_the_web_user_cannot_enter_is_logged_not_a_silent_404(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $this->bindUnreadableDocumentsController();

        $ceo = $this->makeUser('CEO');
        // Pasta que existe, ficheiro que o exists() não vê (pasta 0700 de root).
        Storage::disk('private')->makeDirectory('documents');
        $document = Document::create([
            'name' => 'Atras da pasta', 'path' => 'documents/escondido.pdf', 'size' => 8, 'is_public' => false,
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $this->actingAs($ceo)
            ->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => route('documents')])
            ->get(route('documents.download', $document->id))
            ->assertRedirect(route('documents'))
            ->assertSessionHas('error', self::UNREADABLE_FILE_NOTICE);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->with('Document file exists but is not readable by the web user', \Mockery::on(fn ($c) => $c['document_id'] === $document->id))
            ->once();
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

        $house = $this->makeHouse();

        $public = Document::create([
            'name'      => 'Caderneta.pdf',
            'path'      => 'documents/caderneta.pdf',
            'size'      => 1024,
            'url'       => null,
            'is_public' => true,
            'house_id'  => $house->id,
        ]);
        $private = Document::create([
            'name'      => 'Contrato.pdf',
            'path'      => 'documents/contrato.pdf',
            'size'      => 1024,
            'url'       => null,
            'is_public' => false,
            'house_id'  => $house->id,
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


    // ---- the roles that own the documents (#191 review, HIGH-2) ----------

    /**
     * Removing the public disk makes documents.view the ONLY way in, so it has
     * to admit the people the owning pages are built for. Houses/Edit.jsx and
     * Candidates/Show.jsx already linked at these routes; until now the roles
     * behind them got a 403 there and reached the files via /storage/ instead.
     *
     * @dataProvider owningRoleProvider
     */
    public function test_a_document_is_readable_by_the_role_that_owns_it(string $role, string $kind): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $user = $this->makeUser($role);
        // LF-100348: um Agente Imobiliário lê os documentos das SUAS casas;
        // os de uma casa de outro agente são recusados (HouseOwnershipTest).
        $document = $this->makeOwnedDocument($kind, $role === 'RealEstateAgent' ? $user->id : null);

        $this->actingAs($user)
            ->get(route('documents.view', $document->id))
            ->assertStatus(200);
    }

    public static function owningRoleProvider(): array
    {
        return [
            'imóveis manager'  => ['RealEstateManager', 'house'],
            'imóveis agent'    => ['RealEstateAgent', 'house'],
            'marketing'        => ['MarketingDirector', 'house'],
            'academy director' => ['AcademyDirector', 'candidate'],
        ];
    }

    /** The same grant must not leak sideways: a house doc is not a candidate doc. */
    public function test_an_owning_role_does_not_reach_the_other_families_documents(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $houseDoc     = $this->makeOwnedDocument('house');
        $candidateDoc = $this->makeOwnedDocument('candidate');

        $this->actingAs($this->makeUser('AcademyDirector'))
            ->get(route('documents.view', $houseDoc->id))
            ->assertStatus(403);

        $this->actingAs($this->makeUser('RealEstateAgent'))
            ->get(route('documents.view', $candidateDoc->id))
            ->assertStatus(403);

        // And an unrelated role still gets nothing from either.
        $consultant = $this->makeUser('Consultant');
        $this->actingAs($consultant)->get(route('documents.view', $houseDoc->id))->assertStatus(403);
        $this->actingAs($consultant)->get(route('documents.view', $candidateDoc->id))->assertStatus(403);
    }

    private function makeOwnedDocument(string $kind, ?int $houseAgentId = null): Document
    {
        if ($kind === 'house') {
            $house = $this->makeHouse($houseAgentId);
            $path  = 'houses/' . $house->id . '/documents/caderneta.pdf';
            $attrs = ['house_id' => $house->id];
        } else {
            $candidate = new AcademyCandidate();
            $candidate->forceFill([
                'nome_completo' => 'Ana Teste',
                'email'         => 'ana@teste.pt',
                'contacto'      => '912345678',
            ])->save();
            $path  = 'academy/candidates/' . $candidate->id . '/cc.pdf';
            $attrs = ['candidate_id' => $candidate->id];
        }

        Storage::disk('private')->put($path, '%PDF-1.4 doc');

        $document = new Document();
        $document->forceFill(array_merge($attrs, [
            'name'      => basename($path),
            'path'      => $path,
            'url'       => null,
            'is_public' => false,
        ]))->save();

        return $document;
    }

    // ---- orphans left behind by earlier bugs (HIGH-2) --------------------

    /**
     * The files nobody can reach through the DB are the dangerous ones.
     * purgeDocuments() (RGPD withdrawal) nulls `path` but keeps the row, and
     * replacing a candidate document used to delete only the row — so a real
     * client document stays on the public disk with no row pointing at it. The
     * relocation loops skip it precisely because no row names it, and it would
     * go on being downloadable at the URL it has always had.
     */
    public function test_orphaned_public_files_are_quarantined_not_left_web_served(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        // An RGPD-erased document: row kept, path nulled, file still public.
        Document::create([
            'name'      => '[documento eliminado]',
            'path'      => null,
            'url'       => null,
            'purged_at' => now(),
        ]);
        Storage::disk('public')->put('documents/erased.pdf', '%PDF-1.4 erased');
        // A candidate's certidão left behind by the old replace-by-row bug.
        Storage::disk('public')->put('academy/candidates/7/certidao.pdf', '%PDF-1.4 certidao');

        Artisan::call('documents:move-to-private');

        // Gone from the web-served root...
        Storage::disk('public')->assertMissing('documents/erased.pdf');
        Storage::disk('public')->assertMissing('academy/candidates/7/certidao.pdf');
        // ...but not destroyed: an orphan may be somebody's only copy.
        Storage::disk('private')->assertExists('_orphans/documents/erased.pdf');
        Storage::disk('private')->assertExists('_orphans/academy/candidates/7/certidao.pdf');
        $this->assertSame('%PDF-1.4 erased', Storage::disk('private')->get('_orphans/documents/erased.pdf'));

        $this->assertStringContainsString('quarantined orphans: 2', Artisan::output());
    }

    public function test_quarantine_is_idempotent_and_keeps_both_copies_on_a_name_clash(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        Storage::disk('public')->put('documents/orphan.pdf', '%PDF-1.4 first');
        Artisan::call('documents:move-to-private');
        Storage::disk('private')->assertExists('_orphans/documents/orphan.pdf');

        // A file reappears at the same path (restored by hand, say).
        Storage::disk('public')->put('documents/orphan.pdf', '%PDF-1.4 second');
        Artisan::call('documents:move-to-private');

        Storage::disk('public')->assertMissing('documents/orphan.pdf');
        // The first quarantined copy is not overwritten.
        $this->assertSame('%PDF-1.4 first', Storage::disk('private')->get('_orphans/documents/orphan.pdf'));
        $this->assertCount(2, Storage::disk('private')->files('_orphans/documents'));
    }

    /**
     * BLOCKER-1 (#191 review). A file a row STILL points at is not an orphan.
     * relocate() deliberately leaves the public original in place when the move
     * fails and tells the operator to re-run — but the sweep used to quarantine
     * every remaining file without asking the DB, so it moved that same file into
     * _orphans/ and deleted the public copy. The row then named a path on neither
     * disk: the document 404s forever, and the re-run the operator was told to do
     * reports it as `missing` rather than fixing it.
     */
    public function test_the_sweep_never_quarantines_a_file_a_row_still_points_at(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        // The BLOCKER-2 interleaving, made deterministic: the concurrent second
        // `artisan migrate` (app + scheduler both run one) reaches the sweep
        // while the first runner still has rows to relocate, so it sees a live
        // document as a file with no row behind it. Here the row is written
        // after the Document cursor has already passed — same end state, no
        // second process needed.
        Voucher::retrieved(function () {
            if (Document::where('path', 'documents/live.pdf')->exists()) {
                return;
            }
            Document::create(['name' => 'live.pdf', 'path' => 'documents/live.pdf', 'url' => null]);
            Storage::disk('public')->put('documents/live.pdf', '%PDF-1.4 live');
        });

        $voucher = Voucher::create([
            'name'    => 'vale.pdf',
            'path'    => 'vouchers/vale.pdf',
            'size'    => 512,
            'url'     => null,
            'user_id' => $this->makeUser('Consultant')->id,
        ]);
        Storage::disk('public')->put($voucher->path, '%PDF-1.4 vale');

        Artisan::call('documents:move-to-private');
        $output = Artisan::output();

        // The file the late row names must NOT have been carried off to
        // _orphans/ — that would strand the bytes under a row still pointing at
        // the public path, 404ing the document forever.
        Storage::disk('private')->assertMissing('_orphans/documents/live.pdf');
        $this->assertTrue(
            Storage::disk('public')->exists('documents/live.pdf')
                || Storage::disk('private')->exists('documents/live.pdf'),
            "documents/live.pdf is on neither disk — the row is now permanently broken:\n{$output}"
        );

        // Reported as an incomplete move (non-zero exit), so the deploy log says
        // so and the operator re-runs...
        $this->assertStringContainsString('still referenced by a row', $output);

        // ...and the re-run finishes the job: the row was skipped, not broken.
        $this->assertSame(0, Artisan::call('documents:move-to-private'));
        Storage::disk('private')->assertExists('documents/live.pdf');
        Storage::disk('public')->assertMissing('documents/live.pdf');
    }

    /**
     * The outer half of the same guard: once anything has failed to move, the
     * sweep is skipped wholesale rather than trusted to tell a failed move from
     * a genuine orphan.
     */
    public function test_the_sweep_is_skipped_entirely_when_a_move_failed(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        // A file at documents/nested makes the private write of
        // documents/nested/a.pdf impossible, so relocate() bails out and
        // deliberately keeps the public original.
        Document::create(['name' => 'a.pdf', 'path' => 'documents/nested/a.pdf', 'url' => null]);
        Storage::disk('public')->put('documents/nested/a.pdf', '%PDF-1.4 a');
        Storage::disk('private')->put('documents/nested', 'not a directory');

        // A real orphan sitting alongside it.
        Storage::disk('public')->put('documents/orphan.pdf', '%PDF-1.4 orphan');

        Artisan::call('documents:move-to-private');
        $output = Artisan::output();

        // The failed move kept its public original, as designed...
        Storage::disk('public')->assertExists('documents/nested/a.pdf');
        // ...and with a failure outstanding the command does not sweep at all —
        // the operator fixes the cause and re-runs.
        Storage::disk('public')->assertExists('documents/orphan.pdf');
        $this->assertStringContainsString('Skipping the orphan sweep', $output);
    }

    /** MEDIUM-2 (#191 review): --dry-run must preview the destructive half too. */
    public function test_dry_run_previews_the_orphan_sweep_without_touching_it(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        Storage::disk('public')->put('documents/orphan.pdf', '%PDF-1.4 orphan');

        Artisan::call('documents:move-to-private', ['--dry-run' => true]);
        $output = Artisan::output();

        Storage::disk('public')->assertExists('documents/orphan.pdf');
        Storage::disk('private')->assertMissing('_orphans/documents/orphan.pdf');
        $this->assertStringContainsString('orphan public/documents/orphan.pdf', $output);
        $this->assertStringContainsString('quarantined orphans: 1', $output);
    }

    /** Public house images are NOT documents and must survive the sweep. */
    public function test_the_sweep_leaves_public_imovel_images_alone(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        Storage::disk('public')->put('houses/3/foto.jpg', 'JPEG');
        Storage::disk('public')->put('houses/3/documents/caderneta.pdf', '%PDF-1.4 caderneta');
        Storage::disk('public')->put('news/banner.jpg', 'JPEG');

        Artisan::call('documents:move-to-private');

        Storage::disk('public')->assertExists('houses/3/foto.jpg');
        Storage::disk('public')->assertExists('news/banner.jpg');
        Storage::disk('public')->assertMissing('houses/3/documents/caderneta.pdf');
        Storage::disk('private')->assertExists('_orphans/houses/3/documents/caderneta.pdf');
    }

    // ---- the deploy trap the fake disk cannot see (HIGH-1) ---------------

    /**
     * docker/entrypoint.sh runs `php artisan migrate` as ROOT while apache
     * serves as www-data, and the private disk is visibility=private. If the
     * ownership fix-up runs BEFORE the artisan block, every file this migration
     * moves ends up root-owned 0600 — unreadable by the app — and each document
     * 404s while the migration itself reports success. Nothing in a
     * Storage::fake() test can see that, so pin the ordering here.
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
                . 'or files moved by documents:move-to-private are unreadable by www-data'
        );
    }

    /**
     * The same move against the REAL private disk rather than a fake one: the
     * file has to come back through the disk afterwards, and be locked down.
     */
    public function test_moved_file_is_readable_back_and_locked_down_on_the_real_disk(): void
    {
        $relative = 'documents/real-' . uniqid() . '.pdf';

        Storage::disk('public')->put($relative, '%PDF-1.4 real');
        $document = Document::create([
            'name' => 'real.pdf',
            'path' => $relative,
            'size' => 13,
            'url'  => 'http://localhost/storage/' . $relative,
        ]);

        try {
            Artisan::call('documents:move-to-private');

            $this->assertFalse(Storage::disk('public')->exists($relative));
            $this->assertTrue(Storage::disk('private')->exists($relative));
            // Readable back THROUGH the disk — this is what the app does.
            $this->assertSame('%PDF-1.4 real', Storage::disk('private')->get($relative));
            $this->assertSame(
                '0600',
                substr(sprintf('%o', fileperms(Storage::disk('private')->path($relative))), -4)
            );
            $this->assertNull($document->fresh()->url);
        } finally {
            Storage::disk('private')->delete($relative);
            Storage::disk('public')->delete($relative);
        }
    }

    // ---- decrypt failure must not serve ciphertext (MEDIUM-3) ------------

    /**
     * A document flagged encrypted whose bytes will not decrypt (key rotated,
     * file corrupted) must be refused. Falling back to the raw file hands over
     * ciphertext under the document's real name — a file that looks legitimate
     * and is not.
     */
    public function test_a_document_that_fails_to_decrypt_is_refused_not_served_raw(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();
        $document = Document::create([
            'name'        => 'cc.pdf',
            'path'        => 'documents/broken.pdf',
            'size'        => 1024,
            'url'         => null,
            'proposal_id' => $proposal->id,
            'encrypted'   => true,
        ]);
        // Not valid ciphertext: Crypt::decrypt() will throw.
        Storage::disk('private')->put($document->path, 'NOT-ENCRYPTED-PLAINTEXT');

        $response = $this->actingAs($this->makeUser('CEO'))
            ->get(route('documents.view', $document->id));

        $response->assertStatus(500);
        $this->assertStringNotContainsString('NOT-ENCRYPTED-PLAINTEXT', $response->content());
    }

    public function test_the_selected_documents_download_refuses_an_undecryptable_document(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();
        $document = Document::create([
            'name'        => 'cc.pdf',
            'path'        => 'documents/broken2.pdf',
            'size'        => 1024,
            'url'         => null,
            'proposal_id' => $proposal->id,
            'encrypted'   => true,
        ]);
        Storage::disk('private')->put($document->path, 'NOT-ENCRYPTED-PLAINTEXT');

        $this->actingAs($this->makeUser('CreditManager'))
            ->get(route('process.docs.download-selected', $proposal->id) . '?ids=' . $document->id)
            ->assertNotFound();

        // LF-100685: the controller's set_time_limit(300) must not start a CPU
        // clock in the test process (it killed the full suite ~300 s later).
        $this->assertSame('0', ini_get('max_execution_time'));
    }

    // ---- LF-253: external consultant (MEDIUM-5) --------------------------

    /**
     * The process page hides client documentation from an EXTERNAL consultant.
     * This endpoint used to grant it to any creator, so the same consultant
     * could read every document of their own process by asking for the URL.
     */
    public function test_an_external_consultant_cannot_read_documents_of_a_process_they_created(): void
    {
        Storage::fake('private');

        $external = $this->makeUser('Consultant');
        $external->forceFill(['is_interno' => false])->save();

        $proposal = $this->makeCreditProposal($external);
        $document = Document::create([
            'name'        => 'recibo.pdf',
            'path'        => 'documents/externo.pdf',
            'size'        => 1024,
            'url'         => null,
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('private')->put($document->path, '%PDF-1.4 fake');

        $this->actingAs($external)
            ->get(route('documents.view', $document->id))
            ->assertStatus(403);
        $this->actingAs($external)
            ->get(route('documents.download', $document->id))
            ->assertStatus(403);
    }

    /**
     * LF-100446: o is_interno deixou de abrir a documentação do crédito — o
     * consultor interno fica como o externo (só submete, LF-253).
     */
    public function test_an_internal_consultant_does_not_read_documents_of_their_own_credit_process_either(): void
    {
        Storage::fake('private');

        $internal = $this->makeUser('Consultant');
        $internal->forceFill(['is_interno' => true])->save();

        $proposal = $this->makeCreditProposal($internal);
        $document = Document::create([
            'name'        => 'recibo.pdf',
            'path'        => 'documents/interno.pdf',
            'size'        => 1024,
            'url'         => null,
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('private')->put($document->path, '%PDF-1.4 fake');

        $this->actingAs($internal)
            ->get(route('documents.view', $document->id))
            ->assertStatus(403);
    }

    // ---- inline rendering is restricted (MEDIUM-7) -----------------------

    /**
     * The library accepts any extension. An .html served inline runs on our own
     * origin with the viewer's session — stored XSS. nosniff does not help when
     * the DECLARED type is the executable one, so the type and the disposition
     * both have to refuse.
     */
    public function test_an_uploaded_html_document_is_never_rendered_inline(): void
    {
        Storage::fake('private');

        $admin = $this->makeUser('CEO');
        $document = Document::create([
            'name'      => 'payload.html',
            'path'      => 'documents/payload.html',
            'size'      => 40,
            'url'       => null,
            'is_public' => false,
        ]);
        $document->assignedUsers()->sync([$admin->id]);
        Storage::disk('private')->put($document->path, '<script>alert(document.cookie)</script>');

        $response = $this->actingAs($admin)->get(route('documents.view', $document->id));

        $response->assertStatus(200);
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('text/html', (string) $response->headers->get('Content-Type'));
    }

    public function test_a_pdf_is_still_rendered_inline(): void
    {
        Storage::fake('private');

        $admin = $this->makeUser('CEO');
        $document = Document::create([
            'name' => 'politica.pdf',
            'path' => 'documents/politica.pdf',
            'size' => 20,
            'url'  => null,
        ]);
        Storage::disk('private')->put($document->path, '%PDF-1.4 ok');

        $response = $this->actingAs($admin)->get(route('documents.view', $document->id));

        $response->assertStatus(200);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    // ---- the token-free public route is narrow --------------------------

    /**
     * `is_public` is a flag on the same table that holds cartões de cidadão and
     * recibos de vencimento. One mis-set flag must not publish a client
     * document to the open internet, so the route serves imóvel documents only.
     */
    public function test_a_public_flagged_client_document_is_still_refused_by_the_token_free_route(): void
    {
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();
        $misflagged = Document::create([
            'name'        => 'cc.pdf',
            'path'        => 'documents/misflagged.pdf',
            'size'        => 1024,
            'url'         => null,
            'is_public'   => true,   // the mistake
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('private')->put($misflagged->path, '%PDF-1.4 cliente');

        $this->get(route('documents.public.view', $misflagged->id))->assertNotFound();
        $this->get(route('documents.public.download', $misflagged->id))->assertNotFound();
    }

    // ---- the three latent leaks this PR also closes ----------------------

    /** RGPD withdrawal used to delete only the private copy. */
    public function test_rgpd_purge_deletes_the_public_copy_too(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $proposal = $this->makeCreditProposal();
        $document = Document::create([
            'name'        => 'recibo.pdf',
            'path'        => 'documents/legacy-rgpd.pdf',
            'size'        => 1024,
            'url'         => 'http://localhost/storage/documents/legacy-rgpd.pdf',
            'proposal_id' => $proposal->id,
        ]);
        Storage::disk('public')->put($document->path, '%PDF-1.4 legacy');

        \App\Services\DocumentStorageService::deleteFile($document->path);

        Storage::disk('public')->assertMissing('documents/legacy-rgpd.pdf');
    }

    /** Replacing a candidate document used to delete the row and keep the file. */
    public function test_replacing_a_candidate_document_removes_the_previous_file(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $candidate = new AcademyCandidate();
        $candidate->forceFill([
            'nome_completo' => 'Ana Teste',
            'email'         => 'ana@teste.pt',
            'contacto'      => '912345678',
        ])->save();

        $director = $this->makeUser('AcademyDirector');
        $upload = fn () => $this->actingAs($director)->post(
            route('academy.candidates.upload-document', $candidate->id),
            [
                'file'          => UploadedFile::fake()->create('cc.pdf', 10, 'application/pdf'),
                'document_type' => 'certidao_criminal',
            ]
        );

        $upload();
        $first = Document::where('candidate_id', $candidate->id)->firstOrFail()->path;

        $upload();
        $second = Document::where('candidate_id', $candidate->id)->firstOrFail()->path;

        $this->assertNotSame($first, $second);
        // The replaced certidão is gone from both disks, not just from the DB.
        Storage::disk('private')->assertMissing($first);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('private')->assertExists($second);
    }
}
