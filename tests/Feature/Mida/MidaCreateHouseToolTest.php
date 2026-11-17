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

    public function test_the_screens_validation_still_applies(): void
    {
        [$ok] = $this->tool($this->userWithRole('RealEstateManager'), ['price' => 9999999999] + self::FIELDS + ['dry_run' => false]);

        $this->assertFalse($ok);
        $this->assertSame(0, House::count());
    }
}
