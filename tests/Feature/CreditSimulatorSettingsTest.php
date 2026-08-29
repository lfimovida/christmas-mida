<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-264 (A1/A2/A3) — a página de backoffice dos valores regulatórios do
 * simulador de crédito.
 *
 * O que estes testes fixam:
 *  - quem entra (CEO/SuperAdmin) e quem não entra;
 *  - que editar a tabela de IMT muda MESMO o número que o cliente vê — não
 *    basta guardar a linha na base de dados;
 *  - que os interruptores (TAEG, custo total na página pública, confirmação
 *    da tabela) chegam à página de resultados;
 *  - que a validação recusa as tabelas que o algoritmo não saberia dizer que
 *    estão erradas (limites desordenados, escalão aberto no meio, parcela a
 *    abater que faria o imposto descer).
 */
class CreditSimulatorSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(string $role = 'CEO'): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function settingsPayload(array $overrides = []): array
    {
        $defaults = CreditSimulatorSettings::defaults();

        return array_merge([
            'imt_hpp_continente' => $defaults['imt_hpp_continente'],
            'imt_confirmed' => false,
            'imt_confirmed_at' => null,
            'selo' => $defaults['selo'],
            'taeg_enabled' => true,
            'taeg_charges' => $defaults['taeg_charges'],
            'taeg_exemplo_representativo' => '',
            'show_total_cost_public' => true,
        ], $overrides);
    }

    private function publicPayload(array $overrides = []): array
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

    private function mockInsurer(float $monthly = 23.45): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) use ($monthly) {
            $mock->shouldReceive('quoteMonthly')
                ->andReturn(['monthly' => $monthly, 'annual' => $monthly * 12, 'raw' => []]);
        });
    }

    /** Corre o fluxo público até aos resultados e devolve a resposta. */
    private function publicResults(array $overrides = [])
    {
        $this->mockInsurer();
        $this->post(route('credit-simulator.public.store'), $this->publicPayload($overrides));

        return $this->get(route('credit-simulator.public.results'));
    }

    // ------------------------------------------------------------- permissões

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('admin.credit-simulator-settings.index'))->assertRedirect(route('login'));
    }

    public function test_the_ceo_and_the_superadmin_can_open_the_page(): void
    {
        foreach (['CEO', 'SuperAdmin'] as $role) {
            $this->actingAs($this->admin($role))
                ->get(route('admin.credit-simulator-settings.index'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Admin/CreditSimulatorSettings')
                    ->has('settings.imt_hpp_continente')
                    ->has('defaults.imt_hpp_continente')
                    ->has('meta')
                );
        }
    }

    public function test_other_internal_roles_cannot_open_or_change_it(): void
    {
        foreach (['Consultant', 'CreditManager', 'MarketingDirector', 'FinancialDirector'] as $role) {
            $user = $this->admin($role);

            $this->actingAs($user)
                ->get(route('admin.credit-simulator-settings.index'))
                ->assertRedirect(route('homepage'));

            $this->actingAs($user)
                ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload())
                ->assertRedirect(route('homepage'));
        }

        // E nada foi gravado por nenhum deles.
        $this->assertSame(0, CreditSimulatorSetting::whereNotNull('updated_by')->count());
    }

    // ----------------------------------------------------------- valores → UI

    public function test_defaults_are_seeded_so_nothing_changes_until_someone_edits(): void
    {
        $this->assertSame(
            CreditSimulatorSettings::defaults(),
            CreditSimulatorSettings::all(),
            'a tabela semeada tem de ser igual aos valores de config'
        );
    }

    public function test_the_simulator_falls_back_to_the_config_defaults_without_stored_rows(): void
    {
        CreditSimulatorSetting::query()->delete();

        $this->assertSame(CreditSimulatorSettings::defaults(), CreditSimulatorSettings::all());
        $this->publicResults()->assertOk();
    }

    public function test_editing_the_imt_table_changes_the_computed_result(): void
    {
        // Antes: a tabela semeada isenta os primeiros ~106.000 € e o IMT de
        // 200.000 € é o da tabela de origem.
        $before = CreditSimulatorService::imt(200000);
        $this->assertGreaterThan(0.0, $before);

        // Um único escalão, taxa única de 10 %: 200.000 € → 20.000 €.
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    ['limit' => null, 'rate' => 10.0, 'abate' => null],
                ],
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [['limit' => null, 'rate' => 10.0, 'abate' => null]],
            CreditSimulatorSettings::all()['imt_hpp_continente']
        );

        // E o número que o cliente vê muda com ele: IMT 20.000 € + Selo da
        // aquisição (0,8 % de 200.000 = 1.600 €) + Selo do crédito
        // (0,6 % de 180.000 = 1.080 €) = 22.680,00 €.
        $this->publicResults()
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scenarios.0.banks.0.impostos_escritura', '22.680,00')
            );
    }

    public function test_editing_the_selo_rates_changes_the_computed_result(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [['limit' => null, 'rate' => 0.0, 'abate' => null]],
                'selo' => [
                    'aquisicao_pct' => 1.0,
                    'credito_pct_ate_5_anos' => 2.0,
                    'credito_pct_5_ou_mais_anos' => 3.0,
                ],
            ]))
            ->assertSessionHasNoErrors();

        // IMT 0 € + 1 % de 200.000 (2.000) + 3 % de 180.000 (5.400) = 7.400,00 €.
        $this->publicResults()
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scenarios.0.banks.0.impostos_escritura', '7.400,00')
            );
    }

    // ------------------------------------------------------------- validações

    public function test_the_limits_must_be_ascending(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    ['limit' => 200000, 'rate' => 1.0, 'abate' => null],
                    ['limit' => 100000, 'rate' => 2.0, 'abate' => null],
                    ['limit' => null, 'rate' => 3.0, 'abate' => null],
                ],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.1.limit');
    }

    public function test_only_the_last_bracket_may_be_open_ended(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    ['limit' => null, 'rate' => 1.0, 'abate' => null],
                    ['limit' => 200000, 'rate' => 2.0, 'abate' => null],
                ],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.0.limit');
    }

    public function test_the_last_bracket_must_be_open_ended(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    ['limit' => 100000, 'rate' => 1.0, 'abate' => null],
                    ['limit' => 200000, 'rate' => 2.0, 'abate' => null],
                ],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.1.limit');
    }

    public function test_an_abate_bigger_than_the_bracket_tax_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    // 2 % de 100.000 = 2.000 €, mas abate 5.000 € — o escalão
                    // inteiro ficaria a 0 €.
                    ['limit' => 100000, 'rate' => 2.0, 'abate' => 5000],
                    ['limit' => null, 'rate' => 3.0, 'abate' => null],
                ],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.0.abate');
    }

    public function test_a_table_where_the_imt_would_fall_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [
                    // Em 100.000 €: 8 % = 8.000 €. O escalão seguinte, no mesmo
                    // valor, daria 1 % = 1.000 € — o imposto DESCIA.
                    ['limit' => 100000, 'rate' => 8.0, 'abate' => null],
                    ['limit' => null, 'rate' => 1.0, 'abate' => null],
                ],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.1.abate');
    }

    public function test_an_absurd_rate_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => [['limit' => null, 'rate' => 250, 'abate' => null]],
            ]))
            ->assertSessionHasErrors('imt_hpp_continente.0.rate');
    }

    public function test_confirming_the_table_requires_a_date_that_is_not_in_the_future(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_confirmed' => true,
                'imt_confirmed_at' => null,
            ]))
            ->assertSessionHasErrors('imt_confirmed_at');

        $this->actingAs($admin)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_confirmed' => true,
                'imt_confirmed_at' => now()->addYear()->format('Y-m-d'),
            ]))
            ->assertSessionHasErrors('imt_confirmed_at');
    }

    // ------------------------------------------------------------ apresentação

    public function test_confirming_the_table_switches_off_the_indicative_warning(): void
    {
        // Por defeito: por confirmar.
        $this->publicResults()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.imtConfirmed', false)
                ->where('display.imtConfirmedAt', null)
            );

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.imtConfirmed', true)
                ->where('display.imtConfirmedAt', '29/08/2026')
            );
    }

    public function test_unconfirming_the_table_clears_the_date(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => false,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $this->assertFalse(CreditSimulatorSettings::all()['imt_confirmed']);
        $this->assertNull(CreditSimulatorSettings::all()['imt_confirmed_at']);
    }

    public function test_the_total_cost_view_can_be_hidden_on_the_public_page_only(): void
    {
        // Por defeito visível nas duas superfícies.
        $this->publicResults()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('display.showTotalCost', true));

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'show_total_cost_public' => false,
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page->where('display.showTotalCost', false));

        // O simulador interno continua a mostrá-la.
        $this->actingAs($this->admin('Consultant'))
            ->get(route('credit-simulator.internal'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('display.showTotalCost', true));
    }

    public function test_the_taeg_toggle_and_representative_example_reach_the_results(): void
    {
        $this->publicResults()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegEnabled', true)
                ->where('display.exemploRepresentativo', '')
                ->whereNot('scenarios.0.taeg', null)
            );

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_enabled' => false,
                'taeg_exemplo_representativo' => 'Para um crédito de 150.000 € a 30 anos...',
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegEnabled', false)
                ->where('display.exemploRepresentativo', 'Para um crédito de 150.000 € a 30 anos...')
            );
    }

    public function test_the_configured_charges_change_the_taeg_on_the_public_page(): void
    {
        $withDefaults = $this->publicResults()->viewData('page')['props']['scenarios'][0]['taeg'];
        $this->assertIsFloat($withDefaults);

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_charges' => [
                    'seguro_vida' => false,
                    'custos_contratuais' => false,
                    'dpa' => false,
                    'imposto_selo_credito' => false,
                    'impostos_aquisicao' => false,
                ],
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegIncludes', ['capital e juros'])
                ->where('scenarios.0.taeg', fn ($taeg) => $taeg < $withDefaults)
            );
    }

    /**
     * As props chegarem à página não chega — é preciso que a página as USE. Sem
     * runner de JSX no repositório, este é o guarda possível: uma prop que
     * passasse a ser ignorada em silêncio parte aqui.
     */
    public function test_the_results_component_actually_consumes_the_display_flags(): void
    {
        $component = file_get_contents(
            resource_path('js/Components/CreditSimulator/SimulationResults.jsx')
        );

        // A vista do custo total é filtrada, não apenas recebida.
        $this->assertMatchesRegularExpression(
            '/showTotalCost\s*\?\s*SIM_VIEWS\s*:\s*SIM_VIEWS\.filter/',
            $component,
            'showTotalCost deixou de esconder a vista "Até fim do empréstimo"'
        );
        // A TAEG só é desenhada com o interruptor ligado.
        $this->assertStringContainsString('taegEnabled && taeg', $component);
        // O aviso de "estimativa" é o ramo do NÃO confirmado.
        $this->assertStringContainsString('imtConfirmed ?', $component);
        $this->assertStringContainsString('ESTIMATIVAS, ainda por confirmar', $component);

        // E as páginas passam mesmo o prop.
        foreach ([
            'js/Pages/Public/SimularCreditoResultados.jsx',
            'js/Pages/Simulate/CreditSimulator.jsx',
        ] as $page) {
            $this->assertStringContainsString(
                'display={display}',
                file_get_contents(resource_path($page)),
                $page.' não passa o prop display para SimulationResults'
            );
        }
    }

    // ------------------------------------------------------------- "por quem"

    public function test_the_page_shows_who_changed_the_values_and_when(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload())
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->get(route('admin.credit-simulator-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('meta.updated_by', $admin->name)
                ->whereNot('meta.updated_at', null)
            );
    }
}
