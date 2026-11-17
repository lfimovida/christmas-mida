<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100365 — aprovar as alterações pendentes de uma casa não anula a
 * desactivação que o agente pediu (antes, approve() gravava sempre
 * is_active = true). Controlo positivo: a aprovação de uma casa nova activa-a.
 */
class HouseApproveKeepsRequestedDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('RealEstateManager');

        return $user;
    }

    private function house(array $o = []): House
    {
        return House::create(array_merge([
            'title' => 'Casa', 'listing_type' => 'buy', 'location' => 'Rua 1',
            'city' => 'Tomar', 'property_type' => 'apartment', 'price' => 1000,
            'bedrooms' => 1, 'bathrooms' => 1, 'area' => 50,
            'status' => 'pending', 'is_active' => true,
        ], $o));
    }

    public function test_approving_pending_deactivation_keeps_house_off_the_site(): void
    {
        $manager = $this->manager();
        $house = $this->house([
            'pending_changes' => ['is_active' => ['old' => true, 'new' => false]],
        ]);

        $this->actingAs($manager)->post(route('admin.houses.approve', $house->id))->assertRedirect();

        $house->refresh();
        $this->assertFalse($house->is_active);
        $this->assertSame('approved', $house->status);
        $this->assertNull($house->pending_changes);
    }

    public function test_approving_pending_text_change_leaves_active_house_active(): void
    {
        $manager = $this->manager();
        $house = $this->house([
            'pending_changes' => ['title' => ['old' => 'Casa', 'new' => 'Casa nova']],
        ]);

        $this->actingAs($manager)->post(route('admin.houses.approve', $house->id))->assertRedirect();

        $house->refresh();
        $this->assertTrue($house->is_active);
        $this->assertSame('Casa nova', $house->title);
    }

    public function test_approving_a_new_house_puts_it_on_the_site(): void
    {
        $manager = $this->manager();
        $house = $this->house(['is_active' => false]);
        // LF-1502 — aprovar uma casa nova publica-a: pede o certificado (aqui a exceção).
        $house->recordEnergyCertificateOverride($manager);

        $this->actingAs($manager)->post(route('admin.houses.approve', $house->id))->assertRedirect();

        $this->assertTrue($house->refresh()->is_active);
    }

    public function test_photo_sent_with_text_changes_on_a_live_house_is_kept_and_text_stays_pending(): void
    {
        Storage::fake('public');
        $this->seed(RolesSeeder::class);
        $agent = User::factory()->create(['email_verified_at' => now()]);
        $agent->assignRole('RealEstateAgent');
        $house = $this->house(['status' => 'approved', 'agent_id' => $agent->id]);

        $this->actingAs($agent)->post(route('admin.houses.update', $house->id), [
            '_method' => 'PUT',
            'title' => 'Titulo novo',
            'listing_type' => 'buy', 'location' => 'Rua 1', 'city' => 'Tomar',
            'property_type' => 'apartment', 'price' => 1000, 'bedrooms' => 1,
            'bathrooms' => 1, 'area' => 50,
            'images' => [UploadedFile::fake()->image('sala.jpg')],
        ])->assertRedirect();

        $house->refresh();
        $this->assertSame('Casa', $house->title);
        $this->assertSame('Titulo novo', $house->pending_changes['title']['new']);
        $this->assertSame(1, $house->images()->count());
    }
}
