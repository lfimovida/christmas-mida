<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\CreditSimulatorSetting;
use App\Models\CreditSimulatorSettingAudit;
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
            // Item 1 — a TAEG sai DESLIGADA de origem; o payload base tem de
            // espelhar os valores em vigor, senao uma gravacao "sem mudancas"
            // deixa de o ser.
            'taeg_enabled' => $defaults['taeg_enabled'],
            'taeg_charges' => $defaults['taeg_charges'],
            'taeg_exemplo_representativo' => '',
            'show_total_cost_public' => true,
            // Opção A (01/09) — tal como a TAEG, o interruptor público sai
            // DESLIGADO de origem; o payload base espelha os valores em vigor,
            // senão uma gravação "sem mudanças" deixava de o ser.
            'simulador_publico_ativo' => $defaults['simulador_publico_ativo'],
            // H-B — o formulário devolve a versão que carregou. Nos testes
            // parte-se sempre da versão em vigor; o bloqueio otimista tem
            // testes próprios.
            'version' => CreditSimulatorSettings::version(),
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

    /**
     * Opção A (01/09) — o simulador público sai DESLIGADO de origem, por isso
     * os testes que exercem as rotas públicas ligam-no primeiro, pela mesma
     * linha de settings que o backoffice escreve (e que
     * CreditSimulatorSettings::apply() puxa para a config em cada pedido).
     */
    private function enablePublicSimulator(): void
    {
        CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => true]
        );

        // E também na config do processo de teste. Em produção cada pedido é
        // um processo novo e o construtor do controlador chama apply(); no
        // processo de teste o Route memoriza a instância do controlador, por
        // isso um SEGUNDO pedido à mesma rota não volta a passar pelo
        // construtor e leria a config que a última gravação (put() → apply())
        // lá deixou.
        config()->set('credit_simulator.simulador_publico_ativo', true);
    }

    /** Corre o fluxo público até aos resultados e devolve a resposta. */
    private function publicResults(array $overrides = [])
    {
        $this->enablePublicSimulator();
        $this->mockInsurer();
        $this->post(route('credit-simulator.public.store'), $this->publicPayload($overrides));

        return $this->get(route('credit-simulator.public.results'));
    }

    /**
     * Modela o que a producao faz e o processo de teste nao faz: servir cada
     * pedido HTTP com a config lida DE NOVO do ficheiro.
     *
     * Isto nao e cosmetica — e a razao pela qual os testes de H-A passavam com
     * o defeito vivo. `CreditSimulatorSettings::put()` termina em `apply()`,
     * que despeja os valores gravados dentro de `config()`. No processo de
     * teste a config e a mesma para todos os pedidos, por isso o 2.º pedido
     * encontrava-a ja hidratada pelo 1.º e via na config exatamente aquilo que,
     * em producao, so a base de dados tem. A guarda lia config, encontrava a
     * confirmacao la, e disparava. Em producao cada pedido e um processo novo:
     * a config do backoffice tem sempre os valores DE FABRICA (`apply()` so e
     * chamado pelo CreditSimulatorController), a guarda nunca via confirmacao
     * nenhuma e nunca disparava.
     *
     * Chamar isto entre pedidos poe o teste a correr contra a mesma realidade
     * que o browser.
     */
    private function freshProcess(): void
    {
        config()->set('credit_simulator', require config_path('credit_simulator.php'));
    }

    /**
     * As linhas mesmo gravadas, sem a rede de seguranca dos defaults.
     *
     * `CreditSimulatorSettings::all()` sobrepoe o que esta guardado aos valores
     * de fabrica, por isso uma chave em falta le-se como o seu default — o que
     * aqui daria `imt_confirmed => false` de graca. Estas asserçoes tem de ser
     * sobre a linha, nao sobre a leitura conveniente.
     */
    private function storedRow(string $key)
    {
        return CreditSimulatorSetting::query()->where('key', $key)->value('value');
    }

    // ------------------------------------------------------------- permissões

    public function test_manual_euribor_references_use_the_existing_audited_writer(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'euribor_6m' => '2.7133', 'euribor_12m' => '-0.1234',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(2.7133, CreditSimulatorSettings::effective()['rates.euribor_6m']);
        $this->assertSame(-0.1234, config('credit_simulator.rates.euribor_12m'));
        $audit = CreditSimulatorSettingAudit::latest('id')->first();
        $this->assertSame($admin->id, $audit->changed_by);
        $this->assertSame(2.7133, $audit->new_values['rates.euribor_6m']);
        $this->assertSame(2.75, $audit->old_values['rates.euribor_6m']);
    }

    public function test_manual_euribor_rejects_impossible_values_and_excess_precision(): void
    {
        $version = CreditSimulatorSettings::version();
        $this->actingAs($this->admin())->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'euribor_6m' => '15.0001', 'euribor_12m' => '2.12345',
        ]))->assertSessionHasErrors(['euribor_6m', 'euribor_12m']);
        $this->assertSame($version, CreditSimulatorSettings::version());
        $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
    }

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
        // Item 1 (Francisco, 29/08) — a TAEG SAI DESLIGADA. Ligá-la é um ato
        // deliberado no backoffice. Ver test_the_taeg_ships_hidden_by_default.
        $this->publicResults()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegEnabled', false)
                ->where('display.exemploRepresentativo', '')
            );

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_enabled' => true,
                'taeg_exemplo_representativo' => 'Para um crédito de 150.000 € a 30 anos...',
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegEnabled', true)
                ->where('display.exemploRepresentativo', 'Para um crédito de 150.000 € a 30 anos...')
                ->whereNot('scenarios.0.taeg', null)
            );
    }

    /**
     * LF-100420 — com a TAEG desligada (o estado de fábrica), o valor nem
     * sequer viaja nas props: antes lia-se no código-fonte da página, embora o
     * componente não o desenhasse. Ligada, volta a viajar — é a âncora que
     * prova que a chave existe e que o que a retira é o interruptor.
     */
    public function test_a_disabled_taeg_is_not_sent_to_the_public_page(): void
    {
        $page = $this->publicResults()->viewData('page')['props'];

        $this->assertFalse($page['display']['taegEnabled']);
        $this->assertNotEmpty($page['scenarios']);
        foreach ($page['scenarios'] as $scenario) {
            // Âncora: o resto do cenário continua lá.
            $this->assertNotEmpty($scenario['banks'][0]['prestacao']);
            $this->assertArrayNotHasKey('taeg', $scenario);
            $this->assertArrayNotHasKey('taeg_includes', $scenario);
            $this->assertArrayNotHasKey('taeg_note', $scenario);
        }
        $this->assertStringNotContainsString('"taeg"', json_encode($page['scenarios']));
        // O texto de compliance também não: um exemplo representativo traz, por
        // natureza, uma TAEG escrita («… TAEG de 4,2 %»).
        $this->assertSame('', $page['display']['exemploRepresentativo']);
        $this->assertSame([], $page['display']['taegIncludes']);

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_exemplo_representativo' => 'Exemplo com TAEG de 4,2 %',
            ]))
            ->assertSessionHasNoErrors();
        $stillHidden = $this->publicResults(['client_email' => 'segunda@example.com'])->viewData('page')['props'];
        $this->assertFalse($stillHidden['display']['taegEnabled']);
        $this->assertSame('', $stillHidden['display']['exemploRepresentativo']);
        $this->assertStringNotContainsString('4,2 %', json_encode($stillHidden));

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_enabled' => true,
                'taeg_exemplo_representativo' => 'Exemplo com TAEG de 4,2 %',
            ]))
            ->assertSessionHasNoErrors();

        $enabled = $this->publicResults(['client_email' => 'outra@example.com'])->viewData('page')['props'];
        $this->assertIsFloat($enabled['scenarios'][0]['taeg']);
        $this->assertNotEmpty($enabled['scenarios'][0]['taeg_includes']);
        $this->assertSame('Exemplo com TAEG de 4,2 %', $enabled['display']['exemploRepresentativo']);
        $this->assertNotEmpty($enabled['display']['taegIncludes']);
    }

    public function test_the_configured_charges_change_the_taeg_on_the_public_page(): void
    {
        // LF-100420 — a TAEG só viaja nas props com o interruptor ligado.
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload(['taeg_enabled' => true]))
            ->assertSessionHasNoErrors();

        $withDefaults = $this->publicResults()->viewData('page')['props']['scenarios'][0]['taeg'];
        $this->assertIsFloat($withDefaults);

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'taeg_enabled' => true,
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

    // =========================================================== H-A
    // A confirmacao da L&F esta presa aos valores confirmados.

    /**
     * A SONDA DO BROWSER, tal e qual — e com a config a ser relida entre
     * pedidos, como em producao.
     *
     * H-A foi dado como fechado e NAO ESTAVA: em lf-staging-simulador, a
     * sequencia abaixo feita a mao deixou `imt_confirmed = true`,
     * `imt_confirmed_at = 2026-08-29` e a impressao digital RECARIMBADA com os
     * valores novos, e a pagina publica passou a atestar uma tabela de 6,6% que
     * a L&F nunca viu. O teste que devia ter apanhado isto passava, porque
     * corria os dois pedidos no mesmo processo, com a config hidratada pelo
     * primeiro (ver freshProcess()).
     *
     * Este teste distingue-se dos outros de H-A em tres pontos, e e por causa
     * deles que falha contra o codigo defeituoso:
     *  - repoe a config entre pedidos;
     *  - afirma sobre as LINHAS GRAVADAS, nao sobre `all()`;
     *  - confirma que a pagina publica volta a chamar-lhes estimativas.
     */
    public function test_the_browser_probe_a_changed_bracket_never_keeps_the_confirmation(): void
    {
        $ceo = $this->admin();

        // 1. "Tabela confirmada pela L&F", data 2026-08-29, guardar.
        $this->freshProcess();
        $this->actingAs($ceo)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->storedRow('imt_confirmed'), 'a confirmacao deliberada tinha de ficar gravada');

        // 2. Mudar o 6.º escalao (limite 1.150.853) de 6,0% para 6,6% e
        //    guardar, com a caixa como o formulario a envia: MARCADA.
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        $this->freshProcess();
        $this->actingAs($ceo)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => $brackets,
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
                'version' => CreditSimulatorSettings::version(),
            ]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'confirmação da L&F foi removida'));

        // 3. A LINHA GRAVADA. Era aqui que a sonda encontrava true/2026-08-29/
        //    impressao digital recarimbada.
        $this->assertFalse($this->storedRow('imt_confirmed'), 'a confirmacao tinha de cair com a tabela alterada');
        $this->assertNull($this->storedRow('imt_confirmed_at'));
        $this->assertNull(
            $this->storedRow('imt_confirmed_fingerprint'),
            'a impressao digital nao pode ser recarimbada por uma gravacao que ninguem confirmou'
        );
        $this->assertSame(6.6, $this->storedRow('imt_hpp_continente')[5]['rate'], 'a alteracao foi mesmo gravada');

        // 4. E a pagina publica volta a avisar que sao estimativas. A frase
        //    "confirmadas pela L&F" vive no componente React e so e renderizada
        //    com `display.imtConfirmed` verdadeiro (SimulationResults.jsx), por
        //    isso o prop e a afirmacao — mas confirma-se tambem o texto.
        $this->freshProcess();
        $results = $this->publicResults(['client_email' => 'sonda@example.com']);
        $results->assertInertia(fn (AssertableInertia $page) => $page
            ->where('display.imtConfirmed', false)
            ->where('display.imtConfirmedAt', null)
        );
        $results->assertDontSee('confirmadas pela L&F', escape: false);

        // 5. E o formulario de backoffice mostra a caixa DESmarcada.
        $this->freshProcess();
        $this->actingAs($ceo)
            ->get(route('admin.credit-simulator-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('settings.imt_confirmed', false)
                ->where('settings.imt_confirmed_fingerprint', null)
            );
    }

    /**
     * A guarda tem de falhar FECHADA.
     *
     * Uma confirmacao SEM impressao digital (posta antes de H-A existir, ou a
     * mao em SQL) nao "bate certo" com valor nenhum. A guarda antiga exigia que
     * a confirmacao ainda batesse certo para a derrubar — por isso, neste caso,
     * nao disparava, e a gravacao seguinte carimbava-lhe a impressao dos
     * valores NOVOS: a tabela alterada abencoava-se a si propria.
     */
    public function test_a_confirmation_without_a_fingerprint_is_revoked_not_blessed(): void
    {
        $admin = $this->admin();

        // Uma confirmacao "antiga": marcada, com data, sem impressao digital.
        CreditSimulatorSetting::updateOrCreate(['key' => 'imt_confirmed'], ['value' => true]);
        CreditSimulatorSetting::updateOrCreate(['key' => 'imt_confirmed_at'], ['value' => '2026-08-29']);
        CreditSimulatorSetting::updateOrCreate(['key' => 'imt_confirmed_fingerprint'], ['value' => null]);

        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        $this->freshProcess();
        $this->actingAs($admin)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => $brackets,
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
                'version' => CreditSimulatorSettings::version(),
            ]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->storedRow('imt_confirmed'));
        $this->assertNull($this->storedRow('imt_confirmed_fingerprint'));
    }

    /**
     * A SONDA da revisao, tal e qual.
     *
     * A Alice confirma a tabela correta. O Bruno muda o 6.º escalao de 6,0%
     * para 6,6% e grava. Antes desta correcao, a pagina continuava a dizer
     * "confirmada pela L&F em 29/08/2026" e a caixa ambar de ESTIMATIVAS
     * continuava a nao aparecer — a marca da L&F a atestar uma tabela que a
     * L&F nunca viu. E o caminho provavel nao e uma gralha: o formulario chega
     * com a caixa ja marcada, por isso basta nao lhe tocar.
     */
    public function test_editing_the_table_revokes_a_confirmation_it_no_longer_describes(): void
    {
        $alice = $this->admin();
        $bruno = $this->admin('SuperAdmin');

        // Alice confirma a tabela correta.
        $this->actingAs($alice)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
            ]))
            ->assertSessionHasNoErrors();

        $this->publicResults()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.imtConfirmed', true)
                ->where('display.imtConfirmedAt', '29/08/2026')
            );

        // Bruno muda o 6.º escalao (indice 5) de 6,0% para 6,6%, com a caixa
        // "Tabela confirmada pela L&F" como a encontrou: marcada.
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        $this->freshProcess();
        $this->actingAs($bruno)
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => $brackets,
                'imt_confirmed' => true,
                'imt_confirmed_at' => '2026-08-29',
                'version' => CreditSimulatorSettings::version(),
            ]))
            ->assertSessionHasNoErrors()
            // A UI diz-lho por extenso, nao apaga a marca em silencio.
            ->assertSessionHas('warning', fn ($message) => str_contains($message, 'confirmação da L&F foi removida'));

        $stored = CreditSimulatorSettings::all();
        $this->assertFalse($stored['imt_confirmed'], 'a confirmacao tinha de cair com a tabela alterada');
        $this->assertNull($stored['imt_confirmed_at']);
        $this->assertNull($stored['imt_confirmed_fingerprint']);
        $this->assertSame(6.6, $stored['imt_hpp_continente'][5]['rate'], 'a alteracao do Bruno foi mesmo gravada');

        // E a pagina publica volta a avisar que sao estimativas.
        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.imtConfirmed', false)
                ->where('display.imtConfirmedAt', null)
            );
    }

    /** Mexer NAS TAXAS DE SELO conta tanto como mexer nos escaloes de IMT. */
    public function test_editing_the_stamp_duty_also_revokes_the_confirmation(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $selo = CreditSimulatorSettings::defaults()['selo'];
        $selo['aquisicao_pct'] = 0.9;

        $this->freshProcess();
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'selo' => $selo,
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
            'version' => CreditSimulatorSettings::version(),
        ]))->assertSessionHasNoErrors();

        $this->assertFalse(CreditSimulatorSettings::all()['imt_confirmed']);
    }

    /**
     * O contrario tambem tem de valer: gravar sem mexer nos valores fiscais
     * (mudar um interruptor de apresentacao) NAO pode derrubar a confirmacao,
     * ou a marca ficava impossivel de manter.
     */
    public function test_a_save_that_leaves_the_figures_alone_keeps_the_confirmation(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $this->freshProcess();
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
            'taeg_enabled' => true,
            'show_total_cost_public' => false,
            'version' => CreditSimulatorSettings::version(),
        ]))->assertSessionHasNoErrors()->assertSessionMissing('warning');

        $this->assertTrue($this->storedRow('imt_confirmed'));
        $this->assertNotNull($this->storedRow('imt_confirmed_fingerprint'));
    }

    /** E confirmar a tabela nova depois de a alterar continua a funcionar. */
    public function test_the_table_can_be_confirmed_again_after_being_changed(): void
    {
        $admin = $this->admin();
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        // 1.ª gravacao: altera (e nao pode ficar confirmada de graca).
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $brackets,
        ]))->assertSessionHasNoErrors();

        // 2.ª gravacao, agora um ato deliberado sobre os valores em vigor:
        // marcar uma caixa que estava DESmarcada e confirmar mesmo.
        $this->freshProcess();
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $brackets,
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
            'version' => CreditSimulatorSettings::version(),
        ]))->assertSessionHasNoErrors();

        $this->assertTrue($this->storedRow('imt_confirmed'));
        $this->assertSame(
            CreditSimulatorSettings::fingerprint($brackets, CreditSimulatorSettings::defaults()['selo']),
            $this->storedRow('imt_confirmed_fingerprint'),
            'a impressao digital tem de descrever os valores que foram confirmados'
        );
    }

    /**
     * A impressao digital tambem apanha uma alteracao feita POR FORA do
     * backoffice (SQL a mao, tinker): a marca deixa de bater certo com os
     * valores e a pagina volta a avisar que sao estimativas, em vez de atestar
     * uma tabela que ninguem confirmou.
     */
    public function test_a_confirmation_stops_holding_when_the_values_change_behind_its_back(): void
    {
        $this->actingAs($this->admin())->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;
        CreditSimulatorSetting::where('key', 'imt_hpp_continente')->update(['value' => json_encode($brackets)]);

        $this->publicResults(['client_email' => 'outra@example.com'])
            ->assertInertia(fn (AssertableInertia $page) => $page->where('display.imtConfirmed', false));
    }

    // =========================================================== H-B
    // Historico, transacao e bloqueio otimista.

    /**
     * A SONDA da revisao. A Alice grava uma taxa; o Bruno, numa pagina aberta
     * ANTES disso, grava uma alteracao ao Selo. Antes, a gravacao do Bruno
     * repunha em silencio a taxa antiga — e o unico rasto que existiria diria
     * que fora ele a escreve-la.
     */
    public function test_a_stale_submission_is_refused_instead_of_reverting_the_other_person(): void
    {
        $alice = $this->admin();
        $bruno = $this->admin('SuperAdmin');

        // O Bruno abre a pagina: fica com esta versao na mao.
        $brunoVersion = CreditSimulatorSettings::version();

        // A Alice grava primeiro: muda a taxa do 4.º escalao.
        $aliceBrackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $aliceBrackets[5]['rate'] = 6.6;
        $this->actingAs($alice)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $aliceBrackets,
        ]))->assertSessionHasNoErrors();

        // O Bruno grava a partir da pagina velha: leva a tabela ANTIGA consigo.
        $brunoSelo = CreditSimulatorSettings::defaults()['selo'];
        $brunoSelo['aquisicao_pct'] = 0.9;

        $this->actingAs($bruno)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'selo' => $brunoSelo,
            'version' => $brunoVersion,
        ]))->assertSessionHasErrors('version');

        $stored = CreditSimulatorSettings::all();
        $this->assertSame(6.6, $stored['imt_hpp_continente'][5]['rate'], 'a alteracao da Alice tem de sobreviver');
        $this->assertSame(0.8, $stored['selo']['aquisicao_pct'], 'nada do Bruno pode ter sido gravado');
    }

    /** Com a versao em dia, a gravacao passa. */
    public function test_a_current_submission_is_accepted(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'version' => CreditSimulatorSettings::version(),
            ]))
            ->assertSessionHasNoErrors();
    }

    /** Cada gravacao deixa uma linha de historico com o conjunto anterior. */
    public function test_every_save_is_recorded_in_the_history(): void
    {
        $admin = $this->admin();
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $brackets,
        ]))->assertSessionHasNoErrors();

        $audit = CreditSimulatorSettingAudit::latest('id')->first();

        $this->assertNotNull($audit, 'uma gravacao sem historico e o que existia antes');
        $this->assertSame($admin->id, $audit->changed_by);
        $this->assertContains('imt_hpp_continente', $audit->changed_keys);
        $this->assertSame(6.0, (float) $audit->old_values['imt_hpp_continente'][5]['rate']);
        $this->assertSame(6.6, (float) $audit->new_values['imt_hpp_continente'][5]['rate']);
        $this->assertNotNull($audit->created_at);
    }

    /** Uma gravacao que nao muda nada nao suja o historico. */
    public function test_a_no_op_save_writes_no_history_row(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload())
            ->assertSessionHasNoErrors();

        $this->assertSame(0, CreditSimulatorSettingAudit::count());
    }

    /** A remocao da confirmacao fica anotada na propria linha do historico. */
    public function test_the_history_records_why_the_confirmation_was_removed(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
        ]))->assertSessionHasNoErrors();

        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;
        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $brackets,
            'imt_confirmed' => true,
            'imt_confirmed_at' => '2026-08-29',
            'version' => CreditSimulatorSettings::version(),
        ]))->assertSessionHasNoErrors();

        $this->assertStringContainsString(
            'confirmação da L&F foi removida',
            CreditSimulatorSettingAudit::latest('id')->first()->summary
        );
    }

    public function test_the_history_page_is_readable_by_the_same_people_and_nobody_else(): void
    {
        $this->get(route('admin.credit-simulator-settings.history'))->assertRedirect(route('login'));

        $this->actingAs($this->admin())
            ->get(route('admin.credit-simulator-settings.history'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/CreditSimulatorSettingsHistory')
                ->has('audits.data')
            );

        $this->actingAs($this->admin('Consultant'))
            ->get(route('admin.credit-simulator-settings.history'))
            ->assertRedirect(route('homepage'));
    }

    /**
     * `put()` e ATOMICO. Sem transacao, uma falha a meio do ciclo deixava o
     * IMT gravado e o Selo por gravar, e o simulador passava a servir metade
     * de cada tabela — uma combinacao que ninguem escolheu.
     */
    public function test_a_failure_half_way_through_a_save_writes_nothing(): void
    {
        $before = CreditSimulatorSettings::all();

        // Rebenta quando chegar ao Selo, ou seja, DEPOIS de a tabela de IMT
        // ja ter sido escrita dentro da transacao.
        CreditSimulatorSetting::saving(function (CreditSimulatorSetting $row) {
            if ($row->key === 'selo') {
                throw new \RuntimeException('falha simulada a meio da gravacao');
            }
        });

        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        try {
            CreditSimulatorSettings::put([
                'imt_hpp_continente' => $brackets,
                'selo' => ['aquisicao_pct' => 0.9, 'credito_pct_ate_5_anos' => 0.5, 'credito_pct_5_ou_mais_anos' => 0.6],
            ], null);
            $this->fail('a gravacao devia ter rebentado');
        } catch (\RuntimeException $e) {
            // esperado
        } finally {
            CreditSimulatorSetting::flushEventListeners();
        }

        $this->assertSame(
            $before['imt_hpp_continente'],
            CreditSimulatorSettings::all()['imt_hpp_continente'],
            'a tabela de IMT ficou gravada apesar de a gravacao ter falhado'
        );
        $this->assertSame(0, CreditSimulatorSettingAudit::count());
    }

    // =========================================================== M-B
    // Descontinuidades e pre-visualizacao.

    /**
     * A manutencao anual tipica e mexer SO nos limites, deixando taxas e
     * parcelas a abater como estavam. Isso era aceite — e criava degraus nas
     * fronteiras: dois compradores com um cêntimo de diferenca no preco
     * pagavam impostos muito diferentes, sem nada na pagina a denuncia-lo.
     */
    public function test_a_limits_only_update_is_rejected_for_breaking_the_boundaries(): void
    {
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[1]['limit'] = 150000.0; // era 145.470 — a parcela a abater nao acompanhou

        $response = $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => $brackets,
            ]));

        $response->assertSessionHasErrors('imt_hpp_continente.2.abate');
        $this->assertStringContainsString(
            'encaixam ao cêntimo',
            session('errors')->first('imt_hpp_continente.2.abate')
        );
        $this->assertSame(
            CreditSimulatorSettings::defaults()['imt_hpp_continente'],
            CreditSimulatorSettings::all()['imt_hpp_continente']
        );
    }

    /** A tabela oficial e exatamente continua: nao pode ser recusada. */
    public function test_the_official_table_passes_the_continuity_check(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload())
            ->assertSessionHasNoErrors();
    }

    /** Os escaloes de TAXA UNICA no topo saltam de propria natureza. */
    public function test_flat_top_brackets_are_allowed_to_jump(): void
    {
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6; // escalao de taxa unica: salto legitimo

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'imt_hpp_continente' => $brackets,
            ]))
            ->assertSessionHasNoErrors();
    }

    /**
     * A pre-visualizacao: o IMT que a tabela PROPOSTA daria, ao lado do que a
     * tabela em vigor da. E a unica coisa que torna visivel a quem nao sabe ler
     * escaloes que uma tabela plana de 7,5% — que passa em todas as validacoes
     * de coerencia, porque e uma tabela valida — multiplica o imposto por cinco.
     */
    public function test_the_preview_shows_what_a_wholesale_flat_table_would_do(): void
    {
        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => [['limit' => null, 'rate' => 7.5, 'abate' => null]],
            ])
            ->assertOk();

        $rows = collect($response->json('rows'))->keyBy('acquisition_value');

        $this->assertTrue($response->json('ok'));
        // 200.000 EUR: 3.542,04 EUR pela tabela real, 15.000,00 EUR pela plana.
        $this->assertSame(3542.04, (float) $rows[200000]['before']);
        $this->assertSame(15000.0, (float) $rows[200000]['after']);
        $this->assertSame(11457.96, (float) $rows[200000]['delta']);

        // Os quatro valores de referencia estao sempre la...
        foreach ([150000, 200000, 300000, 500000] as $reference) {
            $this->assertArrayHasKey($reference, $rows->all());
        }
        // ...e uma tabela que substitui os sete escaloes por um acrescenta uma
        // linha dentro de cada escalao afetado, em vez de os deixar por contar.
        $this->assertGreaterThan(4, $rows->count());
    }

    /**
     * A PRE-VISUALIZACAO NAO PODE SER CEGA.
     *
     * Segundo achado da mesma validacao em browser: os quatro valores de
     * referencia sao todos <= 500.000 EUR, e o 6.º escalao cobre
     * 660.982–1.150.853 EUR. Mudar-lhe a taxa dava "sem alteracao" nas quatro
     * linhas — nenhum sinal, vindo da unica coisa na pagina que existe para
     * tornar uma tabela errada visivel. Pior: "sem alteracao" nao e silencio,
     * e uma afirmacao errada.
     */
    public function test_the_preview_is_never_blind_to_a_change_in_a_high_bracket(): void
    {
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[5]['rate'] = 6.6;

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => $brackets,
            ])
            ->assertOk();

        $rows = collect($response->json('rows'));

        // Os quatro valores de referencia continuam, honestamente, a zero.
        foreach ([150000, 200000, 300000, 500000] as $reference) {
            $row = $rows->firstWhere('acquisition_value', $reference);
            $this->assertNotNull($row, "o valor de referencia $reference desapareceu");
            $this->assertSame(0.0, (float) $row['delta']);
        }

        // Mas a alteracao APARECE, numa linha dentro do escalao que mudou.
        $changed = $rows->where('scope', 'escalao')->values();
        $this->assertCount(1, $changed, 'so o 6.º escalao mudou');

        $sample = $changed->first();
        $this->assertGreaterThan(660982, $sample['acquisition_value']);
        $this->assertLessThanOrEqual(1150853, $sample['acquisition_value']);
        $this->assertNotSame(0.0, (float) $sample['delta'], 'a alteracao nao pode aparecer como "sem alteracao"');
        $this->assertStringContainsString('660.982', $sample['label']);
        $this->assertStringContainsString('1.150.853', $sample['label']);

        // E nenhuma linha e "sem alteracao" em toda a tabela.
        $this->assertTrue($rows->contains(fn ($row) => (float) $row['delta'] !== 0.0));
    }

    /**
     * A coluna "IMT hoje" tem de ser o que o cliente ve HOJE.
     *
     * Lia `config()`, que no backoffice nunca e hidratada — a mesma raiz do
     * defeito H-A. Numa instalacao que ja tivesse editado a tabela, o "antes"
     * era o da tabela DE FABRICA e a comparacao inteira mentia.
     */
    public function test_the_preview_compares_against_the_table_in_force_not_the_factory_one(): void
    {
        $admin = $this->admin();

        // A tabela em vigor passa a fechar o 5.º escalao aos 450.000 EUR, e nao
        // aos 660.982. Escolhido de proposito para MEXER num valor de
        // referencia: a 500.000 EUR a tabela em vigor e a de fabrica dao
        // impostos diferentes, por isso o erro tem onde aparecer.
        $inForce = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $inForce[4]['limit'] = 450000.0;

        $this->actingAs($admin)->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
            'imt_hpp_continente' => $inForce,
        ]))->assertSessionHasNoErrors();

        // Pedido novo: a config volta aos valores de fabrica, a base de dados
        // continua com 6,6%.
        $this->freshProcess();
        $response = $this->actingAs($admin)
            ->postJson(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => $inForce,
            ])
            ->assertOk();

        // Propor exatamente a tabela em vigor nao pode mostrar diferenca
        // nenhuma. A ler a config, o "antes" vinha dos 6,0% de fabrica e
        // aparecia aqui uma diferenca inventada.
        foreach ($response->json('rows') as $row) {
            $this->assertSame(0.0, (float) $row['delta'], 'a tabela em vigor comparada consigo mesma nao muda nada');
        }
    }

    /** Sem alteracao nenhuma, o antes e o depois coincidem. */
    public function test_the_preview_of_the_current_table_shows_no_difference(): void
    {
        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => CreditSimulatorSettings::defaults()['imt_hpp_continente'],
            ])
            ->assertOk();

        foreach ($response->json('rows') as $row) {
            $this->assertSame(0.0, (float) $row['delta']);
        }
    }

    /** Uma tabela incoerente explica-se na pre-visualizacao em vez de calcular. */
    public function test_the_preview_reports_an_incoherent_table_instead_of_pricing_it(): void
    {
        $brackets = CreditSimulatorSettings::defaults()['imt_hpp_continente'];
        $brackets[1]['limit'] = 150000.0;

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => $brackets,
            ])
            ->assertOk();

        $this->assertFalse($response->json('ok'));
        $this->assertNotEmpty($response->json('errors'));
    }

    /** A pre-visualizacao esta atras da mesma porta que a pagina. */
    public function test_the_preview_is_behind_the_same_permission(): void
    {
        $this->actingAs($this->admin('Consultant'))
            ->post(route('admin.credit-simulator-settings.preview'), [
                'imt_hpp_continente' => CreditSimulatorSettings::defaults()['imt_hpp_continente'],
            ])
            ->assertRedirect(route('homepage'));
    }

    // =========================================================== item 1
    // A TAEG sai escondida de origem.

    public function test_the_taeg_ships_hidden_by_default(): void
    {
        $this->assertFalse(config('credit_simulator.taeg_enabled'), 'o default de fabrica tem de ser "escondida"');
        $this->assertFalse(CreditSimulatorSettings::all()['taeg_enabled'], 'a migracao tem de semear "escondida"');
    }

    /**
     * E a pagina publica desenha-se bem sem ela: sem bloco vazio, sem a frase
     * dos encargos incluidos, sem exemplo representativo — e com todo o resto
     * (impostos, prestacao, ressalvas) no sitio.
     */
    public function test_the_public_page_renders_correctly_with_the_taeg_hidden(): void
    {
        $this->publicResults()
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('display.taegEnabled', false)
                ->where('display.exemploRepresentativo', '')
                ->has('scenarios', 4)
                ->whereNot('scenarios.0.banks.0.prestacao', '')
                // LF-100420 — a TAEG continua a ser CALCULADA (o email e o
                // interno recebem-na), mas com o interruptor desligado já não
                // viaja para a página pública: lia-se no código-fonte.
                ->missing('scenarios.0.taeg')
            );
    }

    // =========================================================== item 2
    // Interruptor geral da pagina publica.

    private function pausePublicSimulator(): void
    {
        // Com o valor de fábrica já desligado (Opção A), liga-se primeiro para
        // que a pausa continue a ser uma transição real ligado→desligado.
        $this->enablePublicSimulator();

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'simulador_publico_ativo' => false,
            ]))
            ->assertSessionHasNoErrors();

        $this->app['auth']->logout();
    }

    /**
     * Opção A (decisão do André, 01/09) — o simulador público sai DESLIGADO de
     * origem: com tudo nos valores de fábrica, as rotas públicas respondem com
     * a página "temporariamente indisponível" (nunca um 404), nenhum lead é
     * capturado, e o simulador INTERNO continua a funcionar. Ligar é um ato
     * deliberado no backoffice, depois de a L&F confirmar os valores.
     */
    public function test_the_public_simulator_ships_disabled_by_default(): void
    {
        $this->assertFalse(CreditSimulatorSettings::all()['simulador_publico_ativo']);

        $this->get(route('credit-simulator.public'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimuladorIndisponivel'));

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimuladorIndisponivel'));

        $this->post(route('credit-simulator.public.store'), $this->publicPayload())
            ->assertRedirect(route('credit-simulator.public'));
        $this->assertSame(0, Lead::count());
        $this->assertNull(session('credit_simulator_public'));

        // O simulador interno não é afetado pelo valor de fábrica.
        $this->mockInsurer();
        $this->actingAs($this->admin('Consultant'))
            ->postJson(route('credit-simulator.internal.simulate'), [
                'loan_amount' => 180000,
                'acquisition_value' => 200000,
                'term_years' => 30,
                'birth_date_1' => '1990-05-10',
            ])
            ->assertOk()
            ->assertJsonCount(4, 'scenarios');
    }

    /** Desligado: pagina amigavel em portugues, nunca um 404. */
    public function test_switching_it_off_serves_a_friendly_page_not_a_404(): void
    {
        $this->pausePublicSimulator();

        $this->get(route('credit-simulator.public'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimuladorIndisponivel'));

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimuladorIndisponivel'));
    }

    /** Desligado, nao se captura nenhum lead. */
    public function test_no_lead_is_captured_while_the_public_simulator_is_paused(): void
    {
        $this->pausePublicSimulator();

        $this->post(route('credit-simulator.public.store'), $this->publicPayload())
            ->assertRedirect(route('credit-simulator.public'));
        // LF-100171 — e o passo de contacto, que e o que grava a lead, tambem.
        $this->post(route('credit-simulator.public.contact'), $this->publicPayload(['request_call' => true]))
            ->assertRedirect(route('credit-simulator.public'));

        $this->assertSame(0, Lead::count());
        $this->assertNull(session('credit_simulator_public'));
    }

    /** O simulador INTERNO nao e afetado: a equipa nao perde a ferramenta. */
    public function test_the_internal_simulator_is_unaffected_by_the_public_switch(): void
    {
        $this->pausePublicSimulator();
        $this->mockInsurer();

        $staff = $this->admin('Consultant');

        $this->actingAs($staff)
            ->get(route('credit-simulator.internal'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Simulate/CreditSimulator'));

        $this->actingAs($staff)
            ->postJson(route('credit-simulator.internal.simulate'), [
                'loan_amount' => 180000,
                'acquisition_value' => 200000,
                'term_years' => 30,
                'birth_date_1' => '1990-05-10',
            ])
            ->assertOk()
            ->assertJsonCount(4, 'scenarios');
    }

    /** E voltar a ligar repoe tudo como estava. */
    public function test_switching_it_back_on_restores_the_public_simulator(): void
    {
        $this->pausePublicSimulator();

        $this->actingAs($this->admin())
            ->put(route('admin.credit-simulator-settings.update'), $this->settingsPayload([
                'simulador_publico_ativo' => true,
                'version' => CreditSimulatorSettings::version(),
            ]))
            ->assertSessionHasNoErrors();

        $this->app['auth']->logout();

        $this->publicResults(['client_email' => 'depois@example.com'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/SimularCreditoResultados'));
    }

    // =========================================================== M-E
    // Os pisos do crédito a habitacao.

    /**
     * 1.500 EUR a 1 ano dava uma TAEG de 1.210% numa pagina publica — bem
     * calculada (1.000 EUR de encargos fixos sobre 1.500 EUR de capital sao
     * isso mesmo) e completamente absurda. O piso e no INPUT e nao na TAEG:
     * fora da gama do crédito a habitacao, o IMT de um imovel de 1.500 EUR e a
     * cotacao de um seguro de vida a 1 ano sao igualmente absurdos.
     */
    public function test_amounts_below_the_housing_credit_floor_are_refused(): void
    {
        $this->enablePublicSimulator();

        $this->post(route('credit-simulator.public.store'), $this->publicPayload([
            'loan_amount' => 1500,
            'acquisition_value' => 1500,
            'term_years' => 1,
        ]))->assertSessionHasErrors(['loan_amount', 'term_years']);

        $this->assertSame(0, Lead::count());
    }

    /** A mensagem explica a razao, nao so o numero. */
    public function test_the_floor_message_explains_why(): void
    {
        $this->enablePublicSimulator();

        $this->post(route('credit-simulator.public.store'), $this->publicPayload(['loan_amount' => 1500]))
            ->assertSessionHasErrors('loan_amount');

        $this->assertStringContainsString(
            'crédito à habitação',
            session('errors')->first('loan_amount')
        );
    }

    /** O simulador interno respeita os mesmos pisos. */
    public function test_the_internal_simulator_applies_the_same_floor(): void
    {
        $this->actingAs($this->admin('Consultant'))
            ->postJson(route('credit-simulator.internal.simulate'), [
                'loan_amount' => 1500,
                'term_years' => 1,
                'birth_date_1' => '1990-05-10',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['loan_amount', 'term_years']);
    }

    /** E os pisos chegam ao formulario, para o browser os poder aplicar. */
    public function test_the_floors_reach_the_form(): void
    {
        $this->enablePublicSimulator();

        $this->get(route('credit-simulator.public'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('limits.minLoanAmount', fn ($v) => (float) $v === 25000.0)
                ->where('limits.minTermYears', 5)
            );
    }

    // ------------------------------------------------------------- LF-100281
    // «A resposta ao gravar traz os valores antigos.» Todos os testes acima
    // afirmam sobre um GET a seguir — e é por isso que este defeito era
    // invisível à suite. Estes afirmam sobre a RESPOSTA À GRAVAÇÃO, que é o que
    // quem verifica (uma pessoa, um agente, um teste) tem à frente.

    /**
     * A página Inertia que uma resposta transporta, venha ela como JSON (visita
     * Inertia) ou embrulhada no HTML da raiz (primeiro carregamento).
     */
    private function inertiaPage($response): array
    {
        $body = $response->getContent();

        $json = json_decode($body, true);
        if (is_array($json) && isset($json['props'])) {
            return $json;
        }

        if (preg_match('/data-page="([^"]*)"/', $body, $matches)) {
            return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true) ?? [];
        }

        $this->fail('A resposta não transporta uma página Inertia.');
    }

    /**
     * A resposta a uma gravação como o browser a recebe: o redireccionamento já
     * seguido.
     *
     * Sem o cabeçalho `X-Inertia` de propósito. Com ele o Inertia compara a
     * versão dos assets e, quando há `public/build/manifest.json` no disco (há,
     * depois de um `npm run build`), devolve 409 a pedir um recarregamento
     * completo. A página vem na mesma — embrulhada no HTML da raiz, em
     * `data-page` — e é dela que estas asserções falam.
     */
    private function saveAndFollow(User $admin, array $payload): array
    {
        $response = $this->actingAs($admin)
            ->withHeaders(['Referer' => route('admin.credit-simulator-settings.index')])
            ->followingRedirects()
            ->post(route('admin.credit-simulator-settings.update'), $payload);

        $response->assertOk();

        return $this->inertiaPage($response);
    }

    /** A `version` que a página carregou, como o `useForm` a fixa. */
    private function versionFromIndex(User $admin): string
    {
        $response = $this->actingAs($admin)->get(route('admin.credit-simulator-settings.index'));

        return $this->inertiaPage($response)['props']['version'];
    }

    /**
     * A resposta ao `update` traz os valores PERSISTIDOS.
     *
     * Quem grava e confirma pela resposta tem de ver o que ficou gravado. Sem
     * esta asserção, o backoffice podia passar a montar os props a partir dos
     * valores submetidos (ou dos de fábrica) sem a suite dar por nada.
     */
    public function test_the_update_response_carries_the_persisted_values(): void
    {
        $admin = $this->admin();

        $page = $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => true,
            'simulador_publico_ativo' => true,
            'version' => CreditSimulatorSettings::version(),
        ]));

        $this->assertSame([], $page['props']['errors'] ?? []);
        $this->assertTrue($page['props']['settings']['taeg_enabled'], 'a resposta tem de trazer o valor gravado');
        $this->assertTrue($page['props']['settings']['simulador_publico_ativo']);
        $this->assertTrue(CreditSimulatorSettings::all()['taeg_enabled']);

        // E agora ao contrário, que é o caso do card: desligar e a resposta
        // continuar a dizer «ligado».
        $page = $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => false,
            'simulador_publico_ativo' => true,
            'version' => CreditSimulatorSettings::version(),
        ]));

        $this->assertSame([], $page['props']['errors'] ?? []);
        $this->assertFalse($page['props']['settings']['taeg_enabled'], 'desligar e a resposta dizer «ligado» é o defeito');
        $this->assertFalse(CreditSimulatorSettings::all()['taeg_enabled']);
    }

    /**
     * O contrato de que a página depende: a `version` que a resposta traz é a
     * que a gravação SEGUINTE precisa de mandar.
     *
     * É isto que permite gravar duas vezes seguidas sem recarregar. Se o
     * `index()` devolvesse uma versão velha (ou nenhuma), a segunda gravação
     * voltava a ser recusada e a resposta voltava a trazer os valores anteriores.
     */
    public function test_the_version_the_response_carries_is_the_one_the_next_save_needs(): void
    {
        $admin = $this->admin();

        $first = $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => true,
            'version' => $this->versionFromIndex($admin),
        ]));
        $this->assertSame([], $first['props']['errors'] ?? []);

        // A segunda gravação usa SÓ o que a primeira resposta trouxe — nunca
        // uma leitura nova da base de dados, que é o que a página não tem.
        $second = $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => false,
            'version' => $first['props']['version'],
        ]));

        $this->assertSame([], $second['props']['errors'] ?? [], 'a segunda gravação seguida não pode ser recusada');
        $this->assertFalse($second['props']['settings']['taeg_enabled']);
        $this->assertFalse(CreditSimulatorSettings::all()['taeg_enabled']);
    }

    /**
     * A página lê a BASE DE DADOS, não a config já hidratada.
     *
     * Os dois testes acima afirmam sobre a resposta à gravação e, sozinhos, não
     * conseguem ver isto: o `put()` termina em `apply()`, que despeja os valores
     * gravados dentro da `config()`, e no processo de teste a config é a mesma
     * para todos os pedidos. Uma página que servisse `defaults()` — os valores
     * de FÁBRICA — passava, porque encontrava a config já com os valores certos
     * lá dentro. Em produção cada pedido é um processo novo e a mesma página
     * serviria a tabela de fábrica a toda a gente.
     *
     * O `freshProcess()` entre a escrita e a leitura é o que modela isso. É por
     * isso — e só por isso — que este afirma sobre um `GET`: a pergunta não é «o
     * que traz a resposta», é «de onde é que a página lê».
     */
    public function test_the_settings_page_reads_the_database_not_the_hydrated_config(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(
            route('admin.credit-simulator-settings.update'),
            $this->settingsPayload([
                'taeg_enabled' => true,
                'simulador_publico_ativo' => true,
                'version' => CreditSimulatorSettings::version(),
            ])
        )->assertRedirect();

        // Cada pedido serve a config lida de novo do ficheiro, como em produção.
        $this->freshProcess();

        $page = $this->inertiaPage(
            $this->actingAs($admin)->get(route('admin.credit-simulator-settings.index'))
        );

        $this->assertTrue($page['props']['settings']['taeg_enabled'], 'a página serviu os valores de fábrica em vez dos gravados');
        $this->assertTrue($page['props']['settings']['simulador_publico_ativo']);
        // E os `defaults` continuam a ser os de fábrica — é deles que a página
        // distingue os valores em vigor, e confundir os dois apagava a diferença.
        $this->assertFalse($page['props']['defaults']['taeg_enabled']);
    }

    /**
     * E o bloqueio otimista continua a morder: reenviar a versão de ANTES da
     * primeira gravação é recusado, sem gravar nada.
     *
     * Era exactamente isto que acontecia em cada segunda gravação (o `useForm`
     * nunca relia a `version`), e o sintoma era o do card: a resposta traz os
     * valores anteriores. A forma preguiçosa de o resolver — deixar de mandar a
     * versão — está fechada aqui.
     */
    public function test_a_save_with_the_version_from_before_the_previous_save_is_refused(): void
    {
        $admin = $this->admin();

        $pageVersion = $this->versionFromIndex($admin);

        $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => true,
            'version' => $pageVersion,
        ]));
        $this->assertTrue(CreditSimulatorSettings::all()['taeg_enabled']);

        $stale = $this->saveAndFollow($admin, $this->settingsPayload([
            'taeg_enabled' => false,
            'version' => $pageVersion,
        ]));

        $this->assertArrayHasKey('version', $stale['props']['errors'] ?? []);
        $this->assertTrue(
            CreditSimulatorSettings::all()['taeg_enabled'],
            'a submissão desactualizada não pode ter gravado nada'
        );
        // A armadilha do card: a resposta a uma gravação RECUSADA traz os
        // valores anteriores porque são eles os que estão em vigor. É verdade —
        // e é por isso que o erro tem de vir com ela.
        $this->assertTrue($stale['props']['settings']['taeg_enabled']);
    }
}
