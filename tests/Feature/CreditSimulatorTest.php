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

        // Opção A (01/09) — o simulador público sai DESLIGADO de origem. Estes
        // testes exercem a mecânica das rotas públicas, não o valor de fábrica
        // do interruptor (esse tem teste próprio em CreditSimulatorSettingsTest),
        // por isso liga-se aqui pela mesma via que o backoffice usa: a linha na
        // tabela de settings, que CreditSimulatorSettings::apply() puxa para a
        // config em cada pedido.
        \App\Models\CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => true]
        );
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

    /**
     * Um prémio diferente por cenário, para se poder ver que cada cenário leva
     * o SEU (M-1) — a cotação depende do par (spread, TAN) que lhe é enviado.
     */
    private function mockInsurerQuotePerScenario(?int $times = null): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) use ($times) {
            $expectation = $mock->shouldReceive('quoteMonthly')
                ->andReturnUsing(function (array $input) {
                    // Prémio "sensível à taxa": 20 € + a TAN enviada, para o
                    // teste distinguir cotações feitas com pares diferentes.
                    return [
                        'monthly' => round(20 + (float) $input['euribor'], 2),
                        'annual' => null,
                        'raw' => [],
                    ];
                });
            if ($times !== null) {
                $expectation->times($times);
            }
        });
    }

    private function mockInsurerFailure(?int $times = null): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) use ($times) {
            $expectation = $mock->shouldReceive('quoteMonthly')
                ->andThrow(new RuntimeException('SOAP em baixo'));
            if ($times !== null) {
                $expectation->times($times);
            }
        });
    }

    /** Middleware efetivo de uma rota nomeada. */
    private function middlewareOf(string $routeName): array
    {
        return app('router')->getRoutes()->getByName($routeName)->gatherMiddleware();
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
        // Uma cotação por cenário (M-1) e nada mais: os 4 cenários custam 4
        // chamadas na primeira renderização e ZERO em cada refresh, porque o
        // resultado de cada uma fica em sessão (B-1).
        $this->mockInsurerQuote(23.45, times: 4);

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

    /**
     * B-1 (BLOCKER) — com o segurador em baixo, N refreshes da página de
     * resultados dão UMA chamada SOAP, não N.
     *
     * Duas coisas em conjunto: (a) a sessão guarda também a FALHA de cada
     * cenário (sentinela "já tentámos e não há"), por isso um refresh não volta
     * a cotar; (b) à primeira falha os cenários restantes são marcados
     * indisponíveis sem serem chamados, por isso o custo de um segurador em
     * baixo é 1 chamada e não 4. Antes desta correção eram 8 chamadas de 12 s
     * síncronas em 8 refreshes — o suficiente para prender o pool de workers.
     */
    public function test_a_failing_quote_is_cached_so_refreshes_never_hit_the_insurer_again(): void
    {
        $this->mockInsurerFailure(times: 1);

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        for ($i = 0; $i < 8; $i++) {
            $this->get(route('credit-simulator.public.results'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('insuranceUnavailable', true)
                    ->where('scenarios.0.banks.0.seguro_vida', '')
                );
        }

        // O `times(1)` do mock é a asserção: 1 POST + 8 refreshes = 1 SOAP.
    }

    /**
     * M-1 — cada cenário é cotado com o SEU par (spread, TAN), o mesmo par que
     * vai para as linhas "Spread"/"TAN" do mapa. Antes ia uma cotação única,
     * com spread e euribor a '0', reutilizada nas quatro TAN — o prémio
     * divergia do que a GC obtém no mapa dela para os mesmos inputs.
     */
    public function test_each_scenario_is_quoted_with_its_own_rate_pair(): void
    {
        $this->mockInsurerQuotePerScenario(times: 4);

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload());

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // TAN 3,65 / 3,85 / 3,10 / 3,30 → prémios distintos.
                ->where('scenarios.0.banks.0.seguro_vida', '23,65')
                ->where('scenarios.1.banks.0.seguro_vida', '23,85')
                ->where('scenarios.2.banks.0.seguro_vida', '23,10')
                ->where('scenarios.3.banks.0.seguro_vida', '23,30')
                ->where('insuranceUnavailable', false)
            );
    }

    // ------------------------------------------------------------- anti-abuso

    /**
     * M-7 — o campo-armadilha. Invisível e fora do tab order: só um robô o
     * preenche, e nada é escrito quando isso acontece.
     */
    public function test_a_filled_honeypot_stores_nothing(): void
    {
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'website' => 'http://spam.example',
        ]))->assertSessionHasErrors('website');

        $this->assertSame(0, CreditSimulationLead::count());
        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));
    }

    /**
     * M-7 — dedupe: a mesma pessoa (email + telefone) dentro da janela
     * reaproveita o lead e atualiza-o, em vez de criar linhas iguais.
     */
    public function test_repeat_submissions_reuse_the_lead_instead_of_duplicating_it(): void
    {
        $this->mockInsurerQuote();

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload());
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload(['term_years' => 25]));
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload(['term_years' => 20]));

        $this->assertSame(1, CreditSimulationLead::count());
        // Fica a simulação mais recente.
        $this->assertSame(20, CreditSimulationLead::first()->term_years);
    }

    public function test_a_different_contact_is_a_different_lead(): void
    {
        $this->mockInsurerQuote();

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload());
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'client_email' => 'joao@example.com',
        ]));
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'client_phone' => '939999999',
        ]));

        $this->assertSame(3, CreditSimulationLead::count());
    }

    /**
     * B-1 / M-5 — os três caminhos que podem abrir SOAP têm limitador. Chave
     * por sessão (público) e por utilizador (interno): enquanto os trusted
     * proxies não estiverem corrigidos (LF-1128) um balde por IP seria um
     * balde global — ver AppServiceProvider.
     */
    public function test_every_soap_capable_route_is_throttled(): void
    {
        $this->assertContains('throttle:credit-simulator-store', $this->middlewareOf('credit-simulator.public.store'));
        $this->assertContains('throttle:credit-simulator-results', $this->middlewareOf('credit-simulator.public.results'));
        $this->assertContains('throttle:credit-simulator-internal', $this->middlewareOf('credit-simulator.internal.simulate'));
    }

    public function test_the_internal_simulate_endpoint_is_rate_limited_per_user(): void
    {
        $this->mockInsurerQuote();
        Role::findOrCreate('Consultant', 'web');
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $payload = [
            'loan_amount' => 150000,
            'term_years' => 25,
            'birth_date_1' => '1988-01-15',
        ];

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($user)->postJson(route('credit-simulator.internal.simulate'), $payload)->assertOk();
        }
        $this->actingAs($user)->postJson(route('credit-simulator.internal.simulate'), $payload)->assertStatus(429);
    }

    // ------------------------------------------------------------- validações

    public function test_the_loan_cannot_exceed_the_acquisition_value(): void
    {
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'loan_amount' => 250000,
            'acquisition_value' => 200000,
        ]))->assertSessionHasErrors('loan_amount');

        $this->assertSame(0, CreditSimulationLead::count());

        // Sem valor de aquisição (transferência) a regra não se aplica.
        $this->mockInsurerQuote();
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'loan_amount' => 250000,
            'acquisition_value' => null,
        ]))->assertSessionHasNoErrors();
    }

    public function test_absurd_birth_dates_are_rejected_before_any_soap_call(): void
    {
        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'birth_date_1' => '1850-01-01',
        ]))->assertSessionHasErrors('birth_date_1');

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'birth_date_2' => '1850-01-01',
        ]))->assertSessionHasErrors('birth_date_2');

        $this->assertSame(0, CreditSimulationLead::count());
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
    /**
     * A4 — o caminho que interessava se o #240 fosse mergado ANTES do #195: sem
     * a tabela `marketing_consents` o simulador não podia partir, e o
     * consentimento ficava nas colunas do próprio lead.
     *
     * Esse cenário deixou de existir: o #195 entrou em `main` a 01/09, portanto
     * a migração cria sempre a tabela. Até aqui este teste só passava porque o
     * CreditSimulatorMarketingConsentTest largava a tabela no seu tearDown e
     * corre antes deste por ordem alfabética — ou seja, a asserção dependia de
     * um efeito secundário de outra classe, e esse tearDown derrubava seis
     * testes de três classes alheias ao simulador. Segue o mesmo caminho dos
     * quatro testes do CreditSimulatorConsentFallbackTest, que se desativam a
     * si próprios pela mesma razão.
     */
    public function test_the_public_flow_survives_without_the_marketing_consent_register(): void
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('marketing_consents')) {
            $this->markTestSkipped(
                'A tabela do #195 já está publicada: a janela "#240 antes do #195" deixou de existir '
                .'e este caminho é inalcançável.'
            );
        }

        $this->mockInsurerQuote();

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $this->assertDatabaseHas('credit_simulation_leads', [
            'email' => 'maria@example.com',
            'marketing_consent' => 1,
        ]);

        $this->get(route('credit-simulator.public.results'))->assertOk();
    }

    /**
     * LF-100246 — the credit simulator no longer has its own homepage card: it
     * is reached through «Simular» (the Simuladores page), present on every
     * flat homepage, while no homepage or area keeps the separate card.
     */
    public function test_every_homepage_reaches_the_credit_simulator_through_simular(): void
    {
        $dir = resource_path('js/Components/Homepage/Responsibilities');
        $roleFiles = glob($dir.'/*.jsx');
        $this->assertNotEmpty($roleFiles);

        foreach ($roleFiles as $file) {
            $this->assertStringContainsString(
                '<SimulateCard',
                file_get_contents($file),
                basename($file).' está sem o cartão «Simular»'
            );
        }

        foreach (array_merge($roleFiles, glob($dir.'/TopLevel/*.jsx')) as $file) {
            $this->assertStringNotContainsString(
                'CreditSimulatorCard',
                file_get_contents($file),
                basename($file).' ainda tem o cartão separado do Simulador de Crédito'
            );
        }

        $this->assertStringContainsString(
            'credit-simulator.internal',
            file_get_contents(resource_path('js/Pages/Simulate/Index.jsx')),
            'A página Simuladores deixou de ligar ao simulador de crédito'
        );
    }

    /**
     * Uma rota pública sem autenticação não pode responder 500 a input mal
     * formado. O `client_email` era posto em minúsculas ANTES da validação, e
     * `client_email[]=x` chegava ao `Str::lower()` como array: TypeError do
     * `mb_strtolower()` e 500. Agora só se normaliza o que já é texto, e é a
     * regra `string` que o rejeita — 422, como qualquer outro campo inválido.
     */
    public function test_a_non_string_email_is_rejected_instead_of_crashing(): void
    {
        $payload = $this->validPublicPayload();
        $payload['client_email'] = ['x'];

        $this->post(route('credit-simulator.public.store'), $payload)
            ->assertStatus(302)
            ->assertSessionHasErrors('client_email');

        $this->assertDatabaseCount('credit_simulation_leads', 0);
    }

    /**
     * O B-1 guarda as falhas para um refresh não voltar a chamar o segurador —
     * mas guardá-las PARA SEMPRE fazia de um timeout de um segundo um
     * "indicativo indisponível" permanente: o quoteScenarios corta a direito à
     * primeira falha, portanto marca os quatro cenários, e a única saída era a
     * pessoa mudar um input, coisa que não tem como adivinhar.
     *
     * Passada a janela, a falha cai e volta a ser tentada.
     */
    public function test_a_stale_quote_failure_is_retried_so_a_blip_can_recover(): void
    {
        $calls = 0;
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('quoteMonthly')->andReturnUsing(function () use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new RuntimeException('SOAP em baixo');
                }

                return ['monthly' => 23.45, 'annual' => 281.40, 'raw' => []];
            });
        });

        $this->post(route('credit-simulator.public.store'), $this->validPublicPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        // Dentro da janela: continua indisponível e o segurador não é chamado
        // outra vez (é o B-1, que esta correção não pode partir).
        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceUnavailable', true));
        $this->assertSame(1, $calls, 'o refresh dentro da janela não pode chamar o segurador');

        // Passada a janela, tenta outra vez — e recupera.
        $this->travel(3)->minutes();

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('insuranceUnavailable', false));
        $this->assertGreaterThan(1, $calls, 'passada a janela, a cotação tinha de ser tentada de novo');
    }

    /**
     * Linha 1098 do relatório da L&F (ID 383) — "a simulação de créditos tem de
     * estar disponível em todos os nossos simuladores genéricos". A página
     * /simular tem uma secção "Qual o crédito que queres simular?" que mandava
     * para o FORMULÁRIO de Financiamento: perguntava o que se queria simular e
     * depois não simulava nada.
     *
     * A bandeira decide para onde o cartão aponta, e existe porque a superfície
     * pública tem interruptor e sai desligada de origem — com ela desligada o
     * cartão volta ao caminho antigo em vez de convidar para uma página
     * "temporariamente indisponível".
     */
    public function test_the_simulators_page_knows_whether_the_public_simulator_is_on(): void
    {
        $this->get(route('simulate'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Simulate/Index')
                ->where('creditSimulatorEnabled', true)
            );

        \App\Models\CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => false]
        );

        $this->get(route('simulate'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('creditSimulatorEnabled', false)
            );
    }

    /** E o mesmo para o atalho na página pública de Financiamento. */
    public function test_the_financing_page_hides_the_shortcut_when_the_simulator_is_off(): void
    {
        $this->get(route('financiamento'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Financiamento')
                ->where('creditSimulatorEnabled', true)
            );

        \App\Models\CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => false]
        );

        $this->get(route('financiamento'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('creditSimulatorEnabled', false)
            );
    }
}
