<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1502 — na Gestão de Imóveis uma casa só passa a publicada com o
 * Certificado Energético, ou com a exceção explícita da gestão, registada
 * (quem, quando). As casas que já estavam no ar ficam como estão e aparecem
 * listadas à gestão.
 *
 * Cada recusa tem ao lado o controlo positivo (com certificado, ou com a
 * exceção, a mesma ação publica).
 */
class HouseEnergyCertificateTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('public');
        Storage::fake('private');

        $this->manager = $this->userWithRole('RealEstateManager');
        $this->agent = $this->userWithRole('RealEstateAgent');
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
            'title' => 'Casa',
            'listing_type' => 'buy',
            'location' => 'Rua de Teste 1',
            'city' => 'Tomar',
            'property_type' => 'apartment',
            'price' => 185000,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'area' => 84,
            'agent_id' => $this->agent->id,
            'status' => 'approved',
            'is_active' => false,
        ], $overrides));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Casa nova',
            'listing_type' => 'buy',
            'location' => 'Rua Nova 2',
            'city' => 'Tomar',
            'property_type' => 'apartment',
            'price' => 200000,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'area' => 100,
        ], $overrides);
    }

    private function documentOf(House $house, string $name = 'Certificado'): Document
    {
        return Document::create([
            'name' => $name,
            'path' => 'houses/' . $house->id . '/documents/x.pdf',
            'size' => 10,
            'url' => null,
            'is_public' => false,
            'house_id' => $house->id,
            'created_by' => $this->manager->id,
        ]);
    }

    // ------------------------------------------------------------- criar

    public function test_creating_an_active_house_without_certificate_keeps_it_off_the_site(): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload(['is_active' => true]))
            ->assertRedirect(route('admin.houses.index'))
            ->assertSessionHas('warning');

        $house = House::sole();
        $this->assertFalse($house->is_active);
        $this->assertFalse($house->isPubliclyAdvertised());
    }

    public function test_creating_with_the_certificate_among_the_documents_publishes(): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload([
                'is_active' => true,
                'documents' => [UploadedFile::fake()->create('caderneta.pdf', 10, 'application/pdf'), UploadedFile::fake()->create('ce.pdf', 10, 'application/pdf')],
                'document_names' => ['Caderneta', 'CE'],
                'energy_certificate_index' => 1,
            ]))
            ->assertSessionHas('success');

        $house = House::sole();
        $this->assertTrue($house->is_active);
        $this->assertSame('CE', Document::find($house->energy_certificate_document_id)->name);
    }

    public function test_a_document_merely_named_certificate_does_not_count(): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload([
                'is_active' => true,
                'documents' => [UploadedFile::fake()->create('ce.pdf', 10, 'application/pdf')],
                'document_names' => ['Certificado Energético'],
            ]));

        $this->assertFalse(House::sole()->is_active);
    }

    public function test_the_management_override_publishes_and_records_who_and_when(): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload(['is_active' => true, 'energy_certificate_override' => true]))
            ->assertSessionHas('success');

        $house = House::sole();
        $this->assertTrue($house->is_active);
        $this->assertSame($this->manager->id, (int) $house->energy_certificate_override_by);
        $this->assertNotNull($house->energy_certificate_override_at);
    }

    public function test_an_agent_cannot_grant_the_override(): void
    {
        $house = $this->house(['status' => 'pending']);

        $this->actingAs($this->agent)
            ->post(route('admin.houses.update', $house->id), $this->payload(['energy_certificate_override' => true]));

        $this->assertNull($house->fresh()->energy_certificate_override_at);
    }

    public function test_an_unchecked_active_box_on_create_is_respected(): void
    {
        $this->actingAs($this->manager)
            ->post(route('admin.houses.store'), $this->payload(['is_active' => false, 'energy_certificate_override' => true]))
            ->assertSessionHas('success');

        $this->assertFalse(House::sole()->is_active);
    }

    // ------------------------------------------------------------ editar

    public function test_switching_on_in_the_edit_form_without_certificate_saves_the_rest_but_stays_off(): void
    {
        $house = $this->house();

        $this->actingAs($this->manager)
            ->post(route('admin.houses.update', $house->id), $this->payload(['is_active' => true, 'title' => 'Novo título']))
            ->assertSessionHas('warning');

        $house->refresh();
        $this->assertFalse($house->is_active);
        $this->assertSame('Novo título', $house->title);
    }

    public function test_marking_an_existing_document_as_the_certificate_lets_it_be_switched_on(): void
    {
        $house = $this->house();
        $doc = $this->documentOf($house);

        $this->actingAs($this->manager)
            ->post(route('admin.houses.update', $house->id), $this->payload(['is_active' => true, 'energy_certificate_document_id' => $doc->id]))
            ->assertSessionHas('success');

        $this->assertTrue($house->fresh()->is_active);
    }

    /** IDOR: o documento de outra casa não serve de certificado. */
    public function test_another_houses_document_cannot_be_the_certificate(): void
    {
        $house = $this->house();
        $other = $this->house(['title' => 'Outra']);
        $foreignDoc = $this->documentOf($other);

        $this->actingAs($this->manager)
            ->post(route('admin.houses.update', $house->id), $this->payload(['is_active' => true, 'energy_certificate_document_id' => $foreignDoc->id]));

        $house->refresh();
        $this->assertNull($house->energy_certificate_document_id);
        $this->assertFalse($house->is_active);
    }

    public function test_a_deleted_certificate_no_longer_counts(): void
    {
        $house = $this->house();
        $doc = $this->documentOf($house);
        $house->markEnergyCertificate($doc->id);
        $doc->delete();

        $this->assertFalse($house->fresh()->hasEnergyCertificate());
    }

    // ------------------------------------------- interruptor e aprovação

    public function test_the_index_switch_refuses_without_certificate_and_works_with_it(): void
    {
        $house = $this->house();

        $this->actingAs($this->manager)
            ->patch(route('admin.houses.toggle-active', $house->id))
            ->assertSessionHas('error', House::ENERGY_CERTIFICATE_REFUSAL);
        $this->assertFalse($house->fresh()->is_active);

        $house->markEnergyCertificate($this->documentOf($house)->id);
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id))->assertSessionHas('success');
        $this->assertTrue($house->fresh()->is_active);

        // Tirar do ar nunca pede certificado.
        $house->forceFill(['energy_certificate_document_id' => null])->save();
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id))->assertSessionHas('success');
        $this->assertFalse($house->fresh()->is_active);
    }

    public function test_approving_a_new_house_without_certificate_is_refused(): void
    {
        $house = $this->house(['status' => 'pending']);

        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))
            ->assertSessionHas('error', House::ENERGY_CERTIFICATE_REFUSAL);
        $house->refresh();
        $this->assertSame('pending', $house->status);
        $this->assertFalse($house->is_active);

        $house->recordEnergyCertificateOverride($this->manager);
        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))->assertSessionHas('success');
        $this->assertTrue($house->fresh()->is_active);
    }

    public function test_approving_an_agents_request_to_switch_on_is_refused_without_certificate(): void
    {
        $house = $this->house(['pending_changes' => ['is_active' => ['old' => false, 'new' => true]], 'status' => 'pending']);

        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))
            ->assertSessionHas('error');
        $this->assertFalse($house->fresh()->is_active);
    }

    // ----------------------------------------- casas de antes da regra

    public function test_houses_already_published_without_certificate_stay_and_are_listed_for_management(): void
    {
        $legacy = $this->house(['is_active' => true]);
        $withCert = $this->house(['is_active' => true, 'title' => 'Com CE']);
        $withCert->markEnergyCertificate($this->documentOf($withCert)->id);

        // Ficam no ar.
        $this->assertTrue($legacy->fresh()->isPubliclyAdvertised());

        // Uma edição qualquer não as tira do ar.
        $this->actingAs($this->manager)
            ->post(route('admin.houses.update', $legacy->id), $this->payload(['is_active' => true, 'title' => 'Editada']))
            ->assertSessionHas('success');
        $this->assertTrue($legacy->fresh()->is_active);

        $this->actingAs($this->manager)->get(route('admin.houses.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Admin/Houses/Index')
                ->where('houses', fn ($houses) => collect($houses)->firstWhere('id', $legacy->id)['energy_certificate_missing'] === true
                    && collect($houses)->firstWhere('id', $withCert->id)['energy_certificate_missing'] === false));
    }

    /**
     * Revisão do #830 (LOW): uma casa de antes da regra, pendente e já no ar,
     * não «passa» a publicada ao aprovar — a gestão limpa o pendente sem CE.
     */
    public function test_approving_a_legacy_pending_house_that_is_already_live_clears_the_pending_state(): void
    {
        $house = $this->house(['status' => 'pending', 'is_active' => true]);

        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))
            ->assertSessionHas('success');
        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertTrue((bool) $house->is_active);
    }

    /** Revisão do #830 (LOW): a listagem não paga 2-3 consultas por casa para o aviso do CE. */
    public function test_the_index_does_not_query_per_house_for_the_certificate(): void
    {
        $count = function () {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->actingAs($this->manager)->get(route('admin.houses.index'))->assertOk();
            $n = count(\DB::getQueryLog());
            \DB::disableQueryLog();

            return $n;
        };

        $this->house(['is_active' => true]);
        $count(); // o primeiro pedido aquece caches (definições, papéis)
        $one = $count();
        foreach (range(1, 5) as $i) {
            $h = $this->house(['is_active' => true, 'title' => "Casa {$i}"]);
            if ($i % 2) {
                $h->markEnergyCertificate($this->documentOf($h)->id);
            }
        }
        $this->assertSame($one, $count());
    }

    public function test_the_edit_page_shows_the_recorded_override(): void
    {
        $house = $this->house();
        $house->recordEnergyCertificateOverride($this->manager);

        $this->actingAs($this->manager)->get(route('admin.houses.edit', $house->id))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('house.energy_certificate_override.by', $this->manager->name)
                ->where('house.has_energy_certificate', false));
    }
}
