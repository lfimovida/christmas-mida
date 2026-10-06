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

    /** Carrega um ficheiro para a linha genérica com este título. */
    private function uploadTitled(string $title)
    {
        $item = PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)
            ->get()
            ->first(fn (PropertyRequiredDocument $r) => $r->title === $title)
            ?? PropertyRequiredDocument::create([
                'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
                'order' => 99,
                'title' => $title,
                'is_required' => false,
            ]);

        return $this->upload($item);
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

    public function test_uploading_again_adds_a_file_and_replaces_nothing(): void
    {
        // LF-100383 — several files per row, as in credit.
        $item = $this->checklist()->first();
        $this->upload($item);
        $first = Document::where('property_required_document_id', $item->id)->sole();

        $this->upload($item)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('documents', ['id' => $first->id]);
        Storage::disk(DocumentStorageService::DISK)->assertExists($first->path);
        $this->assertSame(2, Document::where('property_required_document_id', $item->id)->count());
        $row = $this->process->fresh()->propertyDocumentChecklist()->firstWhere('id', $item->id);
        $this->assertCount(2, $row['files']);
        $this->assertTrue(collect($row['files'])->every(fn (array $f) => $f['staff_upload'] && $f['status'] === 'approved'));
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
        $this->assertFalse($this->coversEveryRequiredRow($this->process->fresh()));

        foreach ($this->checklist() as $item) {
            $this->upload($item);
        }

        $this->assertTrue($this->coversEveryRequiredRow($this->process->fresh()));
    }

    public function test_optional_lines_do_not_block_completeness(): void
    {
        $optional = $this->checklist()->last();
        $optional->update(['is_required' => false]);

        foreach ($this->checklist()->where('is_required', true) as $item) {
            $this->upload($item);
        }

        $fresh = $this->process->fresh();
        $this->assertTrue($this->coversEveryRequiredRow($fresh));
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

    // ------------------------------------------------------------------- M1
    // Configurar a checklist não pode apagar trabalho já entregue.

    public function test_a_new_per_type_list_does_not_lose_what_was_already_delivered(): void
    {
        foreach ($this->checklist() as $item) {
            $this->upload($item);
        }
        $this->assertTrue($this->coversEveryRequiredRow($this->process->fresh()));

        // Alguém cria, no backoffice, uma lista própria para este tipo de imóvel
        // com OS MESMOS documentos. Os ids são novos.
        foreach (PropertyRequiredDocument::INITIAL_LIST as $i => $doc) {
            PropertyRequiredDocument::create([
                'property_type' => $this->process->house->property_type,
                'order' => $i + 1,
                'title' => $doc['title'],
                'is_required' => true,
            ]);
        }

        $fresh = $this->process->fresh();
        $checklist = $fresh->propertyDocumentChecklist();

        // Nenhuma linha fica por preencher e a etapa NÃO volta a incompleta.
        $this->assertSame(6, $checklist->count());
        $this->assertSame(0, $checklist->filter(fn (array $r) => $r['document'] === null)->count());
        $this->assertTrue($this->coversEveryRequiredRow($fresh));
        $this->assertSame(0, $fresh->propertyDocumentsMissingCount());
        // E diz de onde veio, em vez de fingir que sempre esteve ali.
        $this->assertSame(
            PropertyRequiredDocument::GENERIC_TYPE,
            $checklist->first()['delivered_under']
        );
    }

    public function test_a_document_the_new_list_no_longer_asks_for_stays_visible(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);

        // A lista nova deste tipo de imóvel não pede a caderneta.
        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 1,
            'title' => 'Certidão de Infraestruturas',
            'is_required' => true,
        ]);

        $checklist = $this->process->fresh()->propertyDocumentChecklist();

        $this->assertSame(2, $checklist->count());
        $entregue = $checklist->firstWhere('applies_now', false);
        $this->assertNotNull($entregue, 'O documento entregue tem de continuar visível.');
        $this->assertSame($item->title, $entregue['title']);
        $this->assertNotNull($entregue['document']);
        // Visível, mas fora da contagem: a L&F decidiu que já não é pedido.
        $this->assertFalse($entregue['is_required']);
        $this->assertSame(1, $this->process->fresh()->propertyDocumentsMissingCount());
    }

    public function test_changing_the_property_type_does_not_hide_delivered_documents(): void
    {
        foreach ($this->checklist() as $item) {
            $this->upload($item);
        }

        PropertyRequiredDocument::create([
            'property_type' => 'Terreno',
            'order' => 1,
            'title' => 'Caderneta Predial',
            'is_required' => true,
        ]);
        $this->process->house->update(['property_type' => 'Terreno']);

        $fresh = $this->process->fresh();
        $checklist = $fresh->propertyDocumentChecklist();

        // A caderneta preenche-se pelo título; as outras cinco ficam visíveis.
        $this->assertNotNull($checklist->firstWhere('title', 'Caderneta Predial')['document']);
        $this->assertSame(5, $checklist->where('applies_now', false)->count());
        $this->assertTrue($this->coversEveryRequiredRow($fresh));
    }

    public function test_the_delivered_rows_carry_the_authorised_url_too(): void
    {
        $item = $this->checklist()->first();
        $this->upload($item);
        $document = Document::where('property_required_document_id', $item->id)->sole();

        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 1,
            'title' => 'Certidão de Infraestruturas',
            'is_required' => true,
        ]);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.property_documents.1.applies_now', false)
                ->where('process.property_documents.1.document.url', route('documents.view', ['id' => $document->id])));
    }

    // ------------------------------------------------------------------- M2

    public function test_the_initial_list_warning_stops_once_the_list_is_edited(): void
    {
        $this->assertTrue(PropertyRequiredDocument::listIsUntouched());

        PropertyRequiredDocument::forType(PropertyRequiredDocument::GENERIC_TYPE)->first()
            ->update(['title' => 'Caderneta Predial atualizada']);

        $this->assertFalse(PropertyRequiredDocument::listIsUntouched());
    }

    public function test_creating_a_per_type_list_also_ends_the_initial_warning(): void
    {
        PropertyRequiredDocument::create([
            'property_type' => 'Terreno',
            'order' => 1,
            'title' => 'Certidão de Teor Matricial',
            'is_required' => true,
        ]);

        $this->assertFalse(PropertyRequiredDocument::listIsUntouched());
    }

    // ------------------------------------------------------------------- H2
    // Um ficheiro preenche NO MÁXIMO uma linha. É invariante, não coincidência.

    public function test_one_file_can_never_satisfy_two_rows(): void
    {
        // Duas linhas com a MESMA chave de título na lista que se aplica. É um
        // erro de configuração — o ecrã já o recusa —, mas o que não pode
        // acontecer é esse erro virar uma checklist completa em falso e um
        // processo no marketing com documentos por entregar.
        PropertyRequiredDocument::query()->delete();
        $a = PropertyRequiredDocument::create([
            'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
            'order' => 1, 'title' => 'Caderneta Predial', 'is_required' => true,
        ]);
        PropertyRequiredDocument::create([
            'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
            'order' => 2, 'title' => 'Caderneta  Predial', 'is_required' => true,
        ]);

        $this->upload($a);

        $fresh = $this->process->fresh();
        $checklist = $fresh->propertyDocumentChecklist();

        // Um ficheiro, uma linha preenchida — nunca duas.
        $this->assertSame(1, $checklist->filter(fn (array $r) => $r['document'] !== null)->count());
        $this->assertFalse($this->coversEveryRequiredRow($fresh));
        $this->assertSame(1, $fresh->propertyDocumentsMissingCount());
    }

    public function test_one_orphan_file_fills_one_row_even_with_repeated_titles(): void
    {
        // O mesmo, mas pelo caminho do cruzamento por título: o ficheiro foi
        // entregue numa lista antiga e a nova tem duas linhas equivalentes.
        $item = $this->checklist()->first();
        $this->upload($item);

        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 1, 'title' => 'Caderneta Predial', 'is_required' => true,
        ]);
        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 2, 'title' => 'CADERNETA  PREDIAL', 'is_required' => true,
        ]);

        $fresh = $this->process->fresh();
        $checklist = $fresh->propertyDocumentChecklist();

        $filled = $checklist->where('applies_now', true)->filter(fn (array $r) => $r['document'] !== null);
        $this->assertSame(1, $filled->count(), 'um ficheiro não pode preencher duas linhas');
        $this->assertFalse($this->coversEveryRequiredRow($fresh));
    }

    public function test_two_files_fill_two_rows(): void
    {
        // O contrapeso: consumir não pode roubar ficheiros a quem tem direito.
        PropertyRequiredDocument::query()->delete();
        $a = PropertyRequiredDocument::create([
            'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
            'order' => 1, 'title' => 'Caderneta Predial', 'is_required' => true,
        ]);
        $b = PropertyRequiredDocument::create([
            'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
            'order' => 2, 'title' => 'Certidão Permanente', 'is_required' => true,
        ]);

        $this->upload($a);
        $this->upload($b);

        $fresh = $this->process->fresh();
        $this->assertSame(2, $fresh->propertyDocumentChecklist()->filter(fn (array $r) => $r['document'] !== null)->count());
        $this->assertTrue($this->coversEveryRequiredRow($fresh));
    }

    public function test_the_backoffice_refuses_titles_that_differ_only_by_spacing(): void
    {
        // A mesma pergunta — «são o mesmo título?» — tem de ter a mesma
        // resposta no guarda e no cruzamento. Foi terem sido duas que abriu o H2.
        $ceo = $this->userWithRole('CEO');

        $this->actingAs($ceo)->post(route('admin.required-documents.update'), [
            'list' => 'property',
            'type' => PropertyRequiredDocument::GENERIC_TYPE,
            'items' => [
                ['id' => null, 'title' => 'Caderneta Predial', 'subtitle' => null, 'is_required' => true],
                ['id' => null, 'title' => 'Caderneta  Predial', 'subtitle' => null, 'is_required' => true],
            ],
        ])->assertSessionHasErrors('items');
    }

    public function test_the_title_key_is_the_same_question_everywhere(): void
    {
        $this->assertSame(
            PropertyRequiredDocument::titleKey('Caderneta  Predial'),
            PropertyRequiredDocument::titleKey('  caderneta predial ')
        );

        // Acentos NÃO dobram: o erro por defeito é o seguro.
        $this->assertNotSame(
            PropertyRequiredDocument::titleKey('Certidão'),
            PropertyRequiredDocument::titleKey('Certidao')
        );
    }

    public function test_a_near_identical_title_is_flagged_not_matched(): void
    {
        // Entrega-se com a lista genérica a valer...
        $this->upload($this->checklist()->first());          // Caderneta Predial
        $this->uploadTitled('Certidão Permanente');

        // ...e só depois nasce a lista própria deste tipo de imóvel, que pede o
        // mesmo documento SEM acento. Não se cruza — mas quem olha tem de ver a
        // parecença, senão o proprietário entrega duas vezes.
        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 1, 'title' => 'Caderneta Predial ', 'is_required' => true,
        ]);
        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 2, 'title' => 'Certidao Permanente', 'is_required' => true,
        ]);

        $checklist = $this->process->fresh()->propertyDocumentChecklist();
        $extra = $checklist->firstWhere('title', 'Certidão Permanente');

        $this->assertNotNull($extra);
        $this->assertFalse($extra['applies_now'], 'títulos com acentos diferentes não se cruzam');
        $this->assertSame('Certidao Permanente', $extra['near_match_title'], 'mas a parecença é assinalada');
    }

    /**
     * Every required row has an approved file and nothing waits: what used to
     * be «complete». Since LF-100383 only «Concluir e aprovar» makes the round
     * complete, so these coverage rules are read from the closing button.
     */
    private function coversEveryRequiredRow(\App\Models\RealEstateProcess $process): bool
    {
        return $process->propertyDocumentsValidationSummary()['ready'] === 'approve';
    }
}
