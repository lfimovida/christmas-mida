<?php

namespace Tests\Feature;

use App\Models\CreditSimulationLead;
use App\Models\User;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-264 — o simulador de crédito genérico, público e privado.
 *
 * Público: o lead vem PRIMEIRO — sem lead guardado em sessão não há página de
 * resultados. Privado: aberto a todos os perfis internos, sem lead. Nos dois,
 * a cotação do seguro de vida degrada graciosamente quando o SOAP falha.
 */
class CreditSimulatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function validPublicPayload(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'Maria Exemplo',
            'client_email' => 'maria@example.com',
            'client_phone' => '912345678',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'birth_date_2' => null,
        ], $overrides);
    }

    private function mockInsurerQuote(float $monthly = 23.45, ?int $times = null): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) use ($monthly, $times) {
            $expectation = $mock->shouldReceive('quoteMonthly')
                ->andReturn(['monthly' => $monthly, 'annual' => $monthly * 12, 'raw' => []]);
            if ($times !== null) {
                $expectation->times($times);
            }
        });
    }

    private function mockInsurerFailure(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->andThrow(new RuntimeException('SOAP em baixo'));
        });
    }

    // ---------------------------------------------------------------- público

    public function test_the_public_form_page_renders(): void
    {
        $this->get(route('credit-simulator.public'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimularCredito'));
    }

    public function test_results_are_only_reachable_after_the_lead(): void
    {
        // Sem lead em sessão, a página de resultados devolve ao formulário.
        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));

        $this->assertSame(0, CreditSimulationLead::count());
    }

    public function test_the_public_flow_stores_the_lead_then_shows_the_results(): void
    {
        // Uma única cotação SOAP por lead: o refresh dos resultados reutiliza
        // o prémio guardado em sessão.
        $this->mockInsurerQuote(23.45, times: 1);

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->assertDatabaseHas('credit_simulation_leads', [
            'name' => 'Maria Exemplo',
            'email' => 'maria@example.com',
            'phone' => '912345678',
            'data_consent' => 1,
            'privacy_consent' => 1,
            'marketing_consent' => 0,
            'term_years' => 30,
        ]);

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->has('scenarios', 4)
                ->where('scenarios.0.type', 'variavel_6m')
                ->where('scenarios.3.type', 'fixa')
                ->where('scenarios.0.banks.0.seguro_vida', '23,45')
                ->where('scenarios.0.banks.0.seguro_vida_fonte', 'simulador_lf')
                ->where('insuranceUnavailable', false)
            );

        // Refresh: continua OK e NÃO volta a bater no segurador (o mock exige
        // exatamente uma chamada).
        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scenarios.0.banks.0.seguro_vida', '23,45'));
    }

    public function test_the_marketing_consent_is_optional_but_persisted(): void
    {
        $this->mockInsurerQuote();

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $this->assertDatabaseHas('credit_simulation_leads', [
            'email' => 'maria@example.com',
            'marketing_consent' => 1,
        ]);
    }

    public function test_without_the_rgpd_consents_no_lead_is_stored(): void
    {
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'data_consent' => false,
        ]))->assertSessionHasErrors('data_consent');

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'privacy_consent' => false,
        ]))->assertSessionHasErrors('privacy_consent');

        $this->assertSame(0, CreditSimulationLead::count());
        // E sem lead, os resultados continuam fechados.
        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));
    }

    public function test_a_failed_insurance_quote_degrades_gracefully(): void
    {
        $this->mockInsurerFailure();

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->has('scenarios', 4)
                ->where('scenarios.0.banks.0.seguro_vida', '')
                ->where('insuranceUnavailable', true)
            );
    }

    // ---------------------------------------------------------------- privado

    public function test_the_internal_simulator_is_open_to_every_internal_role(): void
    {
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'Trainee', 'FinancialDirector'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
            $user = User::factory()->create();
            $user->assignRole($roleName);

            $this->actingAs($user)
                ->get(route('credit-simulator.internal'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Simulate/CreditSimulator'));

            auth()->logout();
        }
    }

    public function test_guests_cannot_reach_the_internal_simulator(): void
    {
        $this->get(route('credit-simulator.internal'))->assertRedirect(route('login'));
    }

    public function test_the_internal_simulate_endpoint_returns_the_scenarios(): void
    {
        $this->mockInsurerQuote(19.90);
        Role::findOrCreate('Consultant', 'web');
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $response = $this->actingAs($user)->postJson(route('credit-simulator.internal.simulate'), [
            'loan_amount' => 150000,
            'acquisition_value' => null,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
            'birth_date_2' => null,
        ]);

        $response->assertOk()
            ->assertJsonPath('insurance_unavailable', false)
            ->assertJsonPath('scenarios.0.banks.0.seguro_vida', '19,90')
            ->assertJsonCount(4, 'scenarios');

        // Interno é auto-contido: simular nunca cria leads nem processos.
        $this->assertSame(0, CreditSimulationLead::count());
    }

    public function test_the_internal_simulate_endpoint_validates_inputs(): void
    {
        Role::findOrCreate('Consultant', 'web');
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $this->actingAs($user)->postJson(route('credit-simulator.internal.simulate'), [
            'loan_amount' => 150000,
            'term_years' => 99, // acima do teto do segurador
            'birth_date_1' => '1988-01-15',
        ])->assertStatus(422)->assertJsonValidationErrors('term_years');
    }

    // ------------------------------------------------------------ visibilidade

    /**
     * O cartão da homepage tem de existir em TODOS os ficheiros de
     * responsabilidades (precedente do manual, LF-264) — incluindo a área do
     * CEO (grupo Gestão de Crédito).
     */
    public function test_the_homepage_card_is_wired_into_every_role_file(): void
    {
        $dir = resource_path('js/Components/Homepage/Responsibilities');
        $roleFiles = glob($dir.'/*.jsx');
        $this->assertNotEmpty($roleFiles);

        foreach ($roleFiles as $file) {
            $this->assertStringContainsString(
                'CreditSimulatorCard',
                file_get_contents($file),
                basename($file).' está sem o cartão do Simulador de Crédito'
            );
        }

        $this->assertStringContainsString(
            'CreditSimulatorCard',
            file_get_contents($dir.'/TopLevel/CreditManagementResponsibilities.jsx'),
            'A área do CEO (Gestão de Crédito) está sem o cartão do Simulador de Crédito'
        );
    }
}
