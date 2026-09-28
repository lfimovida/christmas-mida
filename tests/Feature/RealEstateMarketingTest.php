<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\HouseImage;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\RealEstateListingTextWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Marketing do imóvel — LF-100242 (ecrã 51 do XD).
 *
 * Fotografias editáveis a partir do processo, texto do anúncio escrito pela
 * Mida ou pelo consultor, material de marketing, e «Pilotar o Drone» apenas
 * como «Brevemente».
 */
class RealEstateMarketingTest extends TestCase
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
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Marketing do Imóvel']);
        $this->signRgpd($this->process);
        $this->registerContract($this->process);
    }

    public function test_photos_can_be_added_and_removed_from_the_process(): void
    {
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-house-images', ['id' => $this->process->id]),
            ['images' => [UploadedFile::fake()->image('sala.jpg'), UploadedFile::fake()->image('cozinha.jpg')]]
        )->assertSessionHasNoErrors();

        $this->assertSame(2, HouseImage::where('house_id', $this->process->house_id)->count());

        $image = HouseImage::where('house_id', $this->process->house_id)->first();
        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-house-image', ['id' => $this->process->id, 'imageId' => $image->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, HouseImage::where('house_id', $this->process->house_id)->count());
    }

    /**
     * LF-1422. An SVG is XML that can carry a <script>, and these files go to
     * the PUBLIC disk: Apache serves them off our own origin, unauthenticated,
     * as image/svg+xml. Laravel's `image` rule allows svg (and gif and bmp),
     * so the rule used to accept exactly the one format that turns an upload
     * into stored XSS — while the error message promised JPG/PNG/WEBP.
     *
     * The legitimate half of this test matters as much as the SVG half: a
     * rule so tight that nothing gets through would pass the rejection
     * assertion and break the feature.
     */
    public function test_a_scriptable_image_format_is_rejected_as_a_photo(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-house-images', ['id' => $this->process->id]),
            ['images' => [UploadedFile::fake()->createWithContent('planta.svg', $svg)]]
        )->assertSessionHasErrors('images.0');

        $this->assertSame(0, HouseImage::where('house_id', $this->process->house_id)->count());

        // And the formats the message promises still go through.
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-house-images', ['id' => $this->process->id]),
            ['images' => [UploadedFile::fake()->image('fachada.png'), UploadedFile::fake()->image('sala.jpg')]]
        )->assertSessionHasNoErrors();

        $this->assertSame(2, HouseImage::where('house_id', $this->process->house_id)->count());
    }

    public function test_a_photo_of_another_house_cannot_be_deleted_through_this_process(): void
    {
        $other = $this->makeHouse();
        $alien = HouseImage::create(['house_id' => $other->id, 'image_path' => '/storage/houses/x.jpg', 'order' => 0]);

        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-house-image', ['id' => $this->process->id, 'imageId' => $alien->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('house_images', ['id' => $alien->id]);
    }

    public function test_the_consultant_can_write_and_save_the_listing_text(): void
    {
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-marketing-text', ['id' => $this->process->id]),
            ['listing_text' => 'Moradia T3 em Vila Real, com boa exposição solar.', 'listing_text_source' => 'consultor']
        )->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertSame('Moradia T3 em Vila Real, com boa exposição solar.', $fresh->marketing_listing_text);
        $this->assertSame('consultor', $fresh->marketing_listing_text_source);
        $this->assertSame($this->consultant->id, $fresh->marketing_listing_text_updated_by);
        $this->assertNotNull($fresh->marketing_listing_text_updated_at);
    }

    public function test_clearing_the_text_clears_its_provenance_too(): void
    {
        $this->process->forceFill([
            'marketing_listing_text' => 'texto',
            'marketing_listing_text_source' => 'mida',
            'marketing_listing_text_updated_by' => $this->consultant->id,
            'marketing_listing_text_updated_at' => now(),
        ])->save();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-marketing-text', ['id' => $this->process->id]),
            ['listing_text' => '   ', 'listing_text_source' => 'consultor']
        )->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertNull($fresh->marketing_listing_text);
        $this->assertNull($fresh->marketing_listing_text_source);
        $this->assertNull($fresh->marketing_listing_text_updated_by);
    }

    public function test_mida_returns_a_draft_and_never_saves_it_by_herself(): void
    {
        $this->app->bind(MidaProvider::class, fn () => new FakeListingProvider('Moradia T3 em Vila Real, com 108 m2.'));

        $this->actingAs($this->consultant)
            ->postJson(route('real-estate.process.generate-marketing-text', ['id' => $this->process->id]))
            ->assertOk()
            ->assertJson(['success' => true, 'draft' => 'Moradia T3 em Vila Real, com 108 m2.']);

        // O rascunho não é guardado: quem decide é o consultor.
        $this->assertNull($this->process->fresh()->marketing_listing_text);
    }

    public function test_a_draft_cut_short_by_the_token_limit_is_refused(): void
    {
        $this->app->bind(MidaProvider::class, fn () => new FakeListingProvider('Moradia T3 em Vila Real, com', 'length'));

        $this->actingAs($this->consultant)
            ->postJson(route('real-estate.process.generate-marketing-text', ['id' => $this->process->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('listing_text');
    }

    public function test_the_prompt_carries_the_delivered_document_titles_but_not_the_files(): void
    {
        $item = PropertyRequiredDocument::forProperty($this->process->house)->first();
        Document::create([
            'name' => 'caderneta-predial.pdf',
            'path' => 'real-estate-processes/' . $this->process->id . '/documentos-imovel/1.pdf',
            'size' => 10,
            'url' => '',
            'is_public' => false,
            'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $this->process->id,
            'property_required_document_id' => $item->id,
            'created_by' => $this->consultant->id,
            // A consultant upload counts straight away (only what the owner
            // sends waits for validation) — as the controller stores it.
            'review_status' => 'approved',
        ]);

        $writer = new RealEstateListingTextWriter(new FakeListingProvider('x'));
        $prompt = $writer->userPrompt($this->process->fresh());

        $this->assertStringContainsString($item->title, $prompt);
        // O nome do ficheiro e o caminho no disco não têm que ir num prompt.
        $this->assertStringNotContainsString('caderneta-predial.pdf', $prompt);
        $this->assertStringNotContainsString('real-estate-processes/', $prompt);
        // Nem os dados do proprietário.
        $this->assertStringNotContainsString($this->process->owner_name, $prompt);
        $this->assertStringNotContainsString((string) $this->process->owner_email, $prompt);
    }

    public function test_marketing_material_lands_on_the_private_disk(): void
    {
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-marketing-material', ['id' => $this->process->id]),
            ['file' => UploadedFile::fake()->create('flyer.pdf', 30, 'application/pdf')]
        )->assertSessionHasNoErrors();

        $document = Document::where('document_type', RealEstateProcess::MARKETING_DOCUMENT_TYPE)->sole();
        $this->assertFalse((bool) $document->is_public);
        Storage::disk(DocumentStorageService::DISK)->assertExists($document->path);

        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-marketing-material', ['id' => $this->process->id, 'documentId' => $document->id]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
    }

    public function test_the_detail_offers_marketing_and_keeps_the_drone_switched_off(): void
    {
        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.marketing.drone_available', false)
                ->where('permissions.canManageMarketing', true)
                ->has('process.marketing.images')
                ->has('process.marketing.materials'));
    }

    // ------------------------------------------------------------------- M3
    // O marketing só abre depois do RGPD e do contrato: as fotografias do
    // anúncio são públicas, e carregá-las é publicá-las.

    private function lockedProcess(): RealEstateProcess
    {
        // Sem RGPD assinado nem contrato registado — o portão fechado.
        return $this->makeProcess($this->consultant);
    }

    public function test_photos_are_refused_while_the_gate_is_closed(): void
    {
        $process = $this->lockedProcess();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-house-images', ['id' => $process->id]),
            ['images' => [UploadedFile::fake()->image('sala.jpg')]]
        )->assertSessionHasErrors('marketing');

        $this->assertSame(0, HouseImage::where('house_id', $process->house_id)->count());
    }

    public function test_the_listing_text_the_mida_draft_and_the_material_are_refused_too(): void
    {
        $process = $this->lockedProcess();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-marketing-text', ['id' => $process->id]),
            ['listing_text' => 'Moradia T3', 'listing_text_source' => 'consultor']
        )->assertSessionHasErrors('marketing');

        $this->app->bind(MidaProvider::class, fn () => new FakeListingProvider('texto'));
        $this->actingAs($this->consultant)
            ->postJson(route('real-estate.process.generate-marketing-text', ['id' => $process->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('marketing');

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-marketing-material', ['id' => $process->id]),
            ['file' => UploadedFile::fake()->create('flyer.pdf', 10, 'application/pdf')]
        )->assertSessionHasErrors('marketing');

        $this->assertNull($process->fresh()->marketing_listing_text);
        $this->assertSame(0, Document::where('document_type', RealEstateProcess::MARKETING_DOCUMENT_TYPE)->count());
    }

    public function test_taking_a_photo_down_is_never_blocked_by_the_gate(): void
    {
        // Uma fotografia que entrou antes (ou por outro caminho) tem de poder
        // sair sempre — com mais razão por ser pública.
        $process = $this->lockedProcess();
        $image = HouseImage::create(['house_id' => $process->house_id, 'image_path' => '/storage/houses/x.jpg', 'order' => 0]);

        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-house-image', ['id' => $process->id, 'imageId' => $image->id]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('house_images', ['id' => $image->id]);
    }

    public function test_the_gate_opening_unlocks_the_marketing(): void
    {
        $process = $this->lockedProcess();
        $this->signRgpd($process);
        $this->registerContract($process);

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-house-images', ['id' => $process->id]),
            ['images' => [UploadedFile::fake()->image('sala.jpg')]]
        )->assertSessionHasNoErrors();

        $this->assertSame(1, HouseImage::where('house_id', $process->house_id)->count());
    }

    public function test_the_detail_says_why_the_marketing_is_closed(): void
    {
        $process = $this->lockedProcess();

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->assertInertia(fn ($page) => $page
                ->whereNot('process.marketing.locked_reason', null));

        // E aberto quando o portão abre.
        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.marketing.locked_reason', null));
    }

    public function test_taking_the_listing_text_down_is_never_blocked_by_the_gate(): void
    {
        // Mesmo raciocínio dos botões de remover: o portão trava escrever,
        // nunca apagar. Guardar texto vazio é como se tira o texto do ar.
        $process = $this->lockedProcess();
        $process->forceFill([
            'marketing_listing_text' => 'Texto que entrou antes de o portão fechar.',
            'marketing_listing_text_source' => 'consultor',
            'marketing_listing_text_updated_by' => $this->consultant->id,
            'marketing_listing_text_updated_at' => now(),
        ])->save();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-marketing-text', ['id' => $process->id]),
            ['listing_text' => '   ', 'listing_text_source' => 'consultor']
        )->assertSessionHasNoErrors();

        $this->assertNull($process->fresh()->marketing_listing_text);

        // Mas voltar a escrever continua travado.
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-marketing-text', ['id' => $process->id]),
            ['listing_text' => 'Texto novo', 'listing_text_source' => 'consultor']
        )->assertSessionHasErrors('marketing');
    }

    public function test_the_prompt_lists_every_delivered_document_even_the_unlisted_ones(): void
    {
        // CONTRATO (M1/LOW): «entregues» quer dizer tudo o que o proprietário
        // entregou, incluindo o que a checklist atual já não pede. A frase
        // continua verdadeira e é o que interessa a quem escreve o anúncio.
        $item = PropertyRequiredDocument::forProperty($this->process->house)->first();
        Document::create([
            'name' => 'certificado.pdf',
            'path' => 'real-estate-processes/' . $this->process->id . '/documentos-imovel/9.pdf',
            'size' => 10,
            'url' => '',
            'is_public' => false,
            'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $this->process->id,
            'property_required_document_id' => $item->id,
            'created_by' => $this->consultant->id,
            // A consultant upload counts straight away (only what the owner
            // sends waits for validation) — as the controller stores it.
            'review_status' => 'approved',
        ]);

        // A lista deste tipo de imóvel deixa de pedir esse documento.
        PropertyRequiredDocument::create([
            'property_type' => $this->process->house->property_type,
            'order' => 1,
            'title' => 'Certidão de Infraestruturas',
            'is_required' => true,
        ]);

        $writer = new RealEstateListingTextWriter(new FakeListingProvider('x'));
        $prompt = $writer->userPrompt($this->process->fresh());

        $this->assertStringContainsString($item->title, $prompt);
        $this->assertStringNotContainsString('certificado.pdf', $prompt);
    }

    public function test_a_stranger_cannot_touch_the_marketing(): void
    {
        $this->actingAs($this->userWithRole('Consultant'))->post(
            route('real-estate.process.save-marketing-text', ['id' => $this->process->id]),
            ['listing_text' => 'intruso', 'listing_text_source' => 'consultor']
        )->assertNotFound();

        $this->actingAs($this->userWithRole('OperationsDirector'))->post(
            route('real-estate.process.save-marketing-text', ['id' => $this->process->id]),
            ['listing_text' => 'direção não mexe', 'listing_text_source' => 'consultor']
        )->assertForbidden();
    }
}

/** Provider de mentira: devolve o texto que lhe derem, sem falar com a Azure. */
class FakeListingProvider implements MidaProvider
{
    public function __construct(private string $content, private string $finishReason = 'stop')
    {
    }

    public function chat(array $messages, array $tools = []): array
    {
        return [
            'content' => $this->content,
            'tool_calls' => [],
            'finish_reason' => $this->finishReason,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
        ];
    }

    public function name(): string
    {
        return 'fake';
    }
}
