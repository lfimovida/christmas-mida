<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use Database\Seeders\FamilyRelationshipSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100177 — the health simulator's rules used to live only in the browser
 * (and the «cônjuge ≥ 16» one was dead code there). The Real Vida API quotes
 * anything it is sent, so the four health endpoints now validate the request
 * before spending a token on it. Also covers the premium summary that was
 * NULL for every saved health simulation, and the RVS credentials being read
 * through config() instead of env().
 */
class HealthSimulatorValidationTest extends TestCase
{
    use RefreshDatabase;

    private const SIMPLES_ANNUAL = 151.1125914375;
    private const COMPLETO_ANNUAL = 403.9012333125;
    private const TOTAL_ANNUAL = 1205.3416134375;

    /** Flip to have the faked API mark Completo as `melhorOpcao`. */
    private bool $recommendCompleto = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(FamilyRelationshipSeeder::class);

        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            // Closure so a test can change $recommendCompleto after setUp.
            '*sims/health/aggregate/ext*' => fn () => Http::response($this->apiResponse($this->recommendCompleto), 200),
        ]);
    }

    /**
     * Eloquent create() does not read the column defaults back, so the
     * in-memory user actingAs() hands to the guard has can_access_insurance
     * NULL and CanAccessInsurance would 404 it.
     */
    private function staffUser(): User
    {
        return User::factory()->create(['can_access_insurance' => true]);
    }

    /** Shape of the real answer for one person aged 31 (LF-100173 evidence, call A). */
    private function apiResponse(bool $recommendCompleto = false): array
    {
        $plan = fn (int $tipo, float $premioTotal, bool $melhorOpcao = false) => [
            'tipo' => $tipo,
            'premioComercial' => 140.5698525,
            'premioTotal' => $premioTotal,
            'melhorOpcao' => $melhorOpcao,
            'coberturasObrigatorias' => [
                ['codigo' => 0, 'idade' => 0, 'descricao' => 'COBERTURA PRINCIPAL', 'capital' => 0, 'premioTotal' => 145.050357375],
                ['codigo' => 19, 'idade' => 0, 'descricao' => 'CMP SAUDE 3', 'capital' => 0, 'premioTotal' => 6.0622340625],
            ],
            'coberturasOpcionais' => [],
        ];

        return [
            'descontoTomador' => 0,
            'opcoesPlano' => [
                $plan(40, self::SIMPLES_ANNUAL),
                $plan(41, self::COMPLETO_ANNUAL, $recommendCompleto),
                $plan(42, self::TOTAL_ANNUAL),
            ],
            'opcoesPlanoAgregado' => [],
            'inem' => 0.05,
            'impostoSelo' => 0.025,
            'descontos' => [],
            'premioComercial' => 110,
        ];
    }

    /** What SimulatorHealth.jsx posts for the public simulator. */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'policyHolderNIF' => '',
            'policyHolderNIFIsForeign' => false,
            'policyHolderAge' => '31',
            'amount' => '0',
            'houseHolders' => [],
            'email' => 'visitante@example.invalid',
            'phone' => '',
            'marketing_consent' => false,
        ], $overrides);
    }

    private function assertRealVidaWasNotQuoted(): void
    {
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'sims/health'));
    }

    // ---------------------------------------------------------------- spouse

    public function test_a_spouse_under_16_is_rejected_before_real_vida_is_called(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => 15, 'relationship' => 2]],
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Idade do cônjuge deve ser igual ou superior a 16 anos');
        $this->assertArrayHasKey('houseHolders.0.age', $response->json('errors'), 'The error must point at the row so the form can show it inline.');

        $this->assertRealVidaWasNotQuoted();
        $this->assertSame(0, Simulation::count());
    }

    public function test_the_spouse_rule_also_fires_when_the_browser_sends_the_relationship_as_a_string(): void
    {
        // The dropdown value comes from family_relationships.rv_code and reaches
        // the server as "2" — the string the dead `=== 2` check never matched.
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => '15', 'relationship' => '2']],
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Idade do cônjuge deve ser igual ou superior a 16 anos');

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_a_spouse_aged_16_is_accepted(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => '16', 'relationship' => '2']],
        ]));

        $response->assertOk()->assertJsonPath('success', true);
    }

    public function test_a_child_under_16_is_not_a_spouse_and_is_accepted(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => '3', 'relationship' => '3']],
        ]));

        $response->assertOk()->assertJsonPath('success', true);
    }

    // ------------------------------------------------------- policyholder age

    public function test_a_policyholder_over_66_is_rejected(): void
    {
        // The API happily quoted 70 during the LF-100173 review.
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'policyHolderAge' => '70',
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Limite de idade entre os 18 e os 66 anos');

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_a_policyholder_under_18_is_rejected(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'policyHolderAge' => '17',
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Limite de idade entre os 18 e os 66 anos');

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_the_age_bounds_are_inclusive(): void
    {
        $this->postJson(route('simulate-health-public'), $this->payload(['policyHolderAge' => '18']))->assertOk();
        $this->postJson(route('simulate-health-public'), $this->payload(['policyHolderAge' => '66']))->assertOk();
    }

    // -------------------------------------------------------------- household

    public function test_an_unknown_relationship_code_is_rejected(): void
    {
        foreach (['1', '5', '9', 'conjuge'] as $code) {
            $response = $this->postJson(route('simulate-health-public'), $this->payload([
                'houseHolders' => [['age' => '40', 'relationship' => $code]],
            ]));

            $response->assertStatus(422)
                ->assertJsonPath('error', 'Selecione o grau de parentesco');
        }

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_a_household_member_without_an_age_is_rejected(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => '', 'relationship' => '3']],
        ]));

        $response->assertStatus(422)->assertJsonPath('error', 'Introduza a idade');

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_a_request_with_nobody_in_it_is_a_422_not_a_500(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'policyHolderAge' => '',
            'houseHolders' => [],
        ]));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Indique a idade do tomador ou o agregado familiar');

        $this->assertRealVidaWasNotQuoted();
    }

    public function test_the_blank_household_row_the_form_posts_is_ignored(): void
    {
        // HouseholdInput mounts with age "" / relationship "" and reports it up
        // even while the household toggle is off.
        $response = $this->postJson(route('simulate-health-public'), $this->payload([
            'houseHolders' => [['age' => '', 'relationship' => '']],
        ]));

        $response->assertOk()->assertJsonPath('success', true);
    }

    // ------------------------------------------------------------ all 4 routes

    public function test_all_four_health_endpoints_apply_the_same_rules(): void
    {
        $user = $this->staffUser();
        $badSpouse = $this->payload(['houseHolders' => [['age' => '15', 'relationship' => '2']]]);

        $this->postJson(route('simulate-health-public'), $badSpouse)->assertStatus(422);
        $this->postJson(route('simulate-health-rvs-public'), $badSpouse)->assertStatus(422);
        $this->actingAs($user)->postJson(route('simulate-health'), $badSpouse)->assertStatus(422);
        $this->actingAs($user)->postJson(route('simulate-health-rvs'), $badSpouse)->assertStatus(422);

        $this->assertRealVidaWasNotQuoted();
        $this->assertSame(0, Simulation::count());
    }

    // ---------------------------------------------------------- premium_total

    public function test_a_saved_health_simulation_records_the_cheapest_plan_premium(): void
    {
        $this->postJson(route('simulate-health-public'), $this->payload())->assertOk();

        $simulation = Simulation::sole();

        $this->assertSame('health', $simulation->simulation_type);
        $this->assertEquals(151.11, $simulation->premium_total, 'premium_total must be the Simples premioTotal (annual).');
        $this->assertEquals(12.59, $simulation->premium_fractioned, 'premium_fractioned must be the monthly twelfth the screens show.');
    }

    public function test_a_saved_health_simulation_records_the_recommended_plan_when_the_api_marks_one(): void
    {
        $this->recommendCompleto = true;

        $this->postJson(route('simulate-health-rvs-public'), $this->payload(['amount' => '30']))->assertOk();

        $simulation = Simulation::sole();

        $this->assertEquals(403.90, $simulation->premium_total);
        $this->assertEquals(33.66, $simulation->premium_fractioned);
    }

    public function test_an_authenticated_health_simulation_also_records_the_premium(): void
    {
        $this->actingAs($this->staffUser())
            ->postJson(route('simulate-health'), $this->payload())
            ->assertOk();

        $this->assertEquals(151.11, Simulation::sole()->premium_total);
    }

    // ------------------------------------------------------------- credentials

    public function test_real_vida_credentials_are_read_from_config_not_env(): void
    {
        config([
            'services.real_vida.vp.username' => 'config-user',
            'services.real_vida.vp.password' => 'config-pass',
        ]);

        $this->postJson(route('simulate-health-public'), $this->payload())->assertOk();

        Http::assertSent(function (ClientRequest $request) {
            return str_contains($request->url(), 'authentication/authenticate')
                && $request['Username'] === 'config-user'
                && $request['Password'] === 'config-pass';
        });
    }
}
