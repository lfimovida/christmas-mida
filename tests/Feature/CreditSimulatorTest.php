<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\CreditSimulationSentNotification;
use App\Notifications\NewCreditSimulationLeadNotification;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-264 — o simulador de crédito genérico, público e privado.
 *
 * Público (LF-100171, decisão do Francisco 02/09): os resultados aparecem SEM
 * dados do cliente — o POST da simulação guarda só os inputs em sessão. A lead
 * nasce num passo OPCIONAL, depois dos resultados (/simular-credito/contacto):
 * "receber a simulação por email" e/ou "ser contactado por um gestor". É esse
 * passo, e só ele, que escreve uma lead — no Centro de Leads, origem
 * «Simulador de Crédito», com a simulação em lead_credit_simulations (LF-1137)
 * — e só com pelo menos um contacto e os consentimentos RGPD. Privado: aberto a todos os
 * perfis internos, sem lead. Nos dois, a cotação do seguro de vida degrada
 * graciosamente quando o SOAP falha.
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

        // LF-1131 — o aviso interno de lead nova vai para os papéis CEO e
        // CreditManager; sem eles o EmailNotificationService regista um erro
        // (LF-100169) que não é o que estes testes procuram.
        foreach (['CEO', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    /** Os inputs da simulação — tudo o que o formulário público pede agora. */
    private function simulationPayload(array $overrides = []): array
    {
        return array_merge([
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'birth_date_2' => null,
        ], $overrides);
    }

    /** O passo opcional de contacto, por defeito "quero que um gestor me ligue". */
    private function contactPayload(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'Maria Exemplo',
            'client_email' => 'maria@example.com',
            'client_phone' => '912345678',
            'request_email' => false,
            'request_call' => true,
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
        ], $overrides);
    }

    private function simulate(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.store'), $this->simulationPayload($overrides));
    }

    private function requestContact(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.contact'), $this->contactPayload($overrides));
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
                    // LF-1529: the TAN goes as Euribor + spread, so both add up.
                    return [
                        'monthly' => round(20 + (float) $input['euribor'] + (float) $input['spread'], 2),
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

    public function test_results_need_a_simulation_in_session(): void
    {
        // Sem simulação em sessão, a página de resultados devolve ao formulário.
        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));

        $this->assertSame(0, Lead::count());
    }

    /**
     * LF-100171 — o coração da mudança: os resultados aparecem sem nome, sem
     * email, sem telefone e sem consentimentos. Nada é escrito na base de
     * dados. Uma cotação por cenário (M-1): 4 chamadas na primeira
     * renderização e ZERO em cada refresh (B-1).
     */
    public function test_results_are_shown_without_any_contact_data(): void
    {
        $this->mockInsurerQuote(23.45, times: 4);

        $this->simulate()->assertRedirect(route('credit-simulator.public.results'));

        $this->assertSame(0, Lead::count());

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
                // O passo de contacto está por dar — a página mostra a oferta.
                ->where('contactRequest.submitted', false)
                ->has('marketingConsentText')
            );

        // Refresh: continua OK e NÃO volta a bater no segurador (o mock exige
        // exatamente quatro chamadas).
        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scenarios.0.banks.0.seguro_vida', '23,45'));

        $this->assertSame(0, Lead::count());
    }

    /**
     * Mandar os dados do cliente junto com a simulação (um formulário antigo,
     * um robô que preenche tudo) não cria lead: o único caminho que escreve é
     * o passo de contacto.
     */
    public function test_contact_data_sent_with_the_simulation_is_ignored(): void
    {
        $this->mockInsurerQuote();

        $this->simulate($this->contactPayload())
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->assertSame(0, Lead::count());
    }

    /** LF-100171 — a lead nasce no passo de contacto, com a simulação da sessão. */
    public function test_a_lead_is_created_only_through_the_contact_step(): void
    {
        $this->mockInsurerQuote();

        $this->simulate(['term_years' => 25]);
        $this->assertSame(0, Lead::count());

        $this->requestContact()
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('credit-simulator.public.results'));

        // LF-1137 — a pessoa é uma lead do Centro de Leads (origem «Simulador
        // de Crédito», no centro; só a direção a vê e atribui — André, 05/09) …
        $this->assertDatabaseHas('leads', [
            'source' => 'simulador_credito',
            'name' => 'Maria Exemplo',
            'email' => 'maria@example.com',
            'phone' => '+351912345678',
            'phone_normalized' => '912345678',
            'interest' => 'financiamento',
            'status' => 'novo',
            'pool_state' => 'pool',
        ]);
        // … e a simulação + consentimentos + pedido ficam na tabela 1:1.
        $this->assertDatabaseHas('lead_credit_simulations', [
            'lead_id' => Lead::first()->id,
            'data_consent' => 1,
            'privacy_consent' => 1,
            'marketing_consent' => 0,
            'request_call' => 1,
            'request_email' => 0,
            // Os inputs vêm da SESSÃO, não do formulário de contacto.
            'loan_amount' => 180000,
            'term_years' => 25,
        ]);

        // A página passa a mostrar a confirmação em vez da oferta.
        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contactRequest.submitted', true)
                ->where('contactRequest.requestCall', true)
                ->where('contactRequest.requestEmail', false)
            );
    }

    public function test_without_the_rgpd_consents_no_lead_is_stored(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['data_consent' => false])
            ->assertSessionHasErrors('data_consent');

        $this->requestContact(['privacy_consent' => false])
            ->assertSessionHasErrors('privacy_consent');

        $this->assertSame(0, Lead::count());

        // E os resultados continuam abertos — o consentimento só guarda a
        // lead, não guarda a página.
        $this->get(route('credit-simulator.public.results'))->assertOk();
    }

    /** Pelo menos UM contacto: sem email nem telefone não há lead. */
    public function test_without_any_contact_no_lead_is_stored(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => '', 'client_phone' => '', 'request_call' => false, 'request_email' => true])
            ->assertSessionHasErrors(['client_email', 'client_phone']);

        $this->requestContact(['client_email' => null, 'client_phone' => null])
            ->assertSessionHasErrors(['client_email', 'client_phone']);

        $this->assertSame(0, Lead::count());
    }

    /** O nome é opcional; um só contacto chega. */
    public function test_a_single_contact_is_enough_and_the_name_is_optional(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_name' => '', 'client_email' => '', 'client_phone' => '912345678'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('leads', [
            'name' => null,
            'email' => null,
            'phone' => '+351912345678',
        ]);
        $this->assertDatabaseHas('lead_credit_simulations', ['request_call' => 1]);
    }

    /** O pedido exige o contacto que lhe corresponde. */
    public function test_each_request_needs_its_own_contact(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        // Receber por email sem email.
        $this->requestContact(['request_email' => true, 'request_call' => false, 'client_email' => ''])
            ->assertSessionHasErrors('client_email');

        // Chamada sem telefone.
        $this->requestContact(['request_call' => true, 'client_phone' => ''])
            ->assertSessionHasErrors('client_phone');

        $this->assertSame(0, Lead::count());
    }

    /** Contactos sem pedido nenhum não são uma lead: a pessoa tem de escolher. */
    public function test_a_contact_without_a_request_is_refused(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['request_email' => false, 'request_call' => false])
            ->assertSessionHasErrors('request_call');

        $this->assertSame(0, Lead::count());
    }

    /** Sem simulação em sessão não há lead — não haveria nada para enviar. */
    public function test_the_contact_step_needs_a_simulation_in_session(): void
    {
        $this->requestContact()->assertRedirect(route('credit-simulator.public'));

        $this->assertSame(0, Lead::count());
    }

    /**
     * "Receber a simulação por email": sai pelas Definições de Email, para o
     * endereço do formulário, com os cenários da sessão.
     */
    public function test_the_simulation_is_emailed_when_asked(): void
    {
        $this->mockInsurerQuote(23.45, times: 4);
        Notification::fake();

        $this->simulate();
        $this->get(route('credit-simulator.public.results'))->assertOk();

        $this->requestContact(['request_email' => true, 'request_call' => false])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Enviámos'));

        Notification::assertSentOnDemand(
            CreditSimulationSentNotification::class,
            function ($notification, $channels, $notifiable) {
                $data = $notification->logData();

                return in_array('maria@example.com', (array) ($notifiable->routes['mail'] ?? []), true)
                    && count($data['scenarios']) === 4
                    && $data['scenarios'][0]['label'] === 'Taxa variável 6 meses'
                    && $data['scenarios'][0]['seguro_vida'] === '23,45'
                    && (float) $data['loan_amount'] === 180000.0;
            }
        );

        $this->assertDatabaseHas('leads', ['email' => 'maria@example.com']);
        $this->assertDatabaseHas('lead_credit_simulations', [
            'request_email' => 1,
            'request_call' => 0,
        ]);

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contactRequest.submitted', true)
                ->where('contactRequest.requestEmail', true)
                ->where('contactRequest.emailSent', true)
            );
        // O email usou as cotações da sessão: continuam a ser 4 chamadas.
    }

    /**
     * O email sai mesmo (transporte `array`), com os cenários e os valores
     * que a página mostrou — e o aviso interno diz o que foi pedido. Sem
     * Notification::fake(): é o template Blade que está aqui a ser provado.
     */
    public function test_the_simulation_email_renders_the_scenarios(): void
    {
        $this->mockInsurerQuote(23.45);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => true, 'client_name' => 'Maria Exemplo'])
            ->assertSessionHasNoErrors();

        $messages = collect(app('mailer')->getSymfonyTransport()->messages());
        $this->assertNotEmpty($messages, 'nenhum email saiu pelo transporte array');

        $toMaria = $messages->first(fn ($sent) => collect($sent->getEnvelope()->getRecipients())
            ->contains(fn ($address) => $address->getAddress() === 'maria@example.com'));
        $this->assertNotNull($toMaria, 'a simulação não foi enviada para o endereço do formulário');

        $body = $toMaria->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Olá Maria Exemplo', $body);
        $this->assertStringContainsString('Taxa variável 6 meses', $body);
        $this->assertStringContainsString('Taxa fixa', $body);
        $this->assertStringContainsString('23,45 €', $body);
        $this->assertStringContainsString('180.000,00 €', $body);
        $this->assertStringContainsString(route('financiamento'), $body);
        // Nunca um documento oficial.
        $this->assertStringContainsString('Valores indicativos', $body);

        $toCeo = $messages->first(fn ($sent) => collect($sent->getEnvelope()->getRecipients())
            ->contains(fn ($address) => $address->getAddress() === $ceo->email));
        $this->assertNotNull($toCeo, 'o aviso interno de lead nova não saiu');
        $internal = $toCeo->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Pediu:', $internal);
        $this->assertStringContainsString('contacto de um gestor de crédito', $internal);
        $this->assertStringContainsString('receber a simulação por email', $internal);
    }

    /** Regra da casa: com o tipo desligado no painel, não sai email nenhum. */
    public function test_the_simulation_email_obeys_the_email_settings(): void
    {
        $this->mockInsurerQuote();
        Notification::fake();

        $type = EmailNotificationType::where('key', 'credit_simulation_sent')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['is_enabled' => false]);

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => false])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Registámos'));

        Notification::assertNotSentTo(
            new \Illuminate\Notifications\AnonymousNotifiable,
            CreditSimulationSentNotification::class
        );
        // A lead fica na mesma: o email é best effort, o pedido não.
        $this->assertDatabaseHas('leads', ['email' => 'maria@example.com']);
        $this->assertDatabaseHas('lead_credit_simulations', ['request_email' => 1]);

        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contactRequest.submitted', true)
                ->where('contactRequest.emailSent', false)
            );
    }

    /** O aviso interno diz o que a pessoa pediu — é a diferença para a GC. */
    public function test_the_internal_notice_says_what_was_asked(): void
    {
        $this->mockInsurerQuote();
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => true]);

        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class, function ($notification) {
            $data = $notification->logData();

            return $data['request_call'] === true && $data['request_email'] === true
                && $data['lead_email'] === 'maria@example.com';
        });
    }

    public function test_the_marketing_consent_is_optional_but_persisted(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['marketing_consent' => true])
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->assertDatabaseHas('leads', ['email' => 'maria@example.com']);
        $this->assertDatabaseHas('lead_credit_simulations', ['marketing_consent' => 1]);
    }

    /** Uma simulação nova volta a oferecer o passo de contacto. */
    public function test_a_new_simulation_resets_the_contact_step(): void
    {
        $this->mockInsurerQuote();

        $this->simulate();
        $this->requestContact();
        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('contactRequest.submitted', true));

        $this->simulate(['term_years' => 20]);
        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('contactRequest.submitted', false));

        // E a lead anterior ficou como estava — ainda não houve segundo pedido.
        $this->assertSame(1, Lead::count());
        $this->assertSame(30, Lead::first()->creditSimulation->term_years);
    }

    public function test_a_failed_insurance_quote_degrades_gracefully(): void
    {
        $this->mockInsurerFailure();

        $this->simulate()->assertRedirect(route('credit-simulator.public.results'));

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

        $this->simulate()->assertRedirect(route('credit-simulator.public.results'));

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

        $this->simulate();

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
     * M-7 — o campo-armadilha, nos DOIS formulários. Invisível e fora do tab
     * order: só um robô o preenche, e nada é escrito quando isso acontece.
     */
    /**
     * M-7 / revisão #267 — o honeypot é SILENCIOSO nos dois formulários: o
     * robô recebe a resposta de uma submissão boa (nunca um 422 a nomear o
     * campo-armadilha) e nada fica em sessão, na base de dados ou no correio.
     */
    public function test_a_filled_honeypot_stores_nothing(): void
    {
        Notification::fake();

        $this->simulate(['website' => 'http://spam.example'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('credit-simulator.public.results'));
        // Nada em sessão: os resultados mandam de volta para o formulário.
        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));

        $this->mockInsurerQuote();
        $this->simulate();
        $this->requestContact(['website' => 'http://spam.example', 'request_email' => true, 'request_call' => true])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('credit-simulator.public.results'));
        // Um array no campo também é um robô (o formulário só manda texto).
        $this->requestContact(['website' => ['x']])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->assertSame(0, Lead::count());
        Notification::assertNothingSent();
        // E a página continua a OFERECER o passo de contacto — não ficou
        // "submetido" por causa do robô.
        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('contactRequest.submitted', false));
    }

    /**
     * Revisão #267 — o email da simulação vai para um endereço que ninguém
     * confirmou, e cada pedido volta a enviá-lo (o dedupe reaproveita a
     * lead, não o envio). Sem teto por endereço o simulador era um repetidor
     * para a caixa de correio de terceiros. A partir do teto a lead fica na
     * mesma e a página diz "registámos", não "enviámos".
     */
    public function test_the_simulation_email_is_capped_per_address(): void
    {
        $this->mockInsurerQuote();
        Notification::fake();

        $this->simulate();
        for ($i = 1; $i <= 3; $i++) {
            $this->requestContact(['request_email' => true, 'request_call' => false])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success', fn ($message) => str_contains($message, 'Enviámos'));
        }
        Notification::assertSentOnDemandTimes(CreditSimulationSentNotification::class, 3);

        // O quarto, mesmo com uma simulação nova, já não sai.
        $this->simulate(['term_years' => 20]);
        $this->requestContact(['request_email' => true, 'request_call' => false])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Registámos'));
        Notification::assertSentOnDemandTimes(CreditSimulationSentNotification::class, 3);

        // A lead ficou (uma só: dedupe) com a simulação mais recente — e a
        // página diz a verdade sobre ESTA simulação: pedido registado, email
        // não enviado.
        $this->assertSame(1, Lead::count());
        $this->assertSame(20, Lead::first()->creditSimulation->term_years);
        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('contactRequest.submitted', true)
                ->where('contactRequest.requestEmail', true)
                ->where('contactRequest.emailSent', false)
            );

        // O teto é POR ENDEREÇO: outra pessoa (mesma sessão, mesmo IP) recebe.
        $this->requestContact(['request_email' => true, 'request_call' => false, 'client_email' => 'outra@example.com'])
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Enviámos'));
        Notification::assertSentOnDemandTimes(CreditSimulationSentNotification::class, 4);
    }

    /**
     * O nome entra pelo formulário público e sai em DOIS emails HTML (o da
     * pessoa e o aviso interno): tem de chegar escapado aos dois.
     */
    public function test_the_name_is_escaped_in_both_emails(): void
    {
        $this->mockInsurerQuote(23.45);
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $name = '<img src=x onerror=alert(1)>Maria';

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => true, 'client_name' => $name])
            ->assertSessionHasNoErrors();

        $messages = collect(app('mailer')->getSymfonyTransport()->messages());
        $this->assertCount(2, $messages, 'esperava o email da pessoa e o aviso interno');

        foreach ($messages as $sent) {
            $body = $sent->getOriginalMessage()->getHtmlBody();
            $this->assertStringNotContainsString('<img src=x', $body);
            $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;Maria', $body);
        }
    }

    /**
     * Só telefone + caixa de marketing: NÃO nasce linha em marketing_consents
     * (o registo canónico é por email — sem email não há duplo opt-in nem link
     * de cancelamento). A flag fica na lead e o estado lê-se como «sem email
     * para confirmar» (LF-100180): nem «Sim», nem um «pendente» que nunca se
     * resolve, porque sem email não há confirmação possível.
     */
    public function test_a_phone_only_lead_keeps_marketing_out_of_the_canonical_register(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => '', 'client_phone' => '912345678', 'marketing_consent' => true])
            ->assertSessionHasNoErrors();

        $lead = Lead::firstOrFail();
        $this->assertNull($lead->email);
        $this->assertTrue($lead->creditSimulation->marketing_consent);
        $this->assertSame('no_email', $lead->marketingState());
        $this->assertSame('Sem email para confirmar', Lead::marketingStateLabel($lead->marketingState()));

        $this->assertSame(0, \App\Models\MarketingConsent::query()->count());
        $this->assertSame(0, \App\Models\MarketingConsent::query()->whereNull('email')->orWhere('email', '')->count());
    }

    /**
     * M-7 — dedupe: a mesma pessoa (email + telefone) dentro da janela
     * reaproveita a lead e atualiza-a, em vez de criar linhas iguais. Os
     * pedidos acumulam-se: pedir a chamada depois do email não desfaz o email.
     */
    public function test_repeat_requests_reuse_the_lead_instead_of_duplicating_it(): void
    {
        $this->mockInsurerQuote();

        $this->simulate();
        $this->requestContact(['request_email' => true, 'request_call' => false]);
        $this->simulate(['term_years' => 25]);
        $this->requestContact(['request_email' => false, 'request_call' => true]);
        $this->simulate(['term_years' => 20]);
        $this->requestContact();

        $this->assertSame(1, Lead::count());
        $lead = Lead::first();
        // Fica a simulação mais recente, e os dois pedidos; a contagem diz
        // quantas vezes a pessoa simulou.
        $this->assertSame(20, $lead->creditSimulation->term_years);
        $this->assertTrue($lead->creditSimulation->request_email);
        $this->assertTrue($lead->creditSimulation->request_call);
        $this->assertSame(3, $lead->creditSimulation->submission_count);
    }

    /** Pessoas sem NENHUM contacto em comum são leads diferentes. */
    public function test_a_different_contact_is_a_different_lead(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact();
        $this->requestContact(['client_email' => 'joao@example.com', 'client_phone' => '939999999']);
        $this->requestContact(['client_email' => 'ana@example.com', 'client_phone' => '921111111']);

        $this->assertSame(3, Lead::count());
    }

    /** O dedupe também funciona com um contacto só (NULL conta como parte do par). */
    public function test_a_single_contact_lead_is_deduped_too(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => '', 'client_phone' => '912345678']);
        $this->requestContact(['client_email' => '', 'client_phone' => '912345678']);
        $this->requestContact(['client_email' => 'maria@example.com', 'client_phone' => '', 'request_call' => false, 'request_email' => true]);
        $this->requestContact(['client_email' => 'maria@example.com', 'client_phone' => '', 'request_call' => false, 'request_email' => true]);

        $this->assertSame(2, Lead::count());
    }

    /**
     * Correção pós-Chrome (05/09) — a regra é email OU telefone, não o par
     * exato. Quem pede a chamada só com o telefone e volta a pedir o email com
     * telefone + email é UMA pessoa: a lead fica com os dois contactos e os
     * dois pedidos, sem segunda linha.
     */
    public function test_a_phone_only_lead_is_not_enriched_by_an_unproven_email(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => '', 'client_phone' => '900000000', 'request_call' => true, 'request_email' => false])
            ->assertSessionHasNoErrors();
        $this->requestContact(['client_email' => 'chrome@invalid.example', 'client_phone' => '900000000', 'request_call' => false, 'request_email' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Lead::count());
        $lead = Lead::first();
        // LF-100637 — um telefone só não prova nada: fica na cronologia.
        $this->assertNull($lead->email);
        $this->assertSame('+351900000000', $lead->phone);
        $this->assertTrue($lead->creditSimulation->request_call);
        $this->assertFalse($lead->creditSimulation->request_email);
        $this->assertTrue($lead->activities()->where('note', 'like', '%Contactos não confirmados%')->exists());
    }

    /** O inverso também: o email que veio primeiro não se perde quando só vem o telefone. */
    public function test_a_missing_contact_never_erases_the_one_already_stored(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => 'maria@example.com', 'client_phone' => '912345678']);
        $this->requestContact(['client_email' => '', 'client_phone' => '912345678']);
        $this->requestContact(['client_email' => 'maria@example.com', 'client_phone' => '', 'request_call' => false, 'request_email' => true]);

        $this->assertSame(1, Lead::count());
        $lead = Lead::first();
        $this->assertSame('maria@example.com', $lead->email);
        $this->assertSame('+351912345678', $lead->phone);
    }

    /** Sem nada em comum (email só, depois telefone com outro email ou sem email) são duas pessoas. */
    public function test_leads_with_nothing_in_common_stay_apart(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => 'maria@example.com', 'client_phone' => '', 'request_call' => false, 'request_email' => true]);
        $this->requestContact(['client_email' => 'joao@example.com', 'client_phone' => '939999999']);
        $this->requestContact(['client_email' => '', 'client_phone' => '921111111']);

        $this->assertSame(3, Lead::count());
        $this->assertSame(
            [null, 'joao@example.com', 'maria@example.com'],
            Lead::query()->orderByRaw('email IS NULL DESC, email')->pluck('email')->all()
        );
    }

    /** O mesmo número escrito de maneiras diferentes é o mesmo telefone. */
    public function test_the_phone_is_normalised_before_deduping(): void
    {
        $this->mockInsurerQuote();
        $this->simulate();

        $this->requestContact(['client_email' => '', 'client_phone' => '900 000 000']);
        $this->requestContact(['client_email' => '', 'client_phone' => '+351900000000']);
        $this->requestContact(['client_email' => '', 'client_phone' => '00351 900-000-000']);

        $this->assertSame(1, Lead::count());
    }

    /** A segunda submissão da mesma pessoa (agora com email) NÃO manda segundo aviso interno. */
    public function test_an_unproven_submission_on_an_open_lead_warns_the_team_with_the_flag(): void
    {
        $this->mockInsurerQuote();
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->simulate();
        $this->requestContact(['client_email' => '', 'client_phone' => '900000000', 'request_call' => true, 'request_email' => false]);
        $this->requestContact(['client_email' => 'chrome@invalid.example', 'client_phone' => '+351 900 000 000', 'request_call' => false, 'request_email' => true]);

        $this->assertSame(1, Lead::count());
        Notification::assertSentToTimes($ceo, NewCreditSimulationLeadNotification::class, 2);
        Notification::assertSentTo($ceo, NewCreditSimulationLeadNotification::class,
            fn ($n) => ($n->toArray($ceo)['data']['contacts_unconfirmed'] ?? null) === true);
    }

    /**
     * B-1 / M-5 — os caminhos que podem abrir SOAP têm limitador. Chave por
     * sessão (público) e por utilizador (interno). O passo de contacto também:
     * cota o seguro se a sessão ainda não o tiver, e manda email.
     */
    public function test_every_soap_capable_route_is_throttled(): void
    {
        $this->assertContains('throttle:credit-simulator-store', $this->middlewareOf('credit-simulator.public.store'));
        $this->assertContains('throttle:credit-simulator-store', $this->middlewareOf('credit-simulator.public.contact'));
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
        $this->simulate([
            'loan_amount' => 250000,
            'acquisition_value' => 200000,
        ])->assertSessionHasErrors('loan_amount');

        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));

        // Sem valor de aquisição (transferência) a regra não se aplica.
        $this->mockInsurerQuote();
        $this->simulate([
            'loan_amount' => 250000,
            'acquisition_value' => null,
        ])->assertSessionHasNoErrors();
    }

    public function test_absurd_birth_dates_are_rejected_before_any_soap_call(): void
    {
        $this->simulate(['birth_date_1' => '1850-01-01'])
            ->assertSessionHasErrors('birth_date_1');

        $this->simulate(['birth_date_2' => '1850-01-01'])
            ->assertSessionHasErrors('birth_date_2');

        $this->get(route('credit-simulator.public.results'))
            ->assertRedirect(route('credit-simulator.public'));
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
        $this->assertSame(0, Lead::count());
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

        $this->simulate();
        $this->requestContact(['marketing_consent' => true])
            ->assertRedirect(route('credit-simulator.public.results'));

        $this->assertDatabaseHas('leads', ['email' => 'maria@example.com']);
        $this->assertDatabaseHas('lead_credit_simulations', ['marketing_consent' => 1]);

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
            // LF-1437 — o 3D Designer é recusado nos simuladores
            // (VisualDesignerAccess): a página dele não oferece «Simular».
            if (basename($file) === '3DDesignerResponsibilities.jsx') {
                $this->assertStringNotContainsString('<SimulateCard', file_get_contents($file));

                continue;
            }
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
        $this->mockInsurerQuote();
        $this->simulate();

        $payload = $this->contactPayload();
        $payload['client_email'] = ['x'];

        $this->post(route('credit-simulator.public.contact'), $payload)
            ->assertStatus(302)
            ->assertSessionHasErrors('client_email');

        $this->assertDatabaseCount('leads', 0);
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

        $this->simulate()->assertRedirect(route('credit-simulator.public.results'));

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
