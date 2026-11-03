<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-1579 — em /admin/imoveis um número fora do tamanho da coluna (ex.:
 * 33333333333 quartos) passava a validação, chegava ao MySQL e rebentava com
 * «SQLSTATE[22003] Out of range» (500). Agora é erro no campo.
 *
 * Ao lado de cada recusa, o controlo positivo: o mesmo pedido com valores
 * normais grava — senão uma recusa por outra razão passava por verde.
 */
class HouseNumericBoundsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('public');
        Storage::fake('private');

        $this->manager = User::factory()->create(['email_verified_at' => now()]);
        $this->manager->assignRole('RealEstateManager');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'listing_type' => 'buy',
            'location' => 'Rua de Teste 1',
            'city' => 'Vila Real',
            'property_type' => 'moradia',
            'price' => 185000,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'area' => 140,
            'is_active' => false,
        ], $overrides);
    }

    public static function outOfRange(): array
    {
        return [
            // O pedido do GlitchTip 795.
            'bedrooms' => [['bedrooms' => 33333333333], 'bedrooms'],
            'bathrooms' => [['bathrooms' => 33333333333], 'bathrooms'],
            'area' => [['area' => 333333333], 'area'],
            'lot_size' => [['lot_size' => 333333333], 'lot_size'],
            'price' => [['price' => 99999999999], 'price'],
        ];
    }

    /** @dataProvider outOfRange */
    public function test_store_rejects_values_bigger_than_the_column(array $override, string $field): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload($override))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, House::count());
    }

    /** @dataProvider outOfRange */
    public function test_update_rejects_values_bigger_than_the_column(array $override, string $field): void
    {
        $house = House::create($this->payload(['agent_id' => $this->manager->id]));

        $this->actingAs($this->manager)
            ->put(route('admin.houses.update', $house->id), $this->payload($override))
            ->assertSessionHasErrors($field);

        $this->assertSame(3, $house->fresh()->bedrooms);
    }

    public function test_store_and_update_accept_values_at_the_cap(): void
    {
        $atCap = [
            'price' => 999999999.99,
            'bedrooms' => 50,
            'bathrooms' => 50,
            'area' => 999999.99,
            'lot_size' => 999999.99,
        ];

        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload($atCap))
            ->assertSessionHasNoErrors();

        $house = House::firstOrFail();
        $this->assertSame(50, $house->bedrooms);
        $this->assertSame('999999.99', $house->area);

        $this->actingAs($this->manager)
            ->put(route('admin.houses.update', $house->id), $this->payload(['bedrooms' => 4]))
            ->assertSessionHasNoErrors();

        $this->assertSame(4, $house->fresh()->bedrooms);
    }
}
