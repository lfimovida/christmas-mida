<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessNote;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1482 — 1.º incremento da LF-1471: os documentos de identificação dos
 * intervenientes e a Ficha BCFT (modelo do IMPIC) no processo de imobiliário.
 * Carregar (cifrado), ver pela porta dos documentos, remover com nota no
 * processo, checklist da etapa Novo SEM bloqueio de avanço.
 */
class RealEstateClientDocumentsTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake(DocumentStorageService::DISK);
        Storage::fake('public');

        $this->consultant = $this->userWithRole('Consultant');
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Novo']);
    }

    private function upload(User $user, array $data)
    {
        return $this->actingAs($user)->post(route('real-estate.process.upload-client-document', ['id' => $this->process->id]), $data);
    }

    private function pdf(string $name = 'cc-joana-martins.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    public function test_the_consultant_uploads_an_identity_document_encrypted_and_without_house_id(): void
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])
            ->assertSessionHasNoErrors();

        $doc = Document::where('real_estate_process_id', $this->process->id)->sole();
        $this->assertSame(RealEstateProcess::CLIENT_DOCUMENT_TYPES['identity'], $doc->document_type);
        $this->assertSame('comprador', $doc->category);
        $this->assertTrue((bool) $doc->encrypted);
        $this->assertTrue((bool) $doc->is_sensitive);
        $this->assertFalse((bool) $doc->is_public);
        $this->assertNull($doc->house_id, 'com house_id abria pelo ramo dos documentos da casa');
        $this->assertSame($this->consultant->id, $doc->created_by);

        // Cifrado em repouso: os bytes no disco não são o PDF.
        $raw = Storage::disk(DocumentStorageService::DISK)->get($doc->path);
        $this->assertStringNotContainsString('%PDF', $raw);

        // E a porta dos documentos devolve-o decifrado a quem vê o processo.
        $view = $this->actingAs($this->consultant)->get(route('documents.view', ['id' => $doc->id]));
        $view->assertOk();
        $this->assertStringStartsWith('%PDF', $view->streamedContent());
    }

    public function test_identity_and_bcft_need_the_party_other_does_not(): void
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'file' => $this->pdf()])->assertSessionHasErrors('party');
        $this->upload($this->consultant, ['kind' => 'bcft', 'party' => 'socio', 'file' => $this->pdf()])->assertSessionHasErrors('party');
        $this->upload($this->consultant, ['kind' => 'passaporte', 'party' => 'comprador', 'file' => $this->pdf()])->assertSessionHasErrors('kind');
        $this->upload($this->consultant, ['kind' => 'bcft', 'party' => 'vendedor', 'file' => UploadedFile::fake()->createWithContent('x.html', '<script>1</script>')])
            ->assertSessionHasErrors('file');
        $this->assertSame(0, Document::where('real_estate_process_id', $this->process->id)->count());

        $this->upload($this->consultant, ['kind' => 'other', 'file' => $this->pdf('procuracao.pdf')])->assertSessionHasNoErrors();
        $this->assertNull(Document::where('real_estate_process_id', $this->process->id)->sole()->category);
    }

    public function test_the_detail_shows_the_documents_and_a_checklist_that_never_blocks_the_stage(): void
    {
        $page = fn () => $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]));

        $page()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('process.client_documents.checklist.0.done', false)
            ->where('process.client_documents.checklist.1.done', false)
            ->where('process.client_documents.template_url', asset(RealEstateProcess::BCFT_TEMPLATE_PATH))
            ->where('permissions.canManageClientDocuments', true));

        $this->upload($this->consultant, ['kind' => 'bcft', 'party' => 'proprietario', 'file' => $this->pdf('ficha.pdf')])->assertSessionHasNoErrors();

        $page()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('process.client_documents.checklist.0.key', 'identity')
            ->where('process.client_documents.checklist.0.done', false)
            ->where('process.client_documents.checklist.1.key', 'bcft')
            ->where('process.client_documents.checklist.1.done', true)
            ->has('process.client_documents.items', 1)
            ->where('process.client_documents.items.0.kind', 'bcft')
            ->where('process.client_documents.items.0.party_label', 'Proprietário')
            ->where('process.client_documents.items.0.uploaded_by', $this->consultant->name));

    }

    public function test_missing_documents_never_block_the_next_stage(): void
    {
        // Sem CC nem Ficha BCFT, o processo sai da etapa Novo (decisão da reunião).
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Consentimento RGPD'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Consentimento RGPD', $this->process->fresh()->stage);
    }

    public function test_the_template_file_is_shipped(): void
    {
        $path = public_path(RealEstateProcess::BCFT_TEMPLATE_PATH);
        $this->assertFileExists($path);
        $this->assertStringStartsWith('%PDF', file_get_contents($path, false, null, 0, 5));
    }

    public function test_removing_leaves_a_note_without_the_file_name_and_deletes_the_file(): void
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'party' => 'vendedor', 'file' => $this->pdf('cc-joana-martins.pdf')])->assertSessionHasNoErrors();
        $doc = Document::where('real_estate_process_id', $this->process->id)->sole();
        Storage::disk(DocumentStorageService::DISK)->assertExists($doc->path);

        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-client-document', ['id' => $this->process->id, 'documentId' => $doc->id]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Storage::disk(DocumentStorageService::DISK)->assertMissing($doc->path);
        $note = RealEstateProcessNote::where('real_estate_process_id', $this->process->id)->sole();
        $this->assertSame('Documento removido: Documento de identificação (Vendedor).', $note->note);
        $this->assertSame($this->consultant->id, $note->user_id);
        $this->assertStringNotContainsString('joana', mb_strtolower($note->note));
    }

    public function test_a_document_of_another_type_or_process_cannot_be_removed_here(): void
    {
        $other = $this->makeProcess($this->consultant, ['stage' => 'Novo']);
        $alien = Document::create(['name' => 'x.pdf', 'path' => 'x/x.pdf', 'size' => 1, 'url' => '', 'is_public' => false,
            'document_type' => RealEstateProcess::CLIENT_DOCUMENT_TYPES['identity'], 'real_estate_process_id' => $other->id]);
        $marketing = Document::create(['name' => 'flyer.pdf', 'path' => 'x/flyer.pdf', 'size' => 1, 'url' => '', 'is_public' => false,
            'document_type' => RealEstateProcess::MARKETING_DOCUMENT_TYPE, 'real_estate_process_id' => $this->process->id]);

        foreach ([$alien, $marketing] as $doc) {
            $this->actingAs($this->consultant)
                ->delete(route('real-estate.process.delete-client-document', ['id' => $this->process->id, 'documentId' => $doc->id]))
                ->assertNotFound();
            $this->assertDatabaseHas('documents', ['id' => $doc->id]);
        }
        $this->assertSame(0, RealEstateProcessNote::count());
    }

    public function test_who_cannot_edit_the_process_cannot_upload_or_remove(): void
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])->assertSessionHasNoErrors();
        $doc = Document::where('real_estate_process_id', $this->process->id)->sole();

        // Outro consultor: nem vê o processo.
        $stranger = $this->userWithRole('Consultant');
        $this->upload($stranger, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])->assertNotFound();
        $this->actingAs($stranger)->get(route('documents.view', ['id' => $doc->id]))->assertForbidden();

        // A Direção de Operações vê o processo mas não mexe (canEdit).
        $ops = $this->userWithRole('OperationsDirector');
        $this->upload($ops, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])->assertForbidden();
        $this->actingAs($ops)
            ->delete(route('real-estate.process.delete-client-document', ['id' => $this->process->id, 'documentId' => $doc->id]))
            ->assertForbidden();
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);
        $this->assertSame(1, Document::where('real_estate_process_id', $this->process->id)->count());
    }

    public function test_client_documents_stay_out_of_the_property_and_marketing_lists(): void
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertSame(0, $fresh->propertyDocuments()->count());
        $this->assertSame(0, $fresh->marketingDocuments()->count());
        $this->assertSame(1, $fresh->clientDocuments()->count());
    }

    // ---- Revisão do #816 (HIGH-1): a regra do processo vence os atalhos da porta dos documentos ----

    /** Um CC carregado pelo consultor, e um outsider de cada papel do imobiliário sem ligação ao processo. */
    private function uploadedCc(): Document
    {
        $this->upload($this->consultant, ['kind' => 'identity', 'party' => 'comprador', 'file' => $this->pdf()])->assertSessionHasNoErrors();

        return Document::where('real_estate_process_id', $this->process->id)->sole();
    }

    public function test_view_and_download_refuse_every_role_outside_the_process_even_admins_and_assignees(): void
    {
        $doc = $this->uploadedCc();

        // Âncoras: quem vê o processo abre e descarrega (o consultor e a Direção, SEE_ALL).
        foreach ([$this->consultant, $this->userWithRole('OperationsDirector')] as $insider) {
            $this->actingAs($insider)->get(route('documents.view', ['id' => $doc->id]))->assertOk();
            $this->actingAs($insider)->get(route('documents.download', ['id' => $doc->id]))->assertOk();
        }

        foreach (array_merge(RealEstateProcess::OWN_ONLY_ROLES, RealEstateProcess::STRUCTURE_ROLES) as $role) {
            $outsider = $this->userWithRole($role);
            foreach (['documents.view', 'documents.download'] as $name) {
                $response = $this->actingAs($outsider)->get(route($name, ['id' => $doc->id]));
                // 403 da regra do processo; o Coordenador Nacional nem chega à porta (302, NationalCoordinatorBlockedRoutes).
                $this->assertContains($response->status(), $role === 'NationalCoordinator' ? [302] : [403], "{$role} em {$name}");
            }
        }

        // Nem uma atribuição (document_user) abre o CC a quem não vê o processo.
        $assigned = $this->userWithRole('AdministrativeCoordinator');
        $doc->assignedUsers()->attach($assigned->id);
        $this->actingAs($assigned)->get(route('documents.view', ['id' => $doc->id]))->assertForbidden();
        $this->actingAs($assigned)->get(route('documents.download', ['id' => $doc->id]))->assertForbidden();
    }

    public function test_the_admin_document_list_does_not_show_client_documents(): void
    {
        $doc = $this->uploadedCc();
        $library = Document::create(['name' => 'manual-interno.pdf', 'path' => 'documents/manual.pdf', 'size' => 1, 'url' => '', 'is_public' => false]);
        // Outro documento do processo (não de interveniente) continua a aparecer: a exclusão é por tipo.
        $marketing = Document::create(['name' => 'flyer.pdf', 'path' => 'x/flyer.pdf', 'size' => 1, 'url' => '', 'is_public' => false,
            'document_type' => RealEstateProcess::MARKETING_DOCUMENT_TYPE, 'real_estate_process_id' => $this->process->id]);

        $this->actingAs($this->userWithRole('AdministrativeCoordinator'))->get(route('documents.manage'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('documents', fn ($docs) => collect($docs)->pluck('id')->contains($library->id)
                    && collect($docs)->pluck('id')->contains($marketing->id)
                    && ! collect($docs)->pluck('id')->contains($doc->id)
                    && ! collect($docs)->pluck('name')->contains('cc-joana-martins.pdf')));
    }

    public function test_the_admin_routes_cannot_assign_replace_edit_or_delete_a_client_document(): void
    {
        $doc = $this->uploadedCc();
        $admin = $this->userWithRole('AdministrativeCoordinator');
        $reader = $this->userWithRole('Consultant');
        $before = Storage::disk(DocumentStorageService::DISK)->get($doc->path);

        $this->actingAs($admin)->post(route('documents.assign', ['id' => $doc->id]), ['user_ids' => [$reader->id]])->assertNotFound();
        $this->assertSame(0, $doc->assignedUsers()->count());

        $this->actingAs($admin)->patch(route('documents.update', ['id' => $doc->id]), ['file' => UploadedFile::fake()->createWithContent('novo.pdf', '%PDF-1.4 em claro')])
            ->assertNotFound();
        $fresh = $doc->fresh();
        $this->assertSame($doc->path, $fresh->path);
        $this->assertTrue((bool) $fresh->encrypted);
        $this->assertSame($before, Storage::disk(DocumentStorageService::DISK)->get($doc->path), 'os bytes cifrados ficaram');

        $this->actingAs($admin)->get(route('documents.edit', ['id' => $doc->id]))->assertNotFound();
        $this->actingAs($admin)->delete(route('documents.destroy', ['id' => $doc->id]))->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);
    }
}
