<?php

namespace Tests\Feature;

use App\Models\HouseImage;
use App\Models\RealEstateFlyer;
use App\Models\RealEstateProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Flyers — LF-100243.
 *
 * Três modelos que nascem preenchidos a partir do imóvel, com o consultor a
 * editar o criativo por cima (André, 22/09).
 *
 * O teste que mais interessa é o da **comparação**: o flyer guarda uma
 * fotografia dos dados do imóvel ao gravar, e o ecrã diz o que mudou desde
 * então em vez de prometer que está actualizado.
 *
 * O que o segura estruturalmente é
 * `test_the_stored_snapshot_is_exactly_what_snapshot_of_returns`: o que ficou
 * gravado é, byte a byte, o que `snapshotOf()` devolve para o mesmo imóvel.
 * Escrita e comparação saem dessa função **uma só vez** — se fossem duas,
 * podiam concordar por acaso hoje e discordar no dia em que interessasse, que
 * foi exactamente o H2 da F3.
 */
class RealEstateFlyerTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
    }

    private function openProcess(): RealEstateProcess
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);

        return $process->fresh();
    }

    private function createFlyer(RealEstateProcess $process, string $template = 'classico'): RealEstateFlyer
    {
        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-flyer', ['id' => $process->id]), ['template' => $template])
            ->assertSessionHasNoErrors();

        return $process->flyers()->latest('id')->firstOrFail();
    }

    // ------------------------------------------------------ preenchimento

    public function test_a_new_flyer_is_born_filled_from_the_property(): void
    {
        $process = $this->openProcess();
        $house = $process->house;

        $flyer = $this->createFlyer($process);
        $fields = $flyer->fields;

        $this->assertSame('Vende-se', $fields['kicker']);
        $this->assertSame('240.000 €', $fields['price_label']);
        $this->assertStringContainsString($house->city, $fields['location_label']);
        $this->assertSame($process->assignee->name, $fields['contact_name']);

        // As características vêm do imóvel, não de um texto fixo.
        $labels = array_column($fields['specs'], 'label');
        $this->assertContains('Tipologia', $labels);
        $this->assertContains('Área bruta', $labels);
        $this->assertContains('Quartos', $labels);
    }

    public function test_an_arrendamento_flyer_says_arrenda_se(): void
    {
        $process = $this->openProcess();
        $process->house->update(['listing_type' => 'rent']);

        $this->assertSame('Arrenda-se', $this->createFlyer($process)->fields['kicker']);
    }

    public function test_the_flyer_text_starts_from_the_listing_text_the_marketing_card_already_holds(): void
    {
        $process = $this->openProcess();
        $process->forceFill(['marketing_listing_text' => 'Moradia com vista sobre o vale.'])->save();

        $this->assertSame('Moradia com vista sobre o vale.', $this->createFlyer($process->fresh())->fields['body']);
    }

    public function test_the_first_photo_becomes_the_hero(): void
    {
        $process = $this->openProcess();
        $first = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);
        HouseImage::storeFor($process->house, UploadedFile::fake()->image('b.jpg'), 1);

        $this->assertSame($first->id, $this->createFlyer($process)->hero_house_image_id);
    }

    /**
     * Um terreno não leva «Quartos 0 / Casas de banho 0».
     *
     * Não ter quartos não é uma característica do imóvel, é a ausência de uma —
     * e impressa num flyer lê-se como defeito a quem o recebe.
     */
    public function test_a_plot_does_not_advertise_zero_bedrooms(): void
    {
        $process = $this->openProcess();
        $process->house->update([
            'property_type' => 'Terreno', 'bedrooms' => 0, 'bathrooms' => 0, 'area' => 1200,
        ]);

        $labels = array_column($this->createFlyer($process->fresh())->fields['specs'], 'label');

        $this->assertNotContains('Quartos', $labels);
        $this->assertNotContains('Casas de banho', $labels);
        // …e o que o terreno tem continua lá.
        $this->assertContains('Tipologia', $labels);
        $this->assertContains('Área bruta', $labels);
    }

    /**
     * Um imóvel sem preço não sai com «0 €» em destaque.
     *
     * É o mesmo defeito dos quartos, uma casa mais visível: `houses.price` é
     * NOT NULL, por isso o `?? 'Sob consulta'` encostado ao `formatPrice()`
     * era código morto e um terreno por orçamentar ia para o papel com «0 €»
     * como preço de destaque, para as mãos de um comprador.
     */
    public function test_a_property_with_no_price_says_sob_consulta_instead_of_zero(): void
    {
        $process = $this->openProcess();
        $process->house->update(['price' => 0, 'area' => 0]);

        $fields = $this->createFlyer($process->fresh())->fields;

        $this->assertSame('Sob consulta', $fields['price_label']);
        $this->assertStringNotContainsString('0 €', $fields['price_label']);
        // E a área a zero também não vira uma característica.
        $this->assertNotContains('Área bruta', array_column($fields['specs'], 'label'));
    }

    /** O controlo positivo: com preço, o preço aparece. */
    public function test_a_property_with_a_price_still_shows_it(): void
    {
        $process = $this->openProcess();

        $this->assertSame('240.000 €', $this->createFlyer($process)->fields['price_label']);
    }

    public function test_three_templates_and_no_more(): void
    {
        $process = $this->openProcess();

        $this->assertSame(['classico', 'moderno', 'minimal'], RealEstateFlyer::TEMPLATES);

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-flyer', ['id' => $process->id]), ['template' => 'inventado'])
            ->assertSessionHasErrors('template');
    }

    public function test_a_process_without_a_property_cannot_have_a_flyer(): void
    {
        $process = $this->openProcess();
        $process->forceFill(['house_id' => null])->save();

        $this->actingAs($process->assignee)
            ->post(route('real-estate.process.store-flyer', ['id' => $process->id]), ['template' => 'classico'])
            ->assertSessionHasErrors('template');
    }

    /**
     * A descrição de cada modelo é o que o consultor lê para o escolher, por
     * isso não pode prometer o que o desenho não faz: a do Minimal dizia «tira
     * de fotografias» e o flyer tem uma só — a que o consultor escolheu.
     */
    public function test_no_template_description_promises_a_photo_strip(): void
    {
        foreach (RealEstateFlyer::TEMPLATE_DESCRIPTIONS as $template => $description) {
            $this->assertStringNotContainsString(
                'tira de fotografias',
                mb_strtolower($description),
                "O modelo «{$template}» promete uma tira de fotografias; o flyer leva uma fotografia só."
            );
        }
    }

    // --------------------------------------------------- edição do criativo

    public function test_the_consultant_edits_the_creative_over_the_top(): void
    {
        $process = $this->openProcess();
        $photo = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);
        $other = HouseImage::storeFor($process->house, UploadedFile::fake()->image('b.jpg'), 1);
        $flyer = $this->createFlyer($process);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]), [
                'template' => 'moderno',
                'hero_house_image_id' => $other->id,
                'kicker' => 'Oportunidade',
                'headline' => 'A casa dos teus sonhos',
                'price_label' => '229.000 €',
                'location_label' => 'Vila Real',
                'body' => 'Texto escrito pelo consultor.',
                'cta' => 'Liga já.',
                'contact_name' => 'Ana',
                'contact_phone' => '912000000',
                'contact_email' => 'ana@example.test',
                'specs' => [['label' => 'Garagem', 'value' => '2 carros']],
            ])
            ->assertSessionHasNoErrors();

        $flyer->refresh();
        $this->assertSame('moderno', $flyer->template);
        $this->assertSame($other->id, $flyer->hero_house_image_id);
        $this->assertSame('A casa dos teus sonhos', $flyer->fields['headline']);
        $this->assertSame([['label' => 'Garagem', 'value' => '2 carros']], $flyer->fields['specs']);
        // O preço do criativo é do consultor: não volta a ser sobreposto pelo
        // preço do imóvel.
        $this->assertSame('229.000 €', $flyer->fields['price_label']);
        $this->assertNotSame($photo->id, $flyer->hero_house_image_id);
    }

    /** Uma fotografia de outra casa não entra neste flyer. */
    public function test_a_photo_from_another_property_is_refused(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);
        $alien = HouseImage::storeFor($this->makeHouse(), UploadedFile::fake()->image('x.jpg'), 0);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]),
                ['template' => 'classico', 'hero_house_image_id' => $alien->id])
            ->assertSessionHasErrors('hero_house_image_id');
    }

    public function test_empty_spec_rows_are_dropped_rather_than_stored(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]), [
                'template' => 'classico',
                'specs' => [['label' => '', 'value' => ''], ['label' => 'Garagem', 'value' => 'Sim']],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([['label' => 'Garagem', 'value' => 'Sim']], $flyer->fresh()->fields['specs']);
    }

    // ----------------------------- o flyer diz o que mudou, não promete nada

    public function test_a_fresh_flyer_reports_no_changes(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);

        $this->assertSame([], $flyer->changesSinceSnapshot($process->house));
    }

    public function test_a_price_change_shows_up_as_a_change_with_both_values(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);

        $process->house->update(['price' => 219000]);

        $changes = $flyer->fresh()->changesSinceSnapshot($process->house->fresh());

        $this->assertCount(1, $changes);
        $this->assertSame('Preço', $changes[0]['label']);
        $this->assertSame('240.000 €', $changes[0]['before']);
        $this->assertSame('219.000 €', $changes[0]['after']);
    }

    /** E a frase chega ao ecrã. */
    /**
     * A flyer nobody has edited says who created it, not «Editado por» — and
     * the first real edit is what makes it say «Editado por».
     */
    public function test_a_new_flyer_has_no_editor_until_someone_edits_it(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);

        $this->assertSame($process->assignee->id, $flyer->created_by);
        $this->assertNull($flyer->updated_by);

        $payload = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['flyers'][0];
        $this->assertSame($process->assignee->name, $payload['created_by']);
        $this->assertNull($payload['updated_by']);

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]),
                ['template' => 'classico'] + $flyer->fields)
            ->assertSessionHasNoErrors();

        $this->assertSame($process->assignee->id, $flyer->fresh()->updated_by);
    }

    public function test_the_detail_carries_the_change_list(): void
    {
        $process = $this->openProcess();
        $this->createFlyer($process);
        $process->house->update(['price' => 219000, 'bedrooms' => 4]);

        $flyers = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['flyers'];

        $this->assertCount(2, $flyers[0]['changes']);
        $this->assertSame(['Preço', 'Quartos'], array_column($flyers[0]['changes'], 'label'));
    }

    /** Gravar volta a acertar a comparação — e não há outra maneira de a calar. */
    public function test_saving_the_flyer_resets_the_comparison(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);
        $process->house->update(['price' => 219000]);
        $this->assertNotSame([], $flyer->fresh()->changesSinceSnapshot($process->house->fresh()));

        $this->actingAs($process->assignee)
            ->patch(route('real-estate.process.update-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]),
                ['template' => 'classico', 'price_label' => '219.000 €'])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $flyer->fresh()->changesSinceSnapshot($process->house->fresh()));
    }

    /**
     * A fotografia dos dados e o lado «agora» da comparação saem da MESMA
     * função. Se fossem duas, podiam concordar por acaso; aqui prova-se que é
     * uma só, comparando o que ficou gravado com o que `snapshotOf` devolve
     * para o mesmo imóvel.
     */
    public function test_the_stored_snapshot_is_exactly_what_snapshot_of_returns(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);

        $this->assertSame(
            RealEstateFlyer::snapshotOf($process->house),
            $flyer->source_snapshot
        );
    }

    // ---------------------------------- a fotografia escolhida desapareceu

    public function test_deleting_the_hero_photo_does_not_delete_the_flyer_and_the_screen_says_what_it_knows(): void
    {
        $process = $this->openProcess();
        $photo = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);
        $flyer = $this->createFlyer($process);
        $this->assertSame($photo->id, $flyer->hero_house_image_id);

        $photo->deleteWithFile();

        $payload = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['flyers'][0];

        $this->assertDatabaseHas('real_estate_flyers', ['id' => $flyer->id]);
        $this->assertNull($payload['hero_src']);
        // Era a única fotografia do imóvel: o ecrã manda carregar fotografias,
        // e NÃO afirma que «a escolhida foi removida» — depois do nullOnDelete
        // o flyer não tem como saber que alguma vez teve uma.
        $this->assertSame('no_photos', $payload['hero_status']);
    }

    /** Com outras fotografias disponíveis, o recado é escolher uma. */
    public function test_a_flyer_without_a_photo_points_at_the_photos_that_exist(): void
    {
        $process = $this->openProcess();
        $hero = HouseImage::storeFor($process->house, UploadedFile::fake()->image('a.jpg'), 0);
        HouseImage::storeFor($process->house, UploadedFile::fake()->image('b.jpg'), 1);
        $this->createFlyer($process);

        $hero->deleteWithFile();

        $payload = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['flyers'][0];

        $this->assertSame('none_chosen', $payload['hero_status']);
    }

    /**
     * Apagar o imóvel NÃO faz o flyer afirmar que tudo mudou.
     *
     * `snapshotOf(null)` devolve tudo a null, e comparar contra isso produzia
     * sete linhas do género «Preço: 240.000 € → —». O preço não mudou: o
     * imóvel deixou de existir. É a mesma família de defeitos ao contrário —
     * uma afirmação concreta sobre um estado que não existe.
     */
    public function test_deleting_the_property_does_not_make_the_flyer_claim_everything_changed(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);
        $this->assertSame([], $flyer->changesSinceSnapshot($process->house));

        $process->house->delete();

        $payload = $this->actingAs($this->userWithRole('RealEstateManager'))
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['flyers'][0];

        $this->assertTrue($payload['property_missing']);
        $this->assertSame([], $payload['changes']);
        // E o flyer continua lá, com o criativo que tinha.
        $this->assertDatabaseHas('real_estate_flyers', ['id' => $flyer->id]);
    }

    /** O mesmo na página de impressão. */
    public function test_the_print_page_says_the_property_was_deleted_instead_of_listing_changes(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);
        $process->house->delete();

        $props = $this->actingAs($this->userWithRole('RealEstateManager'))
            ->get(route('real-estate.process.print-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['flyer']['property_missing']);
        $this->assertSame([], $props['flyer']['changes']);
    }

    // --------------------------------------------------- impressão e acessos

    public function test_the_print_page_renders_the_same_flyer(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process, 'minimal');

        $props = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.print-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('minimal', $props['flyer']['template']);
        $this->assertSame($flyer->fields, $props['flyer']['fields']);
        $this->assertSame($process->number, $props['process']['number']);
    }

    public function test_flyers_are_closed_while_the_rgpd_gate_is_closed(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);

        $this->actingAs($consultant)
            ->post(route('real-estate.process.store-flyer', ['id' => $process->id]), ['template' => 'classico'])
            ->assertSessionHasErrors('marketing');

        $this->assertSame(0, RealEstateFlyer::count());
    }

    public function test_a_stranger_cannot_read_or_touch_the_flyers(): void
    {
        $process = $this->openProcess();
        $flyer = $this->createFlyer($process);
        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($stranger)
            ->get(route('real-estate.process.print-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]))
            ->assertNotFound();

        $this->actingAs($stranger)
            ->delete(route('real-estate.process.delete-flyer', ['id' => $process->id, 'flyerId' => $flyer->id]))
            ->assertNotFound();
    }

    public function test_a_flyer_of_another_process_cannot_be_printed_through_this_one(): void
    {
        $mine = $this->openProcess();
        $other = $this->openProcess();
        $otherFlyer = $this->createFlyer($other);
        $manager = $this->userWithRole('RealEstateManager');

        $this->actingAs($manager)
            ->get(route('real-estate.process.print-flyer', ['id' => $mine->id, 'flyerId' => $otherFlyer->id]))
            ->assertNotFound();
    }
}
