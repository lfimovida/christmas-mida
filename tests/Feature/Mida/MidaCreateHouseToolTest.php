<?php

namespace Tests\Feature\Mida;

use App\Models\House;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1829 (LF-1825 #23) — create_house: «Criar imóvel» da Gestão de Imóveis,
 * sempre em rascunho, com o acesso da rota (HousingManagementAccess) que a
 * chamada direta ao controlador não atravessa.
 */
class MidaCreateHouseToolTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const FIELDS = [
        'listing_type' => 'buy',
        'property_type' => 'Moradia T3',
        'location' => 'Rua MIDA_SINTETICA 1',
        'city' => 'Vila Real',
        'price' => 240000,
        'bedrooms' => 3,
        'bathrooms' => 2,
        'area' => 108,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
    }

    /** @return array{0: bool, 1: array} */
    private function tool(User $user, array $args): array
    {
        $this->actingAs($user);
        $result = app(MidaToolRegistry::class)->execute('create_house', $args, $user);

        return [$result['ok'], json_decode($result['content'], true) ?? []];
    }

    private function offered(User $user): bool
    {
        $names = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(MidaToolRegistry::class)->definitionsForUser($user));

        return in_array('create_house', $names, true);
    }

    public function test_offered_only_to_the_house_management_roles(): void
    {
        $this->assertTrue($this->offered($this->userWithRole('RealEstateManager')));
        $this->assertTrue($this->offered($this->userWithRole('RealEstateAgent')));
        $this->assertFalse($this->offered($this->userWithRole('Consultant')));
        $this->assertFalse($this->offered($this->userWithRole('CreditManager')));
        $this->assertTrue(app(MidaToolRegistry::class)->isWriteTool('create_house'));
    }

    public function test_a_direct_call_without_access_is_refused_and_writes_nothing(): void
    {
        [$ok, $data] = $this->tool($this->userWithRole('Consultant'), self::FIELDS + ['dry_run' => false]);

        $this->assertFalse($ok);
        // The registry refuses a tool the role is not offered before createHouse runs;
        // createHouse re-checks HousingManagementAccess itself as a second wall.
        $this->assertContains($data['error'] ?? null, ["Não tem permissão para usar a ferramenta 'create_house'.", 'Sem acesso à Gestão de Imóveis.']);
        $this->assertSame(0, House::count());
    }

    public function test_missing_required_fields_are_asked_not_invented(): void
    {
        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), ['city' => 'Vila Real', 'dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertContains('price', array_column($data['missing_fields'], 'field'));
        $this->assertSame(0, House::count());
    }

    public function test_dry_run_previews_a_draft_and_writes_nothing(): void
    {
        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), self::FIELDS + ['dry_run' => true]);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertStringContainsString('rascunho', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, House::count());
    }

    public function test_confirmed_write_creates_an_unpublished_house(): void
    {
        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), self::FIELDS + ['dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $house = House::findOrFail($data['house_id']);
        $this->assertFalse((bool) $house->is_active, 'Mida never publishes');
        $this->assertSame('Rua MIDA_SINTETICA 1', $house->location);
        $this->assertEquals(240000, (float) $house->price);
        $this->assertFalse($data['published']);
    }

    public function test_a_real_estate_agent_gets_the_screens_pending_house_as_its_agent(): void
    {
        $agent = $this->userWithRole('RealEstateAgent');
        [$ok, $data] = $this->tool($agent, self::FIELDS + ['dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $house = House::findOrFail($data['house_id']);
        $this->assertSame($agent->id, (int) $house->agent_id);
        $this->assertSame('pending', $house->status);
        $this->assertFalse((bool) $house->is_active);
    }

    public function test_the_draft_holds_even_when_the_house_could_be_published(): void
    {
        // The screen publishes on create when is_active is absent and the house
        // may be published (certificate or the management exception, LF-1502).
        // Grant the exception the moment the row is born: only the tool's own
        // is_active=false keeps Mida's house off the public site.
        House::created(function (House $house) {
            $house->forceFill(['energy_certificate_override_at' => now()])->saveQuietly();
        });

        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), self::FIELDS + ['dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $house = House::findOrFail($data['house_id']);
        $this->assertTrue($house->mayBePublished(), 'precondition: the screen would publish this house');
        $this->assertFalse((bool) $house->is_active, 'Mida never publishes');
        $this->assertFalse($data['published']);
    }

    public function test_fields_outside_the_form_are_dropped(): void
    {
        $other = $this->userWithRole('RealEstateAgent');
        $manager = $this->userWithRole('RealEstateManager');

        [$ok, $data] = $this->tool($manager, self::FIELDS + [
            'is_active' => true,
            'energy_certificate_override' => true,
            'agent_id' => $other->id,
            'agent_name' => 'SMUGGLED',
            'status' => 'approved',
            'dry_run' => false,
        ]);

        $this->assertTrue($ok, json_encode($data));
        $house = House::findOrFail($data['house_id']);
        $this->assertFalse((bool) $house->is_active);
        $this->assertNull($house->energy_certificate_override_at);
        $this->assertNotSame($other->id, (int) $house->agent_id);
        $this->assertNotSame('SMUGGLED', $house->agent_name);
        $this->assertNotSame('approved', $house->status);
    }

    public function test_the_result_names_the_house_this_call_created(): void
    {
        // Someone else saves a house at the same address right after ours
        // (higher id, same location/city): the result must still name ours.
        $this->app->bind(\App\Http\Controllers\Admin\HouseController::class, fn () => new class extends \App\Http\Controllers\Admin\HouseController
        {
            public function store(\Illuminate\Http\Request $request)
            {
                $response = parent::store($request);
                House::create(['location' => 'Rua MIDA_SINTETICA 1', 'city' => 'Vila Real', 'listing_type' => 'buy',
                    'property_type' => 'Apartamento ALHEIO', 'price' => 1, 'bedrooms' => 1, 'bathrooms' => 1, 'area' => 1, 'is_active' => false]);

                return $response;
            }
        });

        [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), self::FIELDS + ['dry_run' => false]);

        $this->assertTrue($ok, json_encode($data));
        $this->assertSame(2, House::count());
        $this->assertSame('Moradia T3', House::findOrFail($data['house_id'])->property_type);
    }

    /** «240.000» é 240 mil (o mesmo defeito que o t3z viu na proposta de compra, #1433). */
    public function test_a_pt_pt_price_is_read_once_previewed_as_read_and_stored_the_same(): void
    {
        $manager = $this->userWithRole('RealEstateManager');
        [$ok, $data] = $this->tool($manager, ['price' => '240.000', 'area' => '108,5'] + self::FIELDS + ['dry_run' => true]);
        $this->assertTrue($ok, json_encode($data));
        $this->assertStringContainsString('240 000,00 €', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('108,50 m²', json_encode($data, JSON_UNESCAPED_UNICODE));

        [$ok, $data] = $this->tool($manager, ['price' => '240.000', 'area' => '108,5'] + self::FIELDS + ['dry_run' => false]);
        $this->assertTrue($ok, json_encode($data));
        $house = House::findOrFail($data['house_id']);
        $this->assertEquals(240000, (float) $house->price);
        $this->assertEquals(108.5, (float) $house->area);
    }

    public function test_a_price_with_more_than_one_reading_is_refused_before_the_preview(): void
    {
        foreach (['1e5', '240,000', '240000.555', 'duzentos mil'] as $price) {
            [$ok, $data] = $this->tool($this->userWithRole('RealEstateManager'), ['price' => $price] + self::FIELDS + ['dry_run' => true]);
            $this->assertFalse($ok, "price {$price}");
            $this->assertStringContainsString('Preço inválido', $data['error'] ?? '', "price {$price}");
        }
        $this->assertSame(0, House::count());
    }

    public function test_the_screens_validation_still_applies(): void
    {
        [$ok] = $this->tool($this->userWithRole('RealEstateManager'), ['price' => 9999999999] + self::FIELDS + ['dry_run' => false]);

        $this->assertFalse($ok);
        $this->assertSame(0, House::count());
    }
}
