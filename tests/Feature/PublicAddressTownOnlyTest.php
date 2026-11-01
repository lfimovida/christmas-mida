<?php

namespace Tests\Feature;

use App\Models\RealEstateFlyer;
use App\Models\RealEstateOfferLink;
use App\Models\RealEstateProcess;
use App\Models\RealEstateSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Morada só por dentro: o site público, a página da proposta do comprador e o
 * flyer impresso mostram a localidade, nunca a rua.
 *
 * `houses.location` é a «Morada» do processo imobiliário (Create.jsx,
 * Detail.jsx): rua e número de porta do proprietário. O site mostrava-a como
 * localização, o mapa punha um ponto nas coordenadas exatas e o flyer nascia
 * com ela.
 *
 * Cada negativa anda com o seu controlo positivo: a localidade continua a
 * sair, para que um payload vazio não passe por «sem morada».
 */
class PublicAddressTownOnlyTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private const STREET = 'Rua das Flores 12';

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');

        $this->process = $this->makeAdvertisedProcess($this->userWithRole('RealEstateAgent'));
        $this->process->house->update(['latitude' => 41.2987654, 'longitude' => -7.7512345]);
    }

    private function assertTownOnly(mixed $payload, string $where): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::STREET, $encoded, "$where leva a rua");
        $this->assertStringContainsString('Vila Real', $encoded, "$where perdeu a localidade");
    }

    public function test_the_public_listing_shows_the_town_not_the_street(): void
    {
        $houses = $this->get('/imobiliario')->assertOk()->viewData('page')['props']['houses'];
        $house = collect($houses)->firstWhere('id', $this->process->house->id);

        $this->assertNotNull($house, 'o imóvel anunciado está na lista');
        $this->assertTownOnly($house, 'a lista');
        $this->assertStringStartsWith('Vila Real', $house['location']);
    }

    public function test_the_public_detail_has_no_street_and_no_exact_coordinates(): void
    {
        $props = $this->get('/imobiliario/'.$this->process->house->id)->assertOk()->viewData('page')['props'];

        $this->assertTownOnly($props['property'], 'o detalhe');
        $this->assertArrayNotHasKey('coordinates', $props['property']);
        $encoded = json_encode($props['property']);
        $this->assertStringNotContainsString('41.2987654', $encoded);
        $this->assertStringNotContainsString('-7.7512345', $encoded);

        $json = $this->getJson('/imobiliario/'.$this->process->house->id)->assertOk()->json('property');
        $this->assertTownOnly($json, 'o detalhe em JSON');
        $this->assertArrayNotHasKey('coordinates', $json);
    }

    public function test_search_and_favourites_have_no_street(): void
    {
        // getSettings() procura o id 1 (o `id` não é fillable, por isso numa base
        // de testes o firstOrCreate pode gravar outro id): grava-se o 1 à mão.
        RealEstateSetting::query()->delete();
        RealEstateSetting::forceCreate(['id' => 1, 'is_simplified_mode' => false, 'hero_text' => 'Teste']);

        $search = $this->getJson('/imobiliario/search?city=Vila')->assertOk()->json();
        $this->assertTownOnly($search, 'a pesquisa');

        $favourites = $this->getJson('/favoritos?ids='.$this->process->house->id)->assertOk()->json('houses');
        $this->assertCount(1, $favourites);
        $this->assertTownOnly($favourites, 'os favoritos');
    }

    public function test_the_buyer_offer_page_shows_the_town_not_the_street(): void
    {
        $link = RealEstateOfferLink::create([
            'real_estate_process_id' => $this->process->id,
            'created_by' => $this->process->assignee->id,
        ]);

        $property = $this->get(route('public.real-estate-offer.show', ['token' => $link->token]))
            ->assertOk()->viewData('page')['props']['property'];

        $this->assertTownOnly($property, 'a página da proposta');
        $this->assertSame('Vila Real', $property['city']);
        $this->assertArrayNotHasKey('label', $property);
    }

    public function test_a_new_flyer_is_born_with_the_town_not_the_street(): void
    {
        $fields = RealEstateFlyer::defaultFields($this->process, $this->process->house);

        $this->assertStringNotContainsString(self::STREET, $fields['location_label']);
        $this->assertStringStartsWith('Vila Real', $fields['location_label']);
    }

    /** O consultor continua a ver a morada completa: só o que sai para fora muda. */
    public function test_the_process_still_keeps_the_full_address(): void
    {
        $this->assertStringContainsString(self::STREET, (string) $this->process->house->fresh()->location);
    }
}
