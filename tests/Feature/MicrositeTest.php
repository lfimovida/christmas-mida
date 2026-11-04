<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Leads Fase 2 (LF-100053) — per-agent public microsite (/consultor/{slug}):
 * slug generation, page rendering / 404s, and lead capture wiring (source =
 * microsite, owner = the slug's agent, interest mapped from the product card).
 */
class MicrositeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'TeamDirector', 'Inactive', 'MarketingDirector'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeAgent(string $name = 'João Silva', string $role = 'Consultant'): User
    {
        $agent = User::factory()->create(['name' => $name]);
        $agent->assignRole($role);
        $agent->microsite_slug = User::generateUniqueMicrositeSlug($agent->name, $agent->id);
        $agent->save();

        return $agent;
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Maria Cliente',
            'phone' => '912 111 222',
            'email' => 'maria@example.com',
            'product' => 'saude',
            'message' => 'Gostava de saber mais.',
            'rgpd' => true,
        ], $overrides);
    }

    // --- Slug generation -------------------------------------------------

    public function test_slug_is_generated_from_name_and_collisions_get_a_suffix(): void
    {
        $first = $this->makeAgent('João Silva');
        $second = $this->makeAgent('Joao Silva');

        $this->assertSame('joao-silva', $first->microsite_slug);
        $this->assertSame('joao-silva-2', $second->microsite_slug);
    }

    public function test_numeric_only_name_falls_back_to_consultor_id(): void
    {
        $agent = User::factory()->create(['name' => '298']);
        $agent->assignRole('Consultant');

        $this->assertSame('consultor-' . $agent->id, $agent->fresh()->microsite_slug);
    }

    public function test_name_that_slugifies_to_nothing_falls_back_to_consultor_id(): void
    {
        $agent = User::factory()->create(['name' => '***']);
        $agent->assignRole('Consultant');

        $this->assertSame('consultor-' . $agent->id, $agent->fresh()->microsite_slug);
    }

    public function test_slug_is_generated_automatically_when_a_commercial_role_is_assigned(): void
    {
        $agent = User::factory()->create(['name' => 'Carla Mendes']);

        $this->assertNull($agent->microsite_slug);

        $agent->assignRole('Consultant');

        $this->assertSame('carla-mendes', $agent->fresh()->microsite_slug);
    }

    public function test_slug_is_generated_when_a_user_is_promoted_into_the_selling_structure(): void
    {
        $user = User::factory()->create(['name' => 'Bruno Faria']);
        $user->assignRole('Inactive');

        $this->assertNull($user->fresh()->microsite_slug);

        $user->syncRoles(['TeamDirector']);

        $this->assertSame('bruno-faria', $user->fresh()->microsite_slug);
    }

    public function test_non_commercial_roles_do_not_get_a_slug(): void
    {
        $user = User::factory()->create(['name' => 'Sem Microsite']);
        $user->assignRole('Inactive');

        $this->assertNull($user->fresh()->microsite_slug);
    }

    /**
     * NOTE (slug-uniqueness race, LOW): two same-named users gaining a
     * commercial role concurrently can both resolve the same free slug in
     * generateUniqueMicrositeSlug (SELECT-then-write), so the second write
     * trips the unique index. ensureMicrositeSlug now catches the resulting
     * QueryException and retries with a freshly re-resolved slug. A
     * deterministic test would need two truly concurrent DB transactions
     * racing the unique index, which the single-connection test harness cannot
     * reproduce faithfully; the happy path (dedupe suffix) is already covered
     * by test_slug_is_generated_from_name_and_collisions_get_a_suffix.
     */
    public function test_existing_slug_is_never_regenerated_on_role_changes(): void
    {
        $agent = $this->makeAgent('Rita Lopes');
        $original = $agent->microsite_slug;

        $agent->update(['name' => 'Rita Lopes Casada']);
        $agent->syncRoles(['TeamDirector']);

        $this->assertSame($original, $agent->fresh()->microsite_slug);
    }

    public function test_command_repairs_numeric_only_slugs(): void
    {
        $bad = User::factory()->create(['name' => '298']);
        $bad->assignRole('Consultant');
        // Simulate a row persisted by the pre-fallback generator.
        User::whereKey($bad->id)->update(['microsite_slug' => '298']);

        $good = $this->makeAgent('Pedro Bom');
        $goodSlug = $good->microsite_slug;

        $this->artisan('microsite:generate-slugs')->assertExitCode(0);

        $this->assertSame('consultor-' . $bad->id, $bad->fresh()->microsite_slug);
        $this->assertSame($goodSlug, $good->fresh()->microsite_slug);
    }

    public function test_profile_page_exposes_the_agents_microsite_slug(): void
    {
        $agent = $this->makeAgent('Sofia Prado');

        $this->actingAs($agent)
            ->get('/perfil')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Profile/Edit')
                ->where('auth.user.microsite_slug', $agent->microsite_slug));
    }

    public function test_command_backfills_only_sellers_without_a_slug(): void
    {
        $consultant = User::factory()->create(['name' => 'Ana Costa']);
        $consultant->assignRole('Consultant');

        $director = User::factory()->create(['name' => 'Rui Marques']);
        $director->assignRole('TeamDirector');

        // Wipe the auto-generated slugs so the command's backfill pass is
        // actually exercised (mimics rows created before Fase 2 shipped).
        User::whereKey([$consultant->id, $director->id])->update(['microsite_slug' => null]);

        // A client (no role) must never get a public microsite.
        $client = User::factory()->create(['name' => 'Cliente Final']);

        // An agent that already has a slug keeps it (links are shared publicly).
        $existing = $this->makeAgent('Pedro Nunes');
        $originalSlug = $existing->microsite_slug;

        $this->artisan('microsite:generate-slugs')->assertExitCode(0);

        $this->assertSame('ana-costa', $consultant->fresh()->microsite_slug);
        $this->assertSame('rui-marques', $director->fresh()->microsite_slug);
        $this->assertNull($client->fresh()->microsite_slug);
        $this->assertSame($originalSlug, $existing->fresh()->microsite_slug);
    }

    // --- Page rendering --------------------------------------------------

    public function test_microsite_renders_for_a_valid_slug(): void
    {
        $agent = $this->makeAgent('João Silva');

        $this->get('/consultor/' . $agent->microsite_slug)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Microsite')
                ->where('agent.name', 'João Silva')
                ->where('agent.slug', 'joao-silva'));
    }

    public function test_unknown_slug_returns_404(): void
    {
        $this->get('/consultor/nao-existe')->assertNotFound();
    }

    public function test_inactive_agent_slug_returns_404(): void
    {
        $agent = $this->makeAgent('Ex Colaborador');
        $agent->syncRoles(['Inactive']);

        $this->get('/consultor/' . $agent->microsite_slug)->assertNotFound();
        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload())
            ->assertNotFound();
    }

    public function test_agent_reassigned_to_a_back_office_role_slug_returns_404(): void
    {
        // A consultant moved to a back-office role (not "Inactive") is no
        // longer in the selling structure: their stale slug must stop serving
        // a live public page and must reject captures. Display gates on
        // POSITIVE MICROSITE_ROLES membership, not just the Inactive role.
        $agent = $this->makeAgent('Consultor Promovido');
        $slug = $agent->microsite_slug;
        $agent->syncRoles(['MarketingDirector']);

        $this->get('/consultor/' . $slug)->assertNotFound();
        $this->post('/consultor/' . $slug . '/contacto', $this->validPayload())
            ->assertNotFound();
        $this->assertSame(0, Lead::count());
    }

    // --- Lead capture ----------------------------------------------------

    public function test_submission_creates_lead_owned_by_the_agent_with_source_microsite(): void
    {
        $agent = $this->makeAgent();

        $response = $this->post(
            '/consultor/' . $agent->microsite_slug . '/contacto',
            $this->validPayload()
        );

        $response->assertRedirect()->assertSessionHas('success');

        $lead = Lead::firstOrFail();
        $this->assertSame('microsite', $lead->source);
        $this->assertSame($agent->id, $lead->owner_id);
        $this->assertSame($agent->id, $lead->assigned_consultant_id);
        $this->assertSame('seguro', $lead->interest); // saude → seguro
        $this->assertSame('novo', $lead->status);
        $this->assertSame('+351912111222', $lead->phone);
        $this->assertStringContainsString('Seguro Saúde', $lead->notes);
        $this->assertStringContainsString('Gostava de saber mais.', $lead->notes);
    }

    public function test_credito_habitacao_cards_map_to_financiamento(): void
    {
        $agent = $this->makeAgent();

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload([
            'product' => 'intermediacao_credito',
            'email' => 'credito@example.com',
            'phone' => '913 000 001',
        ]))->assertSessionHas('success');

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload([
            'product' => 'seguro_credito_habitacao',
            'email' => 'sch@example.com',
            'phone' => '913 000 002',
        ]))->assertSessionHas('success');

        $this->assertSame(
            ['financiamento', 'financiamento'],
            Lead::orderBy('id')->pluck('interest')->all()
        );
    }

    public function test_rgpd_consent_is_mandatory(): void
    {
        $agent = $this->makeAgent();

        $this->post(
            '/consultor/' . $agent->microsite_slug . '/contacto',
            $this->validPayload(['rgpd' => false])
        )->assertSessionHasErrors('rgpd');

        $this->assertSame(0, Lead::count());
    }

    public function test_duplicate_submission_reuses_the_existing_lead(): void
    {
        $agent = $this->makeAgent();

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload());
        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload([
            'message' => 'Segunda tentativa.',
        ]));

        $this->assertSame(1, Lead::count());
        $this->assertSame(
            1,
            Lead::firstOrFail()->activities()->where('event', 'note')->count()
        );
    }

    public function test_capture_matching_a_pool_lead_creates_a_new_owned_lead_and_never_drains_the_pool(): void
    {
        $agent = $this->makeAgent();

        // Lead do centro (pool): sem dono, sem consultor, à espera de distribuição.
        $poolLead = Lead::create([
            'source' => 'centro_lf',
            'name' => 'Maria Cliente',
            'email' => 'maria@example.com',
            'phone' => '939 000 000',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'pool',
        ]);

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload())
            ->assertSessionHas('success');

        // Não drena o pool: uma lead NOVA, do agente, é criada em vez de reclamar.
        $this->assertSame(2, Lead::count());

        $poolLead->refresh();
        $this->assertNull($poolLead->owner_id);
        $this->assertNull($poolLead->assigned_consultant_id);
        $this->assertSame('pool', $poolLead->pool_state);
        $this->assertSame(0, $poolLead->activities()->where('event', 'note')->count());

        $newLead = Lead::where('id', '!=', $poolLead->id)->firstOrFail();
        $this->assertSame('microsite', $newLead->source);
        $this->assertSame($agent->id, $newLead->owner_id);
        $this->assertSame($agent->id, $newLead->assigned_consultant_id);
    }

    public function test_capture_matching_another_agents_lead_does_not_touch_it_and_creates_a_new_one(): void
    {
        $agent = $this->makeAgent('João Silva');
        $other = $this->makeAgent('Rui Costa');

        // Lead que já pertence a OUTRO agente com o mesmo contacto.
        $otherLead = Lead::create([
            'source' => 'microsite',
            'name' => 'Maria Cliente',
            'email' => 'maria@example.com',
            'phone' => '939 111 111',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $other->id,
            'assigned_consultant_id' => $other->id,
        ]);

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload([
            'message' => 'Contactou o João também.',
        ]))->assertSessionHas('success');

        $this->assertSame(2, Lead::count());

        // A lead do outro agente fica intacta — sem nota, sem mudança de dono.
        $otherLead->refresh();
        $this->assertSame($other->id, $otherLead->owner_id);
        $this->assertSame($other->id, $otherLead->assigned_consultant_id);
        $this->assertSame(0, $otherLead->activities()->where('event', 'note')->count());

        $newLead = Lead::where('id', '!=', $otherLead->id)->firstOrFail();
        $this->assertSame($agent->id, $newLead->owner_id);
        $this->assertSame($agent->id, $newLead->assigned_consultant_id);
    }

    public function test_capture_matching_the_same_agents_lead_still_dedupes(): void
    {
        $agent = $this->makeAgent();

        // Lead que já pertence ao PRÓPRIO agente: nova submissão deve reaproveitar.
        $own = Lead::create([
            'source' => 'microsite',
            'name' => 'Maria Cliente',
            'email' => 'maria@example.com',
            'phone' => '912 111 222',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $agent->id,
            'assigned_consultant_id' => $agent->id,
        ]);

        $this->post('/consultor/' . $agent->microsite_slug . '/contacto', $this->validPayload([
            'message' => 'Segunda tentativa.',
        ]))->assertSessionHas('success');

        // Sem duplicado: reaproveita a lead existente e regista a nova visita.
        $this->assertSame(1, Lead::count());
        $own->refresh();
        $this->assertSame($agent->id, $own->owner_id);
        $this->assertSame(1, $own->activities()->where('event', 'note')->count());
    }

    public function test_invalid_product_is_rejected(): void
    {
        $agent = $this->makeAgent();

        $this->post(
            '/consultor/' . $agent->microsite_slug . '/contacto',
            $this->validPayload(['product' => 'criptomoedas'])
        )->assertSessionHasErrors('product');

        $this->assertSame(0, Lead::count());
    }

    // --- LF-1594: o cargo, não «Consultor Exclusivo» para todos -------------

    public function test_the_microsite_shows_the_role_of_the_person_and_keeps_consultor_exclusivo_for_consultants(): void
    {
        $labels = [
            'CEO' => 'CEO',
            'NationalCoordinator' => 'Coordenador(a) Nacional',
            'TeamDirector' => 'Diretor(a) de Equipa',
            'Consultant' => 'Consultor(a)',
        ];
        foreach ($labels as $name => $label) {
            Role::findOrCreate($name, 'web')->forceFill(['display_name' => $label])->save();
        }

        $expected = [
            'CEO' => 'CEO',
            'NationalCoordinator' => 'Coordenador(a) Nacional',
            'TeamDirector' => 'Diretor(a) de Equipa',
            'Consultant' => 'Consultor Exclusivo',
        ];
        foreach ($expected as $role => $label) {
            $agent = $this->makeAgent("Pessoa {$role}", $role);

            $this->get('/consultor/'.$agent->microsite_slug)
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('agent.roleLabel', $label));
        }
    }
}
