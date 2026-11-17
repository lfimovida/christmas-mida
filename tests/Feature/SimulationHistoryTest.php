<?php

namespace Tests\Feature;

use App\Models\InternalCreditSimulation;
use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1404 — histórico das simulações internas (/simulacoes/historico): o
 * próprio vê as suas (seguros e crédito), o superior vê a sua estrutura pela
 * regra que já existe (User::getTeamMembers), e nada disto cria leads.
 */
class SimulationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $ddj;
    private User $de;
    private User $consultant;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-10-20 12:00:00');

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ddj = $this->user('JuniorDistrictDirector', 'Diana DDJ');
        $this->de = $this->user('TeamDirector', 'Duarte DE', $this->ddj);
        $this->consultant = $this->user('Consultant', 'Carla Consultora', $this->de);
        // Fora da estrutura: nunca aparece a ninguém acima.
        $this->other = $this->user('Consultant', 'Óscar Outro');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, string $name, ?User $supervisor = null, bool $insurance = true): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'supervisor_id' => $supervisor?->id,
            'can_access_insurance' => $insurance,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function insurance(User $user, string $when = '2026-10-10 10:00:00', string $type = 'health'): Simulation
    {
        $sim = Simulation::create([
            'simulation_type' => $type,
            'is_public' => false,
            'email' => 'cliente@example.test',
            'phone' => '910000000',
            'user_id' => $user->id,
            'form_data' => ['nif' => '123456789', 'saude' => 'resposta sensível'],
            'premium_fractioned' => 12.5,
            'capital' => '50000',
        ]);
        $sim->forceFill(['created_at' => $when])->save();

        return $sim;
    }

    private function credit(User $user, string $when = '2026-10-11 10:00:00'): InternalCreditSimulation
    {
        $sim = InternalCreditSimulation::create([
            'user_id' => $user->id,
            'financing_type' => 'aquisicao',
            'loan_amount' => 150000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'holders' => 1,
        ]);
        $sim->forceFill(['created_at' => $when])->save();

        return $sim;
    }

    public function test_a_consultant_sees_only_their_own_insurance_and_credit_simulations(): void
    {
        $this->insurance($this->consultant);
        $this->credit($this->consultant);
        $this->insurance($this->de);
        $this->credit($this->other);

        $this->actingAs($this->consultant)->get(route('simulations.history'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Simulations/History')
                ->has('simulations.data', 2)
                ->where('simulations.data.0.kind', 'credit')
                ->where('simulations.data.0.type', 'Aquisição')
                ->where('simulations.data.1.kind', 'insurance')
                ->where('simulations.data.1.can_open', true)
                ->where('members', [])
                ->has('summary', 1)
            );
    }

    public function test_the_ddj_sees_the_whole_subtree_with_counts_per_person(): void
    {
        $this->insurance($this->consultant);
        $this->credit($this->consultant);
        $this->credit($this->consultant, '2026-10-12 09:00:00');
        $this->insurance($this->de);
        $this->credit($this->other);

        $response = $this->actingAs($this->ddj)->get(route('simulations.history'));

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('simulations.data', 4)
            ->has('members', 3)
            ->has('summary', 3)
        );

        $props = $response->viewData('page')['props'];
        $summary = collect($props['summary'])->keyBy('user_id');
        $this->assertSame(['insurance' => 1, 'credit' => 2, 'total' => 3], collect($summary[$this->consultant->id])->only('insurance', 'credit', 'total')->all());
        $this->assertSame(1, $summary[$this->de->id]['insurance']);
        $this->assertArrayNotHasKey($this->other->id, $summary->all());

        // O superior não abre o detalhe (form_data do cliente) de outra pessoa,
        // e nada do cliente viaja na lista.
        foreach ($props['simulations']['data'] as $row) {
            $this->assertFalse($row['can_open']);
            $this->assertArrayNotHasKey('email', $row);
            $this->assertArrayNotHasKey('form_data', $row);
        }
        $this->assertStringNotContainsString('cliente@example.test', $response->getContent());
        $this->assertStringNotContainsString('123456789', $response->getContent());
    }

    public function test_the_team_director_sees_direct_reports_and_member_filter_is_bounded_to_scope(): void
    {
        $this->credit($this->consultant);
        $this->credit($this->ddj);
        $this->credit($this->other);

        $this->actingAs($this->de)->get(route('simulations.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('simulations.data', 1)->has('members', 2));

        $this->actingAs($this->de)->get(route('simulations.history', ['membro' => $this->consultant->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 1)
                ->where('filters.membro', $this->consultant->id)
                ->has('summary', 1)
            );

        // Um membro fora da estrutura não abre a dele: cai no âmbito inteiro.
        $this->actingAs($this->de)->get(route('simulations.history', ['membro' => $this->other->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 1)
                ->where('simulations.data.0.user_id', $this->consultant->id)
                ->where('filters.membro', null)
            );
    }

    /**
     * LF-100572 — most of the network has no supervisor_id (on DEV 348 of 382
     * consultants), so a subtree left the CEO with 19 of 414 people. The CEO
     * and every coordinator read the whole network, as the dashboard does for
     * the coordinators (LF-100341).
     */
    public function test_the_ceo_and_every_coordinator_see_people_without_a_supervisor(): void
    {
        $this->credit($this->other);
        $this->insurance($this->consultant);

        // SuperAdmin gets the CEO's homepage, card included.
        foreach (['CEO', 'SuperAdmin', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
            $viewer = $this->user($role, "Vera {$role}");

            $response = $this->actingAs($viewer)->get(route('simulations.history'));

            $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 2)
                ->where('network', true)
            );
            $props = $response->viewData('page')['props'];
            $this->assertContains($this->other->id, collect($props['simulations']['data'])->pluck('user_id')->all(), $role);
            $this->assertContains($this->other->id, collect($props['members'])->pluck('id')->all(), $role);

            // The member filter accepts anyone in the network.
            $this->actingAs($viewer)->get(route('simulations.history', ['membro' => $this->other->id]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('simulations.data', 1)
                    ->where('filters.membro', $this->other->id)
                );
        }
    }

    /**
     * LF-100572 (validation) — coordinators read the whole network except the
     * CEO's own simulations, as LF-100341 decided for production. The CEO and
     * SuperAdmin still see them.
     */
    public function test_coordinators_do_not_see_the_ceo_simulations(): void
    {
        Role::findOrCreate('CEO', 'web');
        $ceo = $this->user('CEO', 'Francisca CEO');
        $this->insurance($ceo);
        $this->credit($ceo);
        $this->credit($this->other);

        foreach (['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
            $viewer = $this->user($role, "Vera {$role}");

            $props = $this->actingAs($viewer)->get(route('simulations.history'))->viewData('page')['props'];
            $this->assertSame([$this->other->id], collect($props['simulations']['data'])->pluck('user_id')->all(), $role);
            $this->assertNotContains($ceo->id, collect($props['members'])->pluck('id')->all(), $role);
            $this->assertNotContains($ceo->id, collect($props['summary'])->pluck('user_id')->all(), $role);

            // Asking for the CEO by id falls back to the coordinator's scope.
            $props = $this->actingAs($viewer)->get(route('simulations.history', ['membro' => $ceo->id]))->viewData('page')['props'];
            $this->assertNull($props['filters']['membro'], $role);
            $this->assertNotContains($ceo->id, collect($props['simulations']['data'])->pluck('user_id')->all(), $role);
        }

        Role::findOrCreate('SuperAdmin', 'web');
        foreach ([$ceo, $this->user('SuperAdmin', 'Sara Admin')] as $viewer) {
            $props = $this->actingAs($viewer)->get(route('simulations.history'))->viewData('page')['props'];
            $this->assertCount(3, $props['simulations']['data']);
            $this->assertContains($ceo->id, collect($props['summary'])->pluck('user_id')->all());
        }
    }

    public function test_network_counts_list_only_the_people_who_simulated(): void
    {
        Role::findOrCreate('CEO', 'web');
        $ceo = $this->user('CEO', 'Francisca CEO');
        $this->credit($this->other);
        $this->credit($this->other, '2026-10-12 10:00:00');

        $response = $this->actingAs($ceo)->get(route('simulations.history'));

        $summary = collect($response->viewData('page')['props']['summary']);
        // 414 rows of zeros would bury the few who simulated.
        $this->assertSame([$this->other->id], $summary->pluck('user_id')->all());
        $this->assertSame(2, $summary->first()['credit']);
    }

    public function test_mida_describes_the_network_scope_to_the_ceo_and_the_team_scope_to_a_director(): void
    {
        Role::findOrCreate('CEO', 'web');
        $ceo = $this->user('CEO', 'Francisca CEO');

        $this->assertStringContainsString('do próprio e de toda a rede', \App\Services\Mida\MidaSystemPrompt::platformMap($ceo));
        $this->assertStringContainsString('para quem tem equipa, da sua estrutura', \App\Services\Mida\MidaSystemPrompt::platformMap($this->de));
    }

    public function test_a_team_director_still_sees_only_the_company_rule_not_the_network(): void
    {
        $this->credit($this->other);

        $this->actingAs($this->de)->get(route('simulations.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 0)
                ->where('network', false)
                ->has('members', 2)
            );
    }

    public function test_period_and_type_filters(): void
    {
        $this->insurance($this->consultant, '2026-09-15 10:00:00');
        $this->credit($this->consultant, '2026-10-02 10:00:00');
        $this->insurance($this->consultant, '2026-10-03 10:00:00');

        // Omissão: o mês corrente.
        $this->actingAs($this->consultant)->get(route('simulations.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 2)
                ->where('filters.de', '2026-10-01')
                ->where('filters.ate', '2026-10-20')
            );

        $this->actingAs($this->consultant)->get(route('simulations.history', ['de' => '2026-09-01', 'ate' => '2026-09-30']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('simulations.data', 1)->where('simulations.data.0.kind', 'insurance'));

        $this->actingAs($this->consultant)->get(route('simulations.history', ['tipo' => 'credit', 'de' => '2026-09-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('simulations.data', 1)->where('simulations.data.0.kind', 'credit'));

        // «de» depois do «até» troca-se; data inválida cai na omissão.
        $this->actingAs($this->consultant)->get(route('simulations.history', ['de' => '2026-10-31', 'ate' => '2026-09-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('simulations.data', 3)->where('filters.de', '2026-09-01'));
        $this->actingAs($this->consultant)->get(route('simulations.history', ['de' => 'ontem']))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('filters.de', '2026-10-01'));
    }

    public function test_a_credit_only_user_sees_credit_but_never_insurance(): void
    {
        $creditOnly = $this->user('Consultant', 'Célia Crédito', null, false);
        $this->insurance($creditOnly);
        $this->credit($creditOnly);

        $this->actingAs($creditOnly)->get(route('simulations.history', ['tipo' => 'insurance']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 1)
                ->where('simulations.data.0.kind', 'credit')
                ->where('filters.tipo', 'credit')
                ->where('canSeeInsurance', false)
            );
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('simulations.history'))->assertRedirect(route('login'));
    }

    public function test_the_internal_credit_simulator_records_a_summary_without_client_data_and_no_lead(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andReturn(['monthly' => 20.0, 'annual' => 240.0, 'raw' => []]);
        });

        $this->actingAs($this->consultant)->postJson(route('credit-simulator.internal.simulate'), [
            'loan_amount' => 150000,
            'acquisition_value' => 200000,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
            'birth_date_2' => '1990-02-20',
            'income_1' => 1500,
        ])->assertOk();

        $row = InternalCreditSimulation::sole();
        $this->assertSame($this->consultant->id, $row->user_id);
        $this->assertSame('aquisicao', $row->financing_type);
        $this->assertSame('150000.00', $row->loan_amount);
        $this->assertSame(25, $row->term_years);
        $this->assertSame(2, $row->holders);
        // Nenhuma coluna para rendimento ou data de nascimento.
        $this->assertSame(
            ['id', 'user_id', 'financing_type', 'loan_amount', 'acquisition_value', 'term_years', 'holders', 'created_at', 'updated_at'],
            array_keys($row->getAttributes())
        );
        $this->assertSame(0, Lead::count());
    }

    public function test_a_failed_internal_simulation_records_nothing(): void
    {
        $this->actingAs($this->consultant)->postJson(route('credit-simulator.internal.simulate'), [
            'loan_amount' => 150000,
            'term_years' => 99,
            'birth_date_1' => '1988-01-15',
        ])->assertStatus(422);

        $this->assertSame(0, InternalCreditSimulation::count());
    }

    private function mockInsurer(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andReturn(['monthly' => 20.0, 'annual' => 240.0, 'raw' => []]);
        });
    }

    private const PAYLOAD = [
        'loan_amount' => 150000,
        'acquisition_value' => 200000,
        'term_years' => 25,
        'birth_date_1' => '1988-01-15',
    ];

    public function test_a_trainee_in_training_mode_simulates_but_saves_no_history(): void
    {
        $this->mockInsurer();
        Role::findOrCreate('Trainee', 'web');
        $trainee = $this->user('Trainee', 'Tiago Formando');

        $this->actingAs($trainee)->postJson(route('credit-simulator.internal.simulate'), self::PAYLOAD)
            ->assertOk()
            ->assertJsonCount(4, 'scenarios');

        $this->assertSame(0, InternalCreditSimulation::count());
    }

    public function test_a_failed_history_write_still_returns_the_simulation(): void
    {
        $this->mockInsurer();
        InternalCreditSimulation::creating(function () {
            throw new \RuntimeException('BD indisponível');
        });

        $this->actingAs($this->consultant)->postJson(route('credit-simulator.internal.simulate'), self::PAYLOAD)
            ->assertOk()
            ->assertJsonCount(4, 'scenarios');

        $this->assertSame(0, InternalCreditSimulation::count());
    }

    public function test_public_site_simulations_made_while_logged_in_are_not_internal_history(): void
    {
        $this->insurance($this->consultant);
        $public = $this->insurance($this->consultant, '2026-10-12 10:00:00', 'vp');
        $public->forceFill(['is_public' => true])->save();

        $this->actingAs($this->consultant)->get(route('simulations.history'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('simulations.data', 1)
                ->where('simulations.data.0.type', 'health')
                ->where('summary.0.insurance', 1)
            );
    }
}
