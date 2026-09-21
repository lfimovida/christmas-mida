<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Checklist de documentos do imóvel — LF-100242 (F3 do épico LF-1148).
 *
 * O que estes testes prendem: a checklist é **dados**, o ficheiro vai para o
 * disco **privado**, e a checklist completa faz a etapa avançar **sozinha**.
 */
class RealEstatePropertyDocumentsTest extends TestCase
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

        $this->consultant = $this->userWithRole('Consultant');
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $this->signRgpd($this->process);
        $this->registerContract($this->process);
    }

    private function checklist(): \Illuminate\Support\Collection
    {
        return PropertyRequiredDocument::forProperty($this->process->house);
    }

    private function upload(PropertyRequiredDocument $item, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->consultant)->post(
            route('real-estate.process.upload-property-document', ['id' => $this->process->id]),
            [
                'property_required_document_id' => $item->id,
                'file' => UploadedFile::fake()->create('caderneta.pdf', 120, 'application/pdf'),
            ]
        );
    }

    public function test_the_checklist_comes_from_the_database_not_from_code(): void
    {
        $this->assertSame(6, $this->checklist()->count());

        // Mudar a lista é mudar dados — sem migração, sem deploy.
        PropertyRequiredDocument::create([
            'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
            'order' => 99,
            'title' => 'Declaração de não dívida ao condomínio',
            'is_required' => false,
        ]);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.property_documents.6.title', 'Declaração de não dívida ao condomínio')
                ->where('process.property_documents.6.is_required', false));
    }

    public function test_a_property_type_with_its_own_list_wins_over_the_generic_one(): void
    {
        PropertyRequiredDocument::create([
            'property_type' => 'Moradia T3',
            'order' => 1,
            'title' => 'Certidão de Infraestruturas',
            'is_required' => true,
        ]);

        $list = $this->checklist();
        $this->assertSame(1, $list->count());
        $this->assertSame('Certidão de Infraestruturas', $list->first()->title);
    }

    public function test_an_unknown_property_type_falls_back_to_the_generic_list(): void
    {
        $this->process->house->update(['property_type' => 'Quinta com 40 hectares']);

        $this->assertSame(6, PropertyRequiredDocument::forProperty($this->process->house->fresh())->count());
    }

    public function test_an_uploaded_document_lands_on_the_private_disk_and_never_on_the_public_one(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item)->assertSessionHasNoErrors();

        $document = Document::where('property_required_document_id', $item->id)->sole();

        $this->assertSame($this->process->id, $document->real_estate_process_id);
        // NUNCA house_id: com ele o documento caía no ramo dos documentos do
        // imóvel público e ficava legível por qualquer agente imobiliário.
        $this->assertNull($document->house_id);
        $this->assertFalse((bool) $document->is_public);
        $this->assertTrue((bool) $document->is_sensitive);
        $this->assertSame($this->consultant->id, $document->created_by);

        Storage::disk(DocumentStorageService::DISK)->assertExists($document->path);
        $this->assertFalse(Storage::disk('public')->exists($document->path));
    }

    public function test_the_detail_shows_who_uploaded_each_document_and_when(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.property_documents.0.document.name', 'caderneta.pdf')
                ->where('process.property_documents.0.document.uploaded_by', $this->consultant->name)
                ->whereNot('process.property_documents.0.document.uploaded_at_formatted', null));
    }

    /**
     * O ficheiro guardado em segurança não vale nada se ninguém o conseguir
     * abrir. O payload tinha `$row + ['document' => …]`, e a união de arrays
     * guarda o operando da ESQUERDA — o `url` era descartado em silêncio e o
     * «Ver» aparecia sem destino. Apanhado na validação em Chrome; este teste
     * é o que faltava para o ter apanhado antes.
     */
    public function test_the_detail_gives_each_uploaded_document_the_authorised_url(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);
        $document = Document::where('property_required_document_id', $item->id)->sole();

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                // A rota autorizada, nunca um caminho no disco nem /storage/.
                ->where('process.property_documents.0.document.url', route('documents.view', ['id' => $document->id]))
                // As linhas por preencher continuam sem documento nenhum.
                ->where('process.property_documents.1.document', null));

        // E o url que o ecrã dá serve mesmo o ficheiro a quem vê o processo.
        $this->actingAs($this->consultant)
            ->get(route('documents.view', ['id' => $document->id]))
            ->assertOk();
    }

    public function test_uploading_again_replaces_the_previous_file(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);
        $first = Document::where('property_required_document_id', $item->id)->sole();

        $this->upload($item)->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('documents', ['id' => $first->id]);
        Storage::disk(DocumentStorageService::DISK)->assertMissing($first->path);
        $this->assertSame(1, Document::where('property_required_document_id', $item->id)->count());
    }

    public function test_a_document_from_another_property_list_is_refused(): void
    {
        $alien = PropertyRequiredDocument::create([
            'property_type' => 'Terreno',
            'order' => 1,
            'title' => 'Certidão de Teor Matricial',
            'is_required' => true,
        ]);

        $this->upload($alien)->assertNotFound();
        $this->assertSame(0, Document::where('property_required_document_id', $alien->id)->count());
    }

    public function test_a_stranger_cannot_upload_or_delete(): void
    {
        $this->upload($this->checklist()->first(), $this->userWithRole('Consultant'))->assertNotFound();

        $this->upload($this->checklist()->first());
        $document = Document::whereNotNull('property_required_document_id')->sole();

        $this->actingAs($this->userWithRole('OperationsDirector'))
            ->delete(route('real-estate.process.delete-property-document', ['id' => $this->process->id, 'documentId' => $document->id]))
            ->assertForbidden();
    }

    public function test_deleting_removes_the_row_and_the_file(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);
        $document = Document::where('property_required_document_id', $item->id)->sole();

        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-property-document', ['id' => $this->process->id, 'documentId' => $document->id]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
        Storage::disk(DocumentStorageService::DISK)->assertMissing($document->path);
    }

    public function test_only_pdf_and_images_are_accepted(): void
    {
        $item = $this->checklist()->first();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-property-document', ['id' => $this->process->id]),
            ['property_required_document_id' => $item->id, 'file' => UploadedFile::fake()->create('notas.docx', 10)]
        )->assertSessionHasErrors('file');

        $this->assertSame(0, Document::whereNotNull('property_required_document_id')->count());
    }

    public function test_the_checklist_is_complete_only_when_every_mandatory_line_has_a_file(): void
    {
        $this->assertFalse($this->process->fresh()->propertyDocumentsComplete());

        foreach ($this->checklist() as $item) {
            $this->upload($item);
        }

        $this->assertTrue($this->process->fresh()->propertyDocumentsComplete());
    }

    public function test_optional_lines_do_not_block_completeness(): void
    {
        $optional = $this->checklist()->last();
        $optional->update(['is_required' => false]);

        foreach ($this->checklist()->where('is_required', true) as $item) {
            $this->upload($item);
        }

        $fresh = $this->process->fresh();
        $this->assertTrue($fresh->propertyDocumentsComplete());
        $this->assertSame(0, $fresh->propertyDocumentsMissingCount());
    }

    public function test_an_empty_checklist_never_counts_as_complete(): void
    {
        PropertyRequiredDocument::query()->delete();

        $this->assertFalse($this->process->fresh()->propertyDocumentsComplete());
    }

    public function test_a_list_where_everything_is_optional_never_counts_as_complete(): void
    {
        PropertyRequiredDocument::query()->update(['is_required' => false]);

        $this->assertFalse($this->process->fresh()->propertyDocumentsComplete());
    }
}
