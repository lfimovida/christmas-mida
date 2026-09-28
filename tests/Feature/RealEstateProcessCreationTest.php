<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 F0 — criar um processo de imobiliário: numeração LFI.MM.NNN,
 * etapa «Novo», pendência do lado certo, histórico, imóvel novo ou existente.
 */
class RealEstateProcessCreationTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
    }

    private function newHousePayload(array $override = []): array
    {
        return $override + [
            'owner_name' => 'Maria Proprietária',
            'owner_email' => 'Maria.Proprietaria@Example.test',
            'owner_phone' => '912 345 678',
            'owner_nif' => '123456789',
            'priority' => 'alta',
            'house_mode' => 'new',
            'house' => [
                'location' => 'Rua das Flores 12',
                'city' => 'Vila Real',
                'district' => 'Parada de Cunhos',
                'postal_code' => '5000-123',
                'property_type' => 'Moradia T3',
                'price' => 240000,
                'area' => 108,
                'bedrooms' => 3,
                'bathrooms' => 2,
            ],
            'notes' => 'Primeiro contacto feito por telefone.',
        ];
    }

    public function test_a_consultant_creates_a_process_with_a_new_house(): void
    {
        Carbon::setTestNow('2026-09-09 10:00:00');

        $response = $this->actingAs($this->consultant)
            ->post(route('real-estate.process.store'), $this->newHousePayload());

        $process = RealEstateProcess::first();
        $this->assertNotNull($process);
        $response->assertRedirect(route('real-estate.process.detail', ['id' => $process->id]));

        $this->assertSame('LFI.09.001', $process->number);
        $this->assertSame('Novo', $process->stage);
        $this->assertSame('C', $process->pending_side, 'Em «Novo» a bola está do lado do consultor');
        $this->assertFalse($process->pending_side_manual);
        $this->assertSame('alta', $process->priority);
        $this->assertSame('maria.proprietaria@example.test', $process->owner_email, 'email normalizado');
        $this->assertSame($this->consultant->id, $process->creator_id);
        $this->assertSame($this->consultant->id, $process->assigned_user_id);
        $this->assertSame($this->consultant->supervisor_id, $process->supervisor_id);
        $this->assertNotNull($process->issued_at);
        $this->assertSame('real-estate', $process->businessSector->slug);

        $house = $process->house;
        $this->assertInstanceOf(House::class, $house);
        $this->assertSame('Moradia T3', $house->property_type);
        $this->assertSame('pending', $house->status, 'imóvel novo não vai para o site');
        $this->assertFalse($house->is_active);
        $this->assertSame($this->consultant->id, $house->agent_id);

        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $process->id,
            'user_id' => $this->consultant->id,
            'to_stage' => 'Novo',
        ]);
        $this->assertDatabaseHas('real_estate_process_notes', [
            'real_estate_process_id' => $process->id,
            'note' => 'Primeiro contacto feito por telefone.',
        ]);
    }

    public function test_numbers_are_a_monthly_sequence_lfi_mm_nnn(): void
    {
        Carbon::setTestNow('2026-09-09 10:00:00');
        $this->actingAs($this->consultant)->post(route('real-estate.process.store'), $this->newHousePayload());
        $this->actingAs($this->consultant)->post(route('real-estate.process.store'), $this->newHousePayload());

        $this->assertSame(['LFI.09.001', 'LFI.09.002'], RealEstateProcess::orderBy('id')->pluck('number')->all());

        Carbon::setTestNow('2026-10-01 10:00:00');
        $this->actingAs($this->consultant)->post(route('real-estate.process.store'), $this->newHousePayload());
        $this->assertSame('LFI.10.001', RealEstateProcess::latest('id')->value('number'), 'a sequência é mensal');
    }

    public function test_a_process_can_be_created_from_an_existing_house(): void
    {
        $house = $this->makeHouse(['location' => 'Avenida Existente 1']);

        $this->actingAs($this->consultant)->post(route('real-estate.process.store'), $this->newHousePayload([
            'house_mode' => 'existing',
            'house_id' => $house->id,
            'house' => [],
        ]))->assertSessionHasNoErrors();

        $this->assertSame($house->id, RealEstateProcess::first()->house_id);
        $this->assertSame(1, House::count(), 'não foi criado imóvel novo');
    }

    /** H2 da revisão: um consultor não pode apropriar-se do anúncio publicado de outro agente. */
    public function test_an_existing_house_must_be_free_and_the_users_own_or_unpublished(): void
    {
        $agent = $this->userWithRole('RealEstateAgent');
        $published = $this->makeHouse(['agent_id' => $agent->id, 'status' => 'approved', 'is_active' => true, 'price' => 500000]);
        $mine = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'approved', 'is_active' => true]);
        $unpublished = $this->makeHouse(['status' => 'pending', 'is_active' => false]);

        $attach = fn ($house) => $this->actingAs($this->consultant)
            ->from(route('real-estate.process.create'))
            ->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $house->id, 'house' => []]));

        $attach($published)->assertSessionHasErrors('house_id');
        $this->assertSame(0, RealEstateProcess::count());

        $attach($mine)->assertSessionHasNoErrors();
        $attach($unpublished)->assertSessionHasNoErrors();
        $this->assertSame(2, RealEstateProcess::count());

        // A lista do formulário segue a mesma regra.
        $this->actingAs($this->consultant)->get(route('real-estate.process.create'))
            ->assertInertia(fn ($page) => $page->where('houses', fn ($houses) => ! collect($houses)->pluck('id')->contains($published->id)));

        // Quem vê tudo pode ligar qualquer imóvel livre.
        $manager = $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $published->id, 'house' => []]))
            ->assertSessionHasNoErrors();
    }

    /**
     * LF-100348 (revisão do PR #419): «por publicar» só vale para um imóvel
     * SEM dono. A casa não aprovada de outro agente não se liga a um processo
     * meu — senão passava a editá-la e a carregar-lhe fotografias pelo
     * processo, o mesmo buraco que a HousePolicy fecha em /admin/imoveis.
     */
    public function test_another_agents_unpublished_house_cannot_be_attached(): void
    {
        $agentA = $this->userWithRole('RealEstateAgent');
        $agentB = $this->userWithRole('RealEstateAgent');
        $ofB = $this->makeHouse(['agent_id' => $agentB->id, 'location' => 'Rua do Agente B 1']);
        $ofA = $this->makeHouse(['agent_id' => $agentA->id, 'location' => 'Rua do Agente A 1']);

        $attach = fn ($house) => $this->actingAs($agentA)
            ->from(route('real-estate.process.create'))
            ->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $house->id, 'house' => []]));

        // Âncora: a sua própria casa por publicar liga-se.
        $attach($ofA)->assertSessionHasNoErrors();
        $this->assertSame(1, RealEstateProcess::where('house_id', $ofA->id)->count());

        $attach($ofB)->assertSessionHasErrors('house_id');
        $this->assertSame(0, RealEstateProcess::where('house_id', $ofB->id)->count());

        $this->actingAs($agentA)->get(route('real-estate.process.create'))
            ->assertInertia(fn ($page) => $page->where('houses', fn ($houses) => ! collect($houses)->pluck('id')->contains($ofB->id)));

        // A gestão continua a ligar a casa de qualquer agente.
        $this->actingAs($this->userWithRole('RealEstateManager'))
            ->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $ofB->id, 'house' => []]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, RealEstateProcess::where('house_id', $ofB->id)->count());
    }

    public function test_one_active_process_per_house(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id]);
        $this->makeProcess($this->consultant, ['house_id' => $house->id]);

        $this->actingAs($this->consultant)
            ->from(route('real-estate.process.create'))
            ->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $house->id, 'house' => []]))
            ->assertSessionHasErrors('house_id');
        $this->assertSame(1, RealEstateProcess::where('house_id', $house->id)->count());

        // Fechado o primeiro, o imóvel volta a estar livre.
        RealEstateProcess::query()->update(['stage' => 'Escriturado', 'closed_at' => now()]);
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.store'), $this->newHousePayload(['house_mode' => 'existing', 'house_id' => $house->id, 'house' => []]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, RealEstateProcess::active()->where('house_id', $house->id)->count());
    }

    public function test_editing_a_published_house_goes_through_the_approval_flow(): void
    {
        $house = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'approved', 'is_active' => true, 'price' => 500000]);
        $process = $this->makeProcess($this->consultant, ['house_id' => $house->id]);
        $payload = ['location' => $house->location, 'city' => $house->city, 'property_type' => $house->property_type, 'price' => 1, 'area' => 108, 'bedrooms' => 3, 'bathrooms' => 2];

        $this->actingAs($this->consultant)->patch(route('real-estate.process.update-house', ['id' => $process->id]), $payload)->assertSessionHasNoErrors();

        $fresh = $house->fresh();
        $this->assertSame(500000.0, (float) $fresh->price, 'o anúncio publicado não muda sem aprovação');
        $this->assertSame('pending', $fresh->status);
        $this->assertSame(1, (int) $fresh->pending_changes['price']['new']);

        // Um imóvel ainda não aprovado (criado a partir do processo) edita-se directamente.
        $draft = $this->makeHouse(['agent_id' => $this->consultant->id, 'status' => 'pending', 'is_active' => false, 'price' => 300000]);
        $process2 = $this->makeProcess($this->consultant, ['house_id' => $draft->id]);
        $this->actingAs($this->consultant)->patch(route('real-estate.process.update-house', ['id' => $process2->id]), ['price' => 310000] + $payload)->assertSessionHasNoErrors();
        $this->assertSame(310000.0, (float) $draft->fresh()->price);
    }

    public function test_the_form_validates_owner_and_house(): void
    {
        $this->actingAs($this->consultant)
            ->from(route('real-estate.process.create'))
            ->post(route('real-estate.process.store'), [
                'owner_name' => '',
                'owner_nif' => '12',
                'house_mode' => 'new',
                'house' => ['location' => ''],
            ])
            ->assertSessionHasErrors(['owner_name', 'owner_nif', 'house.location', 'house.price']);

        $this->assertSame(0, RealEstateProcess::count());
    }

    public function test_a_team_director_creates_on_behalf_of_a_consultant_in_his_structure(): void
    {
        $director = User::find($this->consultant->supervisor_id);
        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($director)->post(route('real-estate.process.store'), $this->newHousePayload([
            'creator_id' => $this->consultant->id,
        ]));

        $process = RealEstateProcess::first();
        $this->assertSame($director->id, $process->creator_id);
        $this->assertSame($this->consultant->id, $process->assigned_user_id, 'atribuído ao consultor escolhido');
        $this->assertSame($director->id, $process->supervisor_id);

        // Fora da estrutura: ignorado, fica em nome próprio.
        $this->actingAs($director)->post(route('real-estate.process.store'), $this->newHousePayload([
            'creator_id' => $stranger->id,
        ]));
        $this->assertSame($director->id, RealEstateProcess::latest('id')->first()->assigned_user_id);
    }

    public function test_the_create_page_lists_houses_without_an_active_process(): void
    {
        $free = $this->makeHouse(['location' => 'Livre 1']);
        $taken = $this->makeHouse(['location' => 'Ocupada 2']);
        $this->makeProcess($this->consultant, ['house_id' => $taken->id]);

        $this->actingAs($this->consultant)->get(route('real-estate.process.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('RealEstateProcesses/Create')
                ->where('houses', fn ($houses) => collect($houses)->pluck('id')->all() === [$free->id]));
    }
}
