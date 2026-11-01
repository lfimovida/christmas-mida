<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\House;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100348 — na Gestão de Imóveis (/admin/imoveis) um Agente Imobiliário só
 * mexe nas SUAS casas, e só a gestão põe uma casa no ar.
 *
 * Antes, `edit`, `update`, `destroy`, `toggleActive` e os documentos
 * resolviam a casa só pelo id: o agente A abria, alterava e apagava a casa do
 * agente B, e activava uma casa pendente (pelo interruptor ou pelo
 * «Propriedade Ativa» do formulário) sem aprovação.
 *
 * Cada recusa tem ao lado o controlo positivo: a mesma acção, pelo dono ou
 * pela gestão, produz o efeito — senão um 403 por outra razão qualquer
 * (rota, middleware, validação) passava por verde.
 */
class HouseOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $agentA;
    private User $agentB;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('public');
        Storage::fake('private');

        $this->agentA = $this->userWithRole('RealEstateAgent');
        $this->agentB = $this->userWithRole('RealEstateAgent');
        $this->manager = $this->userWithRole('RealEstateManager');
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function houseOf(User $agent, array $overrides = []): House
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
            'agent_id' => $agent->id,
            'status' => 'pending',
            'is_active' => false,
        ], $overrides));
    }

    private function updatePayload(House $house, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Casa alterada',
            'listing_type' => $house->listing_type,
            'location' => $house->location,
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
        ], $overrides);
    }

    /** LF-1502 — publicar pede o Certificado Energético. */
    private function certify(House $house): void
    {
        $house->markEnergyCertificate($this->documentOf($house)->id);
    }

    private function documentOf(House $house): Document
    {
        return Document::create([
            'name' => 'Caderneta predial',
            'path' => 'houses/' . $house->id . '/documents/caderneta.pdf',
            'size' => 1234,
            'url' => null,
            'is_public' => false,
            'house_id' => $house->id,
            'created_by' => $this->manager->id,
        ]);
    }

    // ------------------------------------------------ outro agente → recusa

    public function test_another_agent_cannot_open_the_edit_form(): void
    {
        $houseB = $this->houseOf($this->agentB);

        // Controlo: o dono abre.
        $this->actingAs($this->agentB)->get(route('admin.houses.edit', $houseB->id))->assertOk();

        $this->actingAs($this->agentA)->get(route('admin.houses.edit', $houseB->id))->assertForbidden();
    }

    public function test_another_agent_cannot_update_a_house(): void
    {
        $houseB = $this->houseOf($this->agentB);
        $houseA = $this->houseOf($this->agentA);

        // Controlo: o mesmo pedido na casa dele grava (casa pendente → directo).
        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $houseA->id), $this->updatePayload($houseA))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Casa alterada', $houseA->fresh()->title);

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $houseB->id), $this->updatePayload($houseB))
            ->assertForbidden();
        $this->assertSame('Casa original', $houseB->fresh()->title);
    }

    public function test_another_agent_cannot_delete_a_house(): void
    {
        $houseB = $this->houseOf($this->agentB);
        $houseOther = $this->houseOf($this->agentB, ['title' => 'Outra']);

        // Controlo: a gestão apaga.
        $this->actingAs($this->manager)->delete(route('admin.houses.destroy', $houseOther->id))->assertRedirect();
        $this->assertSoftDeleted('houses', ['id' => $houseOther->id]); // House usa SoftDeletes

        $this->actingAs($this->agentA)->delete(route('admin.houses.destroy', $houseB->id))->assertForbidden();
        $this->assertNotSoftDeleted('houses', ['id' => $houseB->id]);
    }

    public function test_another_agent_cannot_toggle_a_house(): void
    {
        $houseB = $this->houseOf($this->agentB, ['status' => 'approved', 'is_active' => true]);
        $houseA = $this->houseOf($this->agentA, ['status' => 'approved', 'is_active' => true]);

        // Controlo: na dele, desactivar funciona.
        $this->actingAs($this->agentA)->patch(route('admin.houses.toggle-active', $houseA->id))->assertRedirect();
        $this->assertFalse($houseA->fresh()->is_active);

        $this->actingAs($this->agentA)->patch(route('admin.houses.toggle-active', $houseB->id))->assertForbidden();
        $this->assertTrue($houseB->fresh()->is_active);
    }

    public function test_another_agent_cannot_upload_or_delete_documents(): void
    {
        $houseB = $this->houseOf($this->agentB);
        $docB = $this->documentOf($houseB);

        // Controlo: o dono carrega (o apagar tem o controlo no fim).
        $this->actingAs($this->agentB)
            ->post(route('admin.houses.documents.upload', $houseB->id), [
                'file' => UploadedFile::fake()->create('planta.pdf', 10, 'application/pdf'),
            ])->assertOk();
        $this->assertSame(2, Document::where('house_id', $houseB->id)->count());

        $this->actingAs($this->agentA)
            ->post(route('admin.houses.documents.upload', $houseB->id), [
                'file' => UploadedFile::fake()->create('intruso.pdf', 10, 'application/pdf'),
            ])->assertForbidden();
        $this->actingAs($this->agentA)
            ->delete(route('admin.houses.documents.delete', [$houseB->id, $docB->id]))
            ->assertForbidden();

        $this->assertSame(2, Document::where('house_id', $houseB->id)->count());
        $this->assertDatabaseHas('documents', ['id' => $docB->id]);

        // Controlo do apagar: o dono apaga o mesmo documento.
        $this->actingAs($this->agentB)
            ->delete(route('admin.houses.documents.delete', [$houseB->id, $docB->id]))
            ->assertOk();
        $this->assertDatabaseMissing('documents', ['id' => $docB->id]);
    }

    // ------------------------------------------------- activar é da gestão

    public function test_the_owning_agent_cannot_activate_a_pending_house_by_the_switch(): void
    {
        $pending = $this->houseOf($this->agentA);
        $pendingToo = $this->houseOf($this->agentA, ['title' => 'Outra pendente']);

        // Controlo: a gestão activa a mesma casa pendente (com o Certificado
        // Energético, LF-1502).
        $this->certify($pendingToo);
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $pendingToo->id))->assertRedirect();
        $this->assertTrue($pendingToo->fresh()->is_active);

        $this->actingAs($this->agentA)->patch(route('admin.houses.toggle-active', $pending->id))->assertForbidden();
        $this->assertFalse($pending->fresh()->is_active);
    }

    public function test_the_owning_agent_cannot_activate_a_pending_house_through_the_form(): void
    {
        $pending = $this->houseOf($this->agentA);

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $pending->id), $this->updatePayload($pending, ['is_active' => true]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $pending->fresh();
        // Controlo: o resto do pedido gravou (não foi recusado por outra razão).
        $this->assertSame('Casa alterada', $fresh->title);
        $this->assertFalse($fresh->is_active);
        $this->assertSame('pending', $fresh->status);
    }

    public function test_the_owning_agent_cannot_hand_the_house_to_another_agent(): void
    {
        $pending = $this->houseOf($this->agentA);
        $managed = $this->houseOf($this->agentA, ['title' => 'Da gestão']);

        // Controlo: a gestão reatribui.
        $this->actingAs($this->manager)
            ->put(route('admin.houses.update', $managed->id), $this->updatePayload($managed, ['agent_id' => $this->agentB->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->agentB->id, (int) $managed->fresh()->agent_id);

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $pending->id), $this->updatePayload($pending, ['agent_id' => $this->agentB->id]))
            ->assertSessionHasNoErrors();
        $fresh = $pending->fresh();
        $this->assertSame('Casa alterada', $fresh->title);
        $this->assertSame($this->agentA->id, (int) $fresh->agent_id);
    }

    public function test_an_approved_inactive_house_is_not_reactivated_by_its_agent(): void
    {
        $house = $this->houseOf($this->agentA, ['status' => 'approved', 'is_active' => false]);

        $this->actingAs($this->agentA)->patch(route('admin.houses.toggle-active', $house->id))->assertForbidden();
        $this->assertFalse($house->fresh()->is_active);

        $this->certify($house); // LF-1502
        $this->actingAs($this->manager)->patch(route('admin.houses.toggle-active', $house->id))->assertRedirect();
        $this->assertTrue($house->fresh()->is_active);
    }

    // ---------------------------------------------------------- o dono / gestão

    public function test_the_owning_agent_cannot_delete_even_their_own_house(): void
    {
        $house = $this->houseOf($this->agentA);

        $this->actingAs($this->agentA)->delete(route('admin.houses.destroy', $house->id))->assertForbidden();
        $this->assertNotSoftDeleted('houses', ['id' => $house->id]);
    }

    public function test_the_manager_edits_any_agents_house(): void
    {
        $houseB = $this->houseOf($this->agentB, ['status' => 'approved', 'is_active' => true]);

        $this->actingAs($this->manager)->get(route('admin.houses.edit', $houseB->id))->assertOk();
        $this->actingAs($this->manager)
            ->put(route('admin.houses.update', $houseB->id), $this->updatePayload($houseB, ['is_active' => true]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Casa alterada', $houseB->fresh()->title);
    }

    public function test_approve_and_reject_stay_with_management(): void
    {
        $house = $this->houseOf($this->agentA);

        $this->actingAs($this->agentA)->post(route('admin.houses.approve', $house->id))->assertForbidden();
        $this->actingAs($this->agentA)->post(route('admin.houses.reject', $house->id))->assertForbidden();
        $this->assertSame('pending', $house->fresh()->status);

        $this->certify($house); // LF-1502
        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))->assertRedirect();
        $this->assertSame('approved', $house->fresh()->status);
        $this->assertTrue($house->fresh()->is_active);
    }

    // ------------------------------------------- revisão do PR #419 (LF-100348)

    /**
     * O site público só olha para `is_active` (House::publicationState), não
     * para `status`. A primeira edição do agente numa casa aprovada põe-na em
     * `status = pending` com `pending_changes` — e continua no ar. A segunda
     * edição caía no ramo «casa não aprovada → grava directamente» e ia para o
     * site sem aprovação.
     */
    public function test_a_second_edit_on_a_live_house_also_waits_for_approval(): void
    {
        $house = $this->houseOf($this->agentA, ['status' => 'approved', 'is_active' => true]);

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $house->id), $this->updatePayload($house, ['title' => 'Casa original', 'price' => 199000]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $house->fresh();
        // Âncora: a primeira edição ficou pendente, a casa continua no ar.
        $this->assertSame(199000, (int) $fresh->pending_changes['price']['new']);
        $this->assertSame(185000, (int) $fresh->price);
        $this->assertTrue($fresh->isPubliclyAdvertised());

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $house->id), $this->updatePayload($fresh, ['title' => 'Casa de sonho']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $house->fresh();
        $this->assertSame('Casa original', $fresh->title);
        // As duas edições esperam juntas pela gestão; a segunda não apaga a primeira.
        $this->assertSame('Casa de sonho', $fresh->pending_changes['title']['new']);
        $this->assertSame(199000, (int) $fresh->pending_changes['price']['new']);

        $this->actingAs($this->manager)->post(route('admin.houses.approve', $house->id))->assertRedirect();
        $fresh = $house->fresh();
        $this->assertSame('Casa de sonho', $fresh->title);
        $this->assertSame(199000, (int) $fresh->price);
    }

    /**
     * As casas anteriores à migração de aprovação (30/12/2025) ficaram com o
     * default `status = pending` e `is_active = true`: estão no site. O
     * agente dono alterava-as directamente.
     */
    public function test_an_edit_on_a_live_house_that_was_never_approved_waits_for_approval(): void
    {
        $house = $this->houseOf($this->agentA, ['status' => 'pending', 'is_active' => true]);
        $this->assertTrue($house->isPubliclyAdvertised());

        $this->actingAs($this->agentA)
            ->put(route('admin.houses.update', $house->id), $this->updatePayload($house))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $house->fresh();
        // Âncora: o pedido chegou e ficou registado.
        $this->assertSame('Casa alterada', $fresh->pending_changes['title']['new']);
        $this->assertSame('Casa original', $fresh->title);
    }

    /**
     * /documentos/{id}/ver e /descarregar deixavam qualquer Agente
     * Imobiliário ler os documentos (caderneta, certidões) da casa de outro
     * agente — o id é sequencial.
     */
    public function test_another_agent_cannot_read_the_house_documents_by_id(): void
    {
        $house = $this->houseOf($this->agentA);
        $doc = $this->documentOf($house);
        Storage::disk('private')->put($doc->path, '%PDF-1.4 caderneta');

        // Âncora: o dono e a gestão descarregam o ficheiro.
        $this->actingAs($this->agentA)->get(route('documents.download', ['id' => $doc->id]))->assertOk();
        $this->actingAs($this->manager)->get(route('documents.download', ['id' => $doc->id]))->assertOk();

        $this->actingAs($this->agentB)->get(route('documents.download', ['id' => $doc->id]))->assertForbidden();
        $this->actingAs($this->agentB)->get(route('documents.view', ['id' => $doc->id]))->assertForbidden();
    }
}
