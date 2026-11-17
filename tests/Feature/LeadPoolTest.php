<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Centro de Leads da L&F pool mechanics (XD): distribution / "apanhar", the
 * per-consultant "Máximo de leads" cap, and the "não atendeu" → Resgatadas flow.
 */
class LeadPoolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function poolLead(array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'centro_lf',
            'name' => 'Pool Lead',
            'phone' => '910000000',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'pool',
        ], $overrides));
    }

    // --- Distribution / apanhar -----------------------------------------

    public function test_consultant_apanha_pool_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)
            ->post(route('leads.claim', $lead->id))
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertNotNull($lead->distributed_at);
    }

    public function test_apanhar_enforces_max_active_pool_cap(): void
    {
        $consultant = $this->makeUser('Consultant');

        // Fill the consultant up to the cap with active distributed pool leads.
        for ($i = 0; $i < Lead::MAX_ACTIVE_POOL_LEADS; $i++) {
            $this->poolLead([
                'phone' => '9100001' . $i,
                'pool_state' => 'distributed',
                'assigned_consultant_id' => $consultant->id,
            ]);
        }
        $this->assertSame(Lead::MAX_ACTIVE_POOL_LEADS, Lead::activePoolLeadCount($consultant->id));

        $extra = $this->poolLead(['phone' => '910999999']);

        $this->actingAs($consultant)
            ->post(route('leads.claim', $extra->id))
            ->assertStatus(422);

        $this->assertNull($extra->fresh()->assigned_consultant_id);
    }

    public function test_won_or_lost_pool_leads_do_not_count_against_cap(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->poolLead(['pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id, 'status' => 'ganho']);
        $this->poolLead(['pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id, 'status' => 'perdido']);

        $this->assertSame(0, Lead::activePoolLeadCount($consultant->id));
        $this->assertTrue(Lead::canHoldMorePoolLeads($consultant->id));
    }

    public function test_director_distributes_pool_lead_to_consultant(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($ceo)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    public function test_consultant_cannot_distribute(): void
    {
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $other->id])
            ->assertStatus(403);
    }

    /**
     * LF-100221: distribui-se pela UNIÃO dos papéis, não pelo primeiro. O
     * `assignRole` acumula. Nota: `getRoleNames()->first()` segue o id do papel,
     * não a ordem de atribuição, por isso os dois casos chegam ao controlador
     * com Consultant como «primeiro»: o que provam é que um distribuidor que
     * NÃO é o primeiro papel ganha o direito (a mutação «só primeiro papel»
     * deixa ambos vermelhos). LF-100503: o mesmo par serve ao âmbito — o
     * Consultant tem o id mais baixo (setUp), e o caso CreditManager é o
     * replay do revisor do #570.
     *
     * @return array<string, array{0: list<string>}>
     */
    public static function distributorRoleOrders(): array
    {
        return [
            'atribuido Consultant depois FinancialDirector' => [['Consultant', 'FinancialDirector']],
            'atribuido FinancialDirector depois Consultant' => [['FinancialDirector', 'Consultant']],
            'atribuido Consultant depois CreditManager' => [['Consultant', 'CreditManager']],
        ];
    }

    #[DataProvider('distributorRoleOrders')]
    public function test_user_with_a_distributor_role_among_several_can_distribute(array $roles): void
    {
        $multi = User::factory()->create();
        foreach ($roles as $role) {
            $multi->assignRole($role);
        }
        $other = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        // LF-100503: distribui a OUTRO consultor. Antes o âmbito
        // (Lead::visibleScopeIds) olhava para o primeiro papel por id — aqui o
        // Consultant, de id mais baixo — e o POST dava 422 «fora da sua
        // estrutura» com o painel à vista.
        $this->actingAs($multi)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $other->id])
            ->assertRedirect();

        $this->assertSame($other->id, $lead->fresh()->assigned_consultant_id);
    }

    /**
     * LF-100503 — o âmbito das leads é a UNIÃO dos papéis. O Consultant é
     * criado no setUp antes do CreditManager/FinancialDirector (id mais baixo),
     * por isso `getRoleNames()->first()` devolvia sempre o Consultant,
     * qualquer que fosse a ordem de atribuição.
     */
    #[DataProvider('distributorRoleOrders')]
    public function test_multi_role_distributor_sees_the_whole_company(array $roles): void
    {
        $multi = User::factory()->create();
        foreach ($roles as $role) {
            $multi->assignRole($role);
        }
        $other = $this->makeUser('Consultant');
        $othersLead = $this->poolLead([
            'source' => 'pessoal',
            'pool_state' => 'none',
            'owner_id' => $other->id,
            'assigned_consultant_id' => $other->id,
        ]);

        $this->assertNull(Lead::visibleScopeIds($multi));

        $this->actingAs($multi)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->pluck('id')->contains($othersLead->id))
                ->where('assignableUsers', fn ($users) => collect($users)->pluck('id')->contains($other->id)));
    }

    public function test_scope_stays_own_only_when_every_role_is_own_only(): void
    {
        $consultant = $this->makeUser('Consultant');
        $both = User::factory()->create();
        $both->assignRole('Consultant');
        // LF-100640: com o Formando o âmbito é vazio (modo de treino).
        $both->assignRole('RealEstateAgent');

        $this->assertSame([$consultant->id], Lead::visibleScopeIds($consultant));
        $this->assertSame([$both->id], Lead::visibleScopeIds($both));
    }

    /** LF-100503 — auto-atribuição na criação manual: por papel tido, não pelo primeiro. */
    public function test_consultant_creating_a_lead_is_assigned_to_it(): void
    {
        $consultant = $this->makeUser('Consultant');

        $this->actingAs($consultant)->post(route('leads.store'), [
            'name' => 'Manual', 'phone' => '911111111', 'source' => 'centro_lf', 'interest' => 'seguro',
        ])->assertRedirect();

        $lead = Lead::where('name', 'Manual')->latest('id')->firstOrFail();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
    }

    #[DataProvider('distributorRoleOrders')]
    public function test_consultant_who_also_distributes_leaves_a_created_centre_lead_in_the_pool(array $roles): void
    {
        $multi = User::factory()->create();
        foreach ($roles as $role) {
            $multi->assignRole($role);
        }

        $this->actingAs($multi)->post(route('leads.store'), [
            'name' => 'Manual', 'phone' => '922222222', 'source' => 'centro_lf', 'interest' => 'seguro',
        ])->assertRedirect();

        $lead = Lead::where('name', 'Manual')->latest('id')->firstOrFail();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('pool', $lead->pool_state);
    }

    public function test_user_with_only_non_distributor_roles_still_cannot_distribute(): void
    {
        $multi = User::factory()->create();
        $multi->assignRole('Consultant');
        $multi->assignRole('Trainer');
        $other = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($multi)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $other->id])
            ->assertStatus(403);
    }

    /**
     * LF-100503 — o artigo «Centro de Leads» do manual (que a Mida também lê)
     * manda abrir o cartão «Centro de Leads»: chega exatamente a quem a
     * plataforma oferece esse cartão (LF-100250, HomepageNavigationAccess::
     * leadCentre). Os distribuidores sem cartão (Coordenadora Administrativa,
     * Diretora Financeira, Super Gestor(a) de Crédito) ficam de fora de
     * propósito. Calculado papel a papel, para não derivarem outra vez.
     */
    public function test_manual_article_audience_is_the_lead_centre_card_audience(): void
    {
        Role::findOrCreate('SuperAdmin', 'web');
        $this->seed(\Database\Seeders\ManualArticlesSeeder::class);

        $articleRoles = \App\Models\ManualArticle::where('seed_slug', 'centro-de-leads')->firstOrFail()
            ->roles()->pluck('name')->sort()->values()->all();

        $offered = Role::pluck('name')
            ->filter(function ($role) {
                $user = User::factory()->create();
                $user->assignRole($role);

                return \App\Support\HomepageNavigationAccess::leadCentre($user);
            })
            ->sort()->values()->all();

        $this->assertNotEmpty($offered);
        $this->assertSame($offered, $articleRoles);
    }

    /**
     * LF-100503 — [Consultor + Diretor de Equipa] vê a estrutura, não só as
     * suas: basta um papel que não seja «só as suas».
     */
    public function test_consultant_who_is_also_team_director_sees_the_structure(): void
    {
        $multi = User::factory()->create();
        $multi->assignRole('Consultant');
        $multi->assignRole('TeamDirector');
        $sub = User::factory()->create(['supervisor_id' => $multi->id]);
        $sub->assignRole('Consultant');

        $scope = Lead::visibleScopeIds($multi);

        $this->assertNotNull($scope);
        $this->assertEqualsCanonicalizing([$multi->id, $sub->id], $scope);
    }

    /**
     * LF-100503 (revisão 2) — um [Consultor + Diretor de Operações em
     * `propria_estrutura`] fica na sua estrutura no separador Leads (LF-1380),
     * seja qual for o papel que sai primeiro. Aqui o Consultant tem o id mais
     * baixo (setUp), por isso é o primeiro de `getRoleNames()`.
     */
    public function test_restricted_operations_director_with_consultant_first_sees_only_the_structure(): void
    {
        $current = \App\Support\VisibilityScope::settings();
        $current['OperationsDirector'] = \App\Support\VisibilityScope::OWN_STRUCTURE;
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => \App\Support\VisibilityScope::SETTING_KEY],
            ['value' => json_encode($current), 'type' => 'json']
        );

        $od = User::factory()->create(['is_interno' => true]);
        $od->assignRole('Consultant');
        $od->assignRole('OperationsDirector');
        $this->assertSame('Consultant', $od->getRoleNames()->first());

        $sub = User::factory()->create(['supervisor_id' => $od->id]);
        $sub->assignRole('Consultant');
        $foreign = $this->makeUser('Consultant');
        foreach ([$od, $sub, $foreign] as $i => $owner) {
            $this->poolLead(['source' => 'pessoal', 'pool_state' => 'none', 'owner_id' => $owner->id, 'phone' => '91000010' . $i]);
        }

        $this->assertFalse(\App\Http\Controllers\DashboardController::readsWholeNetwork($od));

        $this->actingAs($od)
            ->get(route('dashboard.leads'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resultados.kpis.total', 2)
                ->where('resultados.scope_label', 'Tu e a tua equipa (2 pessoas)'));
    }

    // --- 1ª tentativa / não atendeu / resgatada -------------------------

    public function test_first_attempt_is_stamped(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($consultant)
            ->post(route('leads.attempt', $lead->id), ['outcome' => 'atendeu'])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame(1, $lead->attempt_count);
        $this->assertNotNull($lead->first_attempt_at);
        $this->assertSame('atendeu', $lead->contact_outcome);
        // A successful first contact moves a brand-new lead forward.
        $this->assertSame('contactado', $lead->status);
    }

    public function test_nao_atendeu_after_max_attempts_resgata_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id,
        ]);

        for ($i = 0; $i < Lead::MAX_ATTEMPTS; $i++) {
            $this->actingAs($consultant)
                ->post(route('leads.attempt', $lead->id), ['outcome' => 'nao_atendeu'])
                ->assertRedirect();
        }

        $lead->refresh();
        $this->assertSame('resgatada', $lead->pool_state);
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertNotNull($lead->resgatada_at);
        $this->assertTrue($lead->isResgatada());
        $this->assertSame('resgatadas', $lead->origin());
    }

    public function test_rescue_returns_lead_to_pool_and_allows_redistribution(): void
    {
        $ceo = $this->makeUser('CEO');
        $first = $this->makeUser('Consultant');
        $second = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'pool_state' => 'distributed',
            'assigned_consultant_id' => $first->id,
        ]);

        // Director rescues it.
        $this->actingAs($ceo)->post(route('leads.rescue', $lead->id))->assertRedirect();
        $lead->refresh();
        $this->assertNull($lead->assigned_consultant_id);
        $this->assertSame('resgatada', $lead->pool_state);
        $this->assertTrue($lead->isAvailableInPool());

        // A resgatada lead can be redistributed and STILL reads as resgatada.
        $this->actingAs($ceo)
            ->post(route('leads.distribute', $lead->id), ['assigned_consultant_id' => $second->id])
            ->assertRedirect();
        $lead->refresh();
        $this->assertSame($second->id, $lead->assigned_consultant_id);
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertTrue($lead->isResgatada());
        $this->assertSame('resgatadas', $lead->origin());
    }

    // --- Origin filter + pool visibility --------------------------------

    public function test_pool_lead_is_visible_to_any_consultant(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead(); // owned by nobody, in pool

        // Even though it is neither owned nor assigned to them, the detail loads.
        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertOk();
    }

    /**
     * Desde 24/09 («update leads», Ivo) o sub-menu «Origem da Lead» é só
     * Todas / Centro LF / Microsite: «Leads Resgatadas» já não é um separador
     * (`?origin=resgatadas` cai em «Todas»). Uma lead resgatada continua a
     * existir: aparece em «Todas», marcada como resgatada.
     */
    public function test_a_recovered_lead_shows_under_todas(): void
    {
        $ceo = $this->makeUser('CEO');
        $this->poolLead(['name' => 'Ativa']);
        $this->poolLead(['name' => 'Recuperada', 'pool_state' => 'resgatada', 'resgatada_at' => now()]);

        $names = fn ($leads) => collect($leads)->pluck('name')->sort()->values()->all();

        foreach ([[], ['origin' => 'resgatadas']] as $query) {
            $this->actingAs($ceo)
                ->get(route('leads.index', $query))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('filters.origin', 'todas')
                    ->where('leads', fn ($leads) => $names($leads) === ['Ativa', 'Recuperada'])
                    ->where('leads', fn ($leads) => collect($leads)->firstWhere('name', 'Recuperada')['is_resgatada'] === true
                        && collect($leads)->firstWhere('name', 'Ativa')['is_resgatada'] === false)
                );
        }
    }

    /**
     * LF-100481 — uma resgatada está no centro para ser apanhada
     * (isAvailableInPool), por isso aparece no separador Centro LF, com o selo
     * «Resgatada», e conta no número do separador. De qualquer origem (Q2 por
     * omissão): o que manda é o pool_state, não o `source`.
     */
    public function test_a_rescued_lead_shows_in_centro_lf_with_the_badge(): void
    {
        $consultant = $this->makeUser('Consultant');
        $this->poolLead(['name' => 'Ativa']);
        $this->poolLead(['name' => 'Recuperada', 'pool_state' => 'resgatada', 'resgatada_at' => now()]);
        $this->poolLead(['name' => 'Recuperada microsite', 'source' => 'microsite', 'pool_state' => 'resgatada', 'resgatada_at' => now()]);
        // No centro mas não resgatada nem do Centro LF: fica na sua origem.
        $this->poolLead(['name' => 'Microsite no centro', 'source' => 'microsite']);
        // Resgatada de microsite que voltou a ser apanhada (por este consultor,
        // para ele a ver): já não está no centro, por isso não entra no
        // separador nem no número dele. É o availableInPool() que a tira.
        $this->poolLead(['name' => 'Resgatada reapanhada', 'source' => 'microsite', 'pool_state' => 'distributed',
            'assigned_consultant_id' => $consultant->id, 'resgatada_at' => now()]);

        $expected = ['Ativa', 'Recuperada', 'Recuperada microsite'];
        $names = fn ($leads) => collect($leads)->pluck('name')->sort()->values()->all();

        $this->actingAs($consultant)
            ->get(route('leads.index', ['origin' => 'centro_lf']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.origin', 'centro_lf')
                ->where('leads', fn ($leads) => $names($leads) === $expected)
                ->where('leads', fn ($leads) => collect($leads)->where('is_resgatada', true)->pluck('name')->sort()->values()->all()
                    === ['Recuperada', 'Recuperada microsite'])
                ->where('origins', fn ($origins) => collect($origins)->firstWhere('id', 'centro_lf')['count'] === 3
                    && collect($origins)->firstWhere('id', 'microsite')['count'] === 1)
            );
    }

    /**
     * LF-100481 — o separador e o «Apanhar» seguem a MESMA regra: toda a
     * resgatada que o modelo dá como disponível no centro está no separador,
     * e o número do separador conta-as.
     */
    public function test_centro_lf_tab_counts_every_rescued_lead_available_in_the_pool(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead(['name' => 'Sem resposta', 'pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id]);

        $this->actingAs($ceo)->post(route('leads.rescue', $lead->id))->assertRedirect();
        $this->assertTrue($lead->refresh()->isAvailableInPool());

        $rescuedInPool = Lead::query()->availableInPool()->whereNotNull('resgatada_at')->pluck('id')->all();
        $this->assertSame([$lead->id], $rescuedInPool);

        $this->actingAs($consultant)
            ->get(route('leads.index', ['origin' => 'centro_lf']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leads', fn ($leads) => collect($leads)->where('is_resgatada', true)->pluck('id')->all() === $rescuedInPool
                    && collect($leads)->firstWhere('id', $lead->id)['in_pool'] === true)
                ->where('origins', fn ($origins) => collect($origins)->firstWhere('id', 'centro_lf')['count'] === count($rescuedInPool))
            );
    }

    public function test_priority_and_rating_quick_toggle(): void
    {
        $ceo = $this->makeUser('CEO');
        $lead = $this->poolLead();

        $this->actingAs($ceo)
            ->patch(route('leads.flags', $lead->id), ['priority_flag' => true, 'rating' => 3])
            ->assertRedirect();

        $lead->refresh();
        $this->assertTrue($lead->priority_flag);
        $this->assertSame(3, $lead->rating);
    }

    // --- Security: assign cannot bypass the pool cap --------------------

    public function test_assign_self_to_pool_lead_goes_through_cap_and_sets_pool_state(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $consultant->id])
            ->assertRedirect();

        $lead->refresh();
        $this->assertSame($consultant->id, $lead->assigned_consultant_id);
        // Went through distributeTo(), not a bare write, so the pool lifecycle moved.
        $this->assertSame('distributed', $lead->pool_state);
        $this->assertNotNull($lead->distributed_at);
    }

    public function test_assign_to_pool_lead_cannot_bypass_the_cap(): void
    {
        $consultant = $this->makeUser('Consultant');

        for ($i = 0; $i < Lead::MAX_ACTIVE_POOL_LEADS; $i++) {
            $this->poolLead([
                'phone' => '9200001' . $i,
                'pool_state' => 'distributed',
                'assigned_consultant_id' => $consultant->id,
            ]);
        }
        $extra = $this->poolLead(['phone' => '920999999']);

        // Self-assigning a 6th pool lead via the generic "Atribuir a" dropdown
        // must hit the same cap as "apanhar" — not slip past it.
        $this->actingAs($consultant)
            ->patch(route('leads.assign', $extra->id), ['assigned_consultant_id' => $consultant->id])
            ->assertStatus(422);

        $this->assertNull($extra->fresh()->assigned_consultant_id);
    }

    // --- Security: rescue only recovers genuine pool leads --------------

    public function test_rescue_rejects_a_personal_lead(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');

        $personal = Lead::create([
            'source' => 'pessoal',
            'name' => 'Pessoal',
            'phone' => '930000001',
            'interest' => 'seguro',
            'status' => 'contactado',
            'pool_state' => 'none',
            'owner_id' => $consultant->id,
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($ceo)
            ->post(route('leads.rescue', $personal->id))
            ->assertSessionHasErrors('pool');

        $personal->refresh();
        $this->assertSame($consultant->id, $personal->assigned_consultant_id);
        $this->assertSame('none', $personal->pool_state);
        $this->assertNull($personal->resgatada_at);
    }

    public function test_rescue_rejects_a_microsite_lead(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');

        $micro = Lead::create([
            'source' => 'microsite',
            'name' => 'Microsite',
            'phone' => '930000002',
            'interest' => 'financiamento',
            'status' => 'contactado',
            'pool_state' => 'none',
            'assigned_consultant_id' => $consultant->id,
        ]);

        $this->actingAs($ceo)
            ->post(route('leads.rescue', $micro->id))
            ->assertSessionHasErrors('pool');

        $this->assertSame($consultant->id, $micro->fresh()->assigned_consultant_id);
    }

    // --- Security: unclaimed pool leads are not mutable -----------------

    public function test_consultant_cannot_move_an_unclaimed_pool_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead(); // in the pool, owned/assigned to nobody

        $this->actingAs($consultant)
            ->patch(route('leads.move', $lead->id), ['status' => 'ganho'])
            ->assertStatus(403);

        $this->assertSame('novo', $lead->fresh()->status);
    }

    /**
     * LF-100657 (auditoria #48): registar uma tentativa é uma escrita. Numa
     * lead da bolsa (ou sem dono) por apanhar, um consultor de fora não pode
     * mexer no attempt_count, no resultado, no estado nem deixar nota — o
     * ecrã nem lhe mostra o formulário, mas o POST directo passava.
     */
    public function test_consultant_cannot_record_an_attempt_on_an_unclaimed_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $pool = $this->poolLead();
        $unowned = $this->poolLead(['pool_state' => 'none', 'phone' => '910000001']);
        $this->assertTrue($pool->isAvailableInPool());
        $this->assertTrue($unowned->isUnowned());

        foreach ([$pool, $unowned] as $lead) {
            $this->actingAs($consultant)
                ->post(route('leads.attempt', $lead->id), ['outcome' => 'atendeu', 'note' => 'falei com ela'])
                ->assertStatus(403);

            $lead->refresh();
            $this->assertSame(0, (int) $lead->attempt_count);
            $this->assertNull($lead->contact_outcome);
            $this->assertNull($lead->first_attempt_at);
            $this->assertSame('novo', $lead->status);
        }

        // Âncora: depois de a apanhar, a mesma pessoa regista a tentativa.
        $pool->update(['pool_state' => 'distributed', 'assigned_consultant_id' => $consultant->id]);
        $this->actingAs($consultant)
            ->post(route('leads.attempt', $pool->id), ['outcome' => 'atendeu'])
            ->assertRedirect();
        $this->assertSame(1, (int) $pool->fresh()->attempt_count);
    }

    public function test_consultant_cannot_convert_an_unclaimed_pool_lead(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead(['interest' => 'financiamento']);

        $this->actingAs($consultant)
            ->post(route('leads.convert', $lead->id))
            ->assertStatus(403);

        $this->assertNull($lead->fresh()->proposal_id);
    }

    public function test_consultant_can_still_view_and_claim_an_unclaimed_pool_lead(): void
    {
        // View + claim must keep working — only mutation is locked behind ownership.
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead();

        $this->actingAs($consultant)->get(route('leads.show', $lead->id))->assertOk();
        $this->actingAs($consultant)->post(route('leads.claim', $lead->id))->assertRedirect();

        $this->assertSame($consultant->id, $lead->fresh()->assigned_consultant_id);
    }

    // --- Security: another consultant's OWNED lead is invisible ---------
    //
    // The three tests below are the negative half of the visibility guards.
    // Every other test in this file uses a pool/unowned lead, which reaches the
    // viewer through availableInPool() / isAvailableInPool() and therefore never
    // exercises the owner_id restriction at all. A lead owned by someone else AND
    // outside the pool is the only fixture that does.

    /** A lead owned by another consultant, deliberately NOT in the pool. */
    private function foreignOwnedLead(User $owner, array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'centro_lf',
            'name' => 'Lead do Outro Consultor',
            'phone' => '919999999',
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner->id,
            'assigned_consultant_id' => $owner->id,
            // 'none', NOT null: pool_state is a NOT NULL enum. This keeps the
            // lead out of the pool, so availableInPool() cannot short-circuit
            // the owner_id check the way it does for every other fixture here.
            'pool_state' => 'none',
        ], $overrides));
    }

    public function test_a_consultant_never_sees_another_consultants_owned_lead(): void
    {
        // Guards applyScope(): dropping its whereIn('owner_id'/'assigned_consultant_id')
        // would show every consultant the entire company lead pipeline.
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');

        $mine = $this->poolLead(['name' => 'Minha', 'phone' => '911111111']);
        $theirs = $this->foreignOwnedLead($other);

        $this->actingAs($consultant)
            ->get(route('leads.index'))
            ->assertInertia(function (AssertableInertia $page) use ($mine, $theirs) {
                $ids = collect($page->toArray()['props']['leads'])->pluck('id')->all();

                // Positive control: the pool lead IS on the board, so an empty
                // board cannot be what makes this test pass.
                $this->assertContains($mine->id, $ids, 'The pool lead should be visible on the board.');
                $this->assertNotContains(
                    $theirs->id,
                    $ids,
                    "Another consultant's owned lead leaked onto this consultant's board."
                );
            });
    }

    public function test_a_consultant_gets_403_on_another_consultants_owned_lead(): void
    {
        // Guards findScopedLead()'s abort(403), reached by show/assign/claim/
        // distribute/recordAttempt/rescue. No other test executes that branch,
        // because they all pass a pool or unowned lead that short-circuits first.
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');
        $lead = $this->foreignOwnedLead($other);

        $this->actingAs($consultant)
            ->get(route('leads.show', $lead->id))
            ->assertForbidden();
    }

    public function test_a_consultant_report_excludes_another_consultants_owned_lead(): void
    {
        // Guards applyOwnedScope(), which had no coverage at all: it is a second,
        // separate copy of the owner_id restriction feeding the /leads/relatorio
        // KPIs, so the index test above would not catch its removal.
        $consultant = $this->makeUser('Consultant');
        $other = $this->makeUser('Consultant');

        $this->foreignOwnedLead($other, ['status' => 'ganho']);
        $this->foreignOwnedLead($other, ['name' => 'Outra', 'phone' => '919999998']);

        $this->actingAs($consultant)
            ->get(route('leads.report'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Leads/Report')
                // The acting consultant owns nothing, so every KPI must be zero.
                ->where('summary.total', 0)
                ->where('summary.ganho', 0)
                ->etc()
            );
    }

    // --- Merge lock: every mutating action stays on findOwnedLead -------

    /**
     * The whole mutating surface, in one test, against an unclaimed pool lead.
     *
     * This exists because of a merge-order hazard, not a code bug. Fase 2 (#166)
     * branched off #146 before findOwnedLead() was introduced and never touched
     * LeadController, so its copy of the file still routed all five mutating
     * actions through the looser findScopedLead() — which accepts pool
     * availability as access. Merging in the wrong order, or resolving a future
     * conflict in this file by taking the fase-2 side, silently reopens
     * "mutate someone else's unclaimed pool lead".
     *
     * move and convert already had single-action tests; update, sinalizar and
     * nota did not. Covering all five together means the lock fails loudly for
     * whichever action a bad resolution regresses.
     */
    public function test_consultant_cannot_mutate_an_unclaimed_pool_lead_through_any_action(): void
    {
        $consultant = $this->makeUser('Consultant');
        $lead = $this->poolLead([
            'interest' => 'financiamento',
            'notes' => 'intacta',
        ]);

        $this->actingAs($consultant);

        // Every one of these is a findOwnedLead() call site on #146.
        $this->put(route('leads.update', $lead->id), [
            'name' => 'Roubada', 'phone' => '912222222', 'interest' => 'seguro', 'status' => 'novo',
        ])->assertStatus(403);
        $this->patch(route('leads.move', $lead->id), ['status' => 'ganho'])->assertStatus(403);
        $this->patch(route('leads.flags', $lead->id), ['priority_flag' => true, 'rating' => 5])->assertStatus(403);
        $this->post(route('leads.note', $lead->id), ['note' => 'minha'])->assertStatus(403);
        $this->post(route('leads.convert', $lead->id))->assertStatus(403);

        // Nothing was written by any of them.
        $lead->refresh();
        $this->assertSame('Pool Lead', $lead->name);
        $this->assertSame('novo', $lead->status);
        $this->assertFalse((bool) $lead->priority_flag);
        $this->assertSame(0, (int) $lead->rating);
        $this->assertSame('intacta', $lead->notes);
        $this->assertNull($lead->proposal_id);

        // The lead is still in the pool for whoever legitimately claims it.
        $this->assertTrue($lead->isAvailableInPool());
    }
}
