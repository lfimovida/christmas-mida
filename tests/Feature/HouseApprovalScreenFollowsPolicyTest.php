<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100576 — na Gestão de Imóveis o ecrã decidia quem aprova com listas de
 * papéis escritas à mão (Marketing, Gestor(a) de Imobiliário, Operações),
 * enquanto o servidor (HousePolicy, regra do LF-100348) deixa aprovar os seis
 * papéis de gestão. O CEO via as casas pendentes e não tinha «Aprovar».
 * Agora o servidor diz à página quem gere as casas.
 *
 * E: depois de uma rejeição, as notas ficam gravadas com quebras de linha no
 * início; o pedido do agente chega sem elas (TrimStrings), e a edição seguinte
 * punha «Notas Privadas» nas alterações pendentes sem ninguém lhes mexer.
 */
class HouseApprovalScreenFollowsPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const MANAGEMENT_ROLES = [
        'CEO', 'SuperAdmin', 'AdministrativeCoordinator',
        'MarketingDirector', 'OperationsDirector', 'RealEstateManager',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->withoutVite();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function house(array $overrides = []): House
    {
        return House::create(array_merge([
            'title' => 'Casa original',
            'listing_type' => 'buy',
            'location' => 'Rua de Teste 1',
            'city' => 'Tomar',
            'property_type' => 'apartment',
            'price' => 185000,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'area' => 84,
            'status' => 'pending',
            'is_active' => false,
        ], $overrides));
    }

    public function test_every_management_role_is_told_it_manages_houses_on_the_list_and_the_house_page(): void
    {
        $house = $this->house();

        foreach (self::MANAGEMENT_ROLES as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)->get(route('admin.houses.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Admin/Houses/Index')
                    ->where('canManageHouses', true));

            $this->actingAs($user)->get(route('admin.houses.edit', $house->id))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Admin/Houses/Edit')
                    ->where('canManageHouses', true));

            // The flag matches what the server then allows.
            $this->actingAs($user)->post(route('admin.houses.approve', $house->id))->assertRedirect();
            $house->update(['status' => 'pending', 'is_active' => false]);
        }
    }

    public function test_the_agent_is_told_it_does_not_manage_houses(): void
    {
        $agent = $this->userWithRole('RealEstateAgent');
        $house = $this->house(['agent_id' => $agent->id]);

        $this->actingAs($agent)->get(route('admin.houses.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canManageHouses', false));
        $this->actingAs($agent)->get(route('admin.houses.edit', $house->id))
            ->assertInertia(fn (Assert $page) => $page->where('canManageHouses', false));

        $this->actingAs($agent)->post(route('admin.houses.approve', $house->id))->assertForbidden();
    }

    public function test_after_a_rejection_the_agents_next_save_does_not_queue_a_phantom_private_notes_change(): void
    {
        $manager = $this->userWithRole('RealEstateManager');
        $agent = $this->userWithRole('RealEstateAgent');
        $house = $this->house([
            'agent_id' => $agent->id,
            'status' => 'pending',
            'is_active' => true,
            'description' => 'Texto antigo',
            'pending_changes' => ['description' => ['old' => 'Texto antigo', 'new' => 'Texto novo']],
        ]);

        $this->actingAs($manager)
            ->post(route('admin.houses.reject', $house->id), ['rejection_reason' => 'Fotografias em falta'])
            ->assertRedirect()
            // LF-1819 — só a alteração foi rejeitada: o aviso não diz «Casa rejeitada.».
            ->assertSessionHas('success', 'Alterações rejeitadas. A casa fica como estava.');
        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertSame('Rejeitado: Fotografias em falta', $house->private_notes, 'no leading blank lines on empty notes');

        // The edit form sends the notes back as they are shown; the request
        // trims them. Only the description really changes.
        $this->actingAs($agent)->put(route('admin.houses.update', $house->id), [
            'title' => $house->title,
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'description' => 'Texto corrigido',
            'private_notes' => $house->private_notes,
            'is_active' => true,
        ])->assertRedirect(route('admin.houses.index'));

        $pending = $house->refresh()->pending_changes;
        $this->assertSame(['description'], array_keys($pending), 'only the description is a real change');
        $this->assertSame('Texto corrigido', $pending['description']['new']);
    }

    public function test_a_house_rejected_before_this_change_gets_no_phantom_private_notes_change(): void
    {
        // Rows rejected before LF-100576 start with "\n\nRejeitado: …".
        $agent = $this->userWithRole('RealEstateAgent');
        $house = $this->house([
            'agent_id' => $agent->id,
            'status' => 'approved',
            'is_active' => true,
            'description' => 'Texto antigo',
            'private_notes' => "\n\nRejeitado: Fotografias em falta",
        ]);

        $this->actingAs($agent)->put(route('admin.houses.update', $house->id), [
            'title' => $house->title,
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'description' => 'Texto corrigido',
            'private_notes' => $house->private_notes,
            'is_active' => true,
        ])->assertRedirect(route('admin.houses.index'));

        $this->assertSame(['description'], array_keys($house->refresh()->pending_changes ?? []));
    }

    public function test_after_rejecting_a_house_with_notes_the_agents_crlf_form_does_not_queue_a_phantom_change(): void
    {
        // reject() joins existing notes and «Rejeitado: …» with "\n\n"; the
        // browser posts the textarea back with "\r\n" (multipart normalisation).
        $manager = $this->userWithRole('RealEstateManager');
        $agent = $this->userWithRole('RealEstateAgent');
        $house = $this->house([
            'agent_id' => $agent->id,
            'status' => 'pending',
            'is_active' => true,
            'description' => 'Texto antigo',
            'private_notes' => "Chave na portaria.\r\nLigar antes.",
            'pending_changes' => ['description' => ['old' => 'Texto antigo', 'new' => 'Texto novo']],
        ]);

        $this->actingAs($manager)
            ->post(route('admin.houses.reject', $house->id), ['rejection_reason' => 'Faltam fotografias'])
            ->assertRedirect();
        $house->refresh();

        $this->actingAs($agent)->put(route('admin.houses.update', $house->id), [
            'title' => $house->title,
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'description' => 'Texto corrigido',
            'private_notes' => str_replace(["\r\n", "\n"], ["\n", "\r\n"], $house->private_notes),
            'is_active' => true,
        ])->assertRedirect(route('admin.houses.index'));

        $this->assertSame(['description'], array_keys($house->refresh()->pending_changes ?? []));
    }

    public function test_a_rejection_keeps_the_existing_notes_above_it(): void
    {
        $manager = $this->userWithRole('RealEstateManager');
        $house = $this->house(['private_notes' => "Chave na portaria.\n"]);

        $this->actingAs($manager)
            ->post(route('admin.houses.reject', $house->id), ['rejection_reason' => 'Sem certificado'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Casa rejeitada.'); // LF-1819 — contraste: casa nova

        $house->refresh();
        $this->assertSame('rejected', $house->status);
        $this->assertSame("Chave na portaria.\n\nRejeitado: Sem certificado", $house->private_notes);
    }

    public function test_a_real_change_to_the_private_notes_still_waits_for_approval(): void
    {
        $agent = $this->userWithRole('RealEstateAgent');
        $house = $this->house([
            'agent_id' => $agent->id,
            'status' => 'approved',
            'is_active' => true,
            'private_notes' => "\n\nRejeitado: Fotografias em falta",
        ]);

        $this->actingAs($agent)->put(route('admin.houses.update', $house->id), [
            'title' => $house->title,
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'private_notes' => "Rejeitado: Fotografias em falta\nJá enviei as fotografias.",
            'is_active' => true,
        ])->assertRedirect(route('admin.houses.index'));

        $pending = $house->refresh()->pending_changes;
        $this->assertSame(['private_notes'], array_keys($pending ?? []));
    }
}
