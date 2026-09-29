<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use App\Services\Insurance\ProductLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-1154 — em /publico/simular/vida-pleno, capital 0 e capital 100 000 €
 * devolviam ambos «Capital Seguro 120 000,00 €» e o mesmo prémio: o
 * controlador subia o capital para 120 000 em silêncio antes de chamar a API,
 * e a página mostrava o valor ajustado como se fosse o pedido.
 *
 *  (b) o mínimo do produto (120 000 €, limite real da Real Vida — ver o
 *      docblock de ProductLimits::VIDA_PLENO_MIN_CAPITAL) é uma RECUSA
 *      VISÍVEL do nosso lado, antes da chamada: 422 com a mensagem no campo
 *      do capital, mais a dica no formulário. Nunca uma subida silenciosa;
 *  (a) quando, ainda assim, o capital devolvido difere do pedido, a resposta
 *      traz `capital_adjustment` e a página diz ao visitante;
 *  (c) o VH tem a mesma verificação sobre o capital do 1.º ano da projeção.
 */
class VidaPlenoCapitalMinimumTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const MIN = ProductLimits::VIDA_PLENO_MIN_CAPITAL;

    /**
     * O CHÃO DA SEGURADORA, transcrito de observação — não uma constante
     * nossa, e de propósito escrito aqui como número e não como
     * `ProductLimits::VIDA_PLENO_MIN_CAPITAL` (prender a nossa constante a ela
     * própria não prova nada).
     *
     * Proveniência:
     *  - André, 22/09/2026, quando a revisão perguntou se os 120 000 € eram
     *    inventados: «se testares a API acontece» — ou seja, é comportamento
     *    observável da Real Vida, que sobe sozinha o capital que vem abaixo
     *    deste valor;
     *  - o commit que o introduziu (183116bbb, 03/12/2025, André): «If capital
     *    < 120000, send 120000 to API (minimum required)»;
     *  - a sugestão que o próprio ecrã dá no erro `capital_invalid`:
     *    «experimente valores como 120.000€, 150.000€ ou 200.000€».
     *
     * SE A REAL VIDA MUDAR ESTE CHÃO, é aqui que se muda — e os dois testes
     * abaixo ficam vermelhos até a nossa constante ser reconciliada com ele.
     * É esse o ponto: descobrir por um teste vermelho, não por um cliente.
     */
    private const OBSERVED_INSURER_FLOOR = 120000;

    /** Capital que a seguradora falsa devolve na cotação seguinte (ver os quadrantes). */
    private int $quotedCapital = self::MIN;

    // ------------------------------------------------------------- (b)

    /**
     * O «bump» silencioso (100 000 → 120 000 sem o dizer) era o bug do
     * LF-1154. O limite em si é real: passa a ser uma recusa visível, antes
     * de se gastar um token da seguradora.
     */
    public function test_a_capital_below_the_minimum_is_refused_with_the_value_before_the_insurer_is_called(): void
    {
        $this->fakeRealVida();

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 100000]));

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'O capital mínimo deste produto é 120 000 €.')
            ->assertJsonPath('error_type', 'capital_invalid');
        $this->assertArrayHasKey('capital', $response->json('errors'), 'O erro tem de apontar ao campo para sair debaixo dele.');
        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());
    }

    public function test_a_missing_or_non_numeric_capital_is_rejected_too(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => '']))
            ->assertStatus(422)->assertJsonPath('error', 'Introduza o capital seguro');
        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 'muito']))
            ->assertStatus(422)->assertJsonPath('error', 'Introduza o capital seguro');
        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 0]))
            ->assertStatus(422)->assertJsonPath('error', 'O capital mínimo deste produto é 120 000 €.');

        $this->assertRealVidaNotCalled();
    }

    public function test_the_minimum_itself_is_accepted_and_sent_unchanged(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => self::MIN]), 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => self::MIN]))
            ->assertOk()->assertJsonPath('capital_adjustment', null);

        $this->assertSame(self::MIN, $this->sentTo('sims/fulllife')['capital']);
    }

    public function test_the_requested_capital_is_what_reaches_the_insurer(): void
    {
        // Antes: qualquer capital < 120 000 chegava à API como 120 000.
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 150000]))->assertOk();

        $this->assertSame(150000, $this->sentTo('sims/fulllife')['capital']);
    }

    /** Se a seguradora é que recusa o capital, isso continua a ser um 422 pt-PT. */
    public function test_an_insurer_refusal_of_the_capital_is_a_422_in_portuguese(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response(['capital' => [913]], 400)]);

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 130000]));

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_type', 'capital_invalid');
        $this->assertStringContainsString('Capital', $response->json('error'));
        $this->assertStringNotContainsString('API call failed', $response->getContent());
        $this->assertSame(0, Simulation::count());
    }

    /**
     * O mínimo de CAPITAL é do simulador PÚBLICO (ao contrário dos limites de
     * idade, que valem nos dois). Um GC pode precisar de outro valor —
     * cota-se, a seguradora ajusta se quiser, e o ajuste é dito.
     */
    public function test_the_internal_simulator_quotes_whatever_capital_the_staff_enters(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => self::MIN]), 200)]);
        $staff = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($staff)->postJson(route('simulate-vp'), $this->vpPayload(['capital' => 50000]))
            ->assertOk()
            ->assertJsonPath('capital_adjustment.requested', 50000)
            ->assertJsonPath('capital_adjustment.applied', self::MIN)
            // A SUBIDA até ao mínimo — o único caso em que a frase é verdade,
            // e que só o simulador do staff consegue produzir (MED-1).
            ->assertJsonPath('capital_adjustment.message', 'A Real Vida ajustou o capital para o mínimo do produto: 120 000 €.');

        $this->assertSame(50000, $this->sentTo('sims/fulllife')['capital']);
    }

    /**
     * O QUE A SEGURADORA FAZ com um capital abaixo do chão dela — a
     * observação que justifica o número, encenada com uma resposta FALSA da
     * Real Vida (a API real não se martela a partir daqui).
     *
     * Lê-se assim: pedimos 100 000, mandamos 100 000 (nunca mais uma subida
     * silenciosa nossa), a seguradora responde com o capital dela, e o
     * visitante/consultor É INFORMADO de que o capital mudou — com os dois
     * valores. O caminho é o simulador interno porque o público recusa antes
     * de chamar; é justamente por o interno não ter esse portão que dá para
     * ver a seguradora a ajustar.
     */
    public function test_the_insurer_raises_a_capital_below_its_floor_and_we_say_so(): void
    {
        // A resposta é a da seguradora, com o chão DELA — não a nossa constante.
        $this->fakeRealVida([
            self::VP_QUOTE => Http::response($this->vpQuote(['capital' => self::OBSERVED_INSURER_FLOOR]), 200),
        ]);
        $staff = User::factory()->create(['can_access_insurance' => true]);

        $response = $this->actingAs($staff)
            ->postJson(route('simulate-vp'), $this->vpPayload(['capital' => 100000]));

        $response->assertOk()
            ->assertJsonPath('capital_adjustment.requested', 100000)
            ->assertJsonPath('capital_adjustment.applied', self::OBSERVED_INSURER_FLOOR);
        $this->assertStringContainsString(
            '120 000 €',
            $response->json('capital_adjustment.message'),
            'O aviso tem de dizer o capital que ficou, senão o ajuste é tão silencioso como o bump que o LF-1154 removeu.'
        );

        // O pedido chega à seguradora TAL E QUAL: o ajuste é dela, não nosso.
        $this->assertSame(100000, $this->sentTo('sims/fulllife')['capital']);
    }

    /**
     * O PIN do número: a fronteira que o simulador público aplica é
     * exactamente o chão observado da seguradora, medido pelo comportamento
     * do endpoint — um euro abaixo é recusado, o valor exacto é aceite e
     * segue intacto.
     *
     * As duas metades são precisas: só a recusa passaria com uma validação
     * que recusasse tudo. Se alguém mexer em
     * ProductLimits::VIDA_PLENO_MIN_CAPITAL sem mexer em
     * self::OBSERVED_INSURER_FLOOR (ou ao contrário), uma das metades fica
     * vermelha.
     */
    public function test_our_public_floor_is_the_insurers_observed_floor(): void
    {
        $this->fakeRealVida([
            self::VP_QUOTE => Http::response($this->vpQuote(['capital' => self::OBSERVED_INSURER_FLOOR]), 200),
        ]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => self::OBSERVED_INSURER_FLOOR - 1]))
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'capital_invalid');
        $this->assertRealVidaNotCalled();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => self::OBSERVED_INSURER_FLOOR]))
            ->assertOk()
            ->assertJsonPath('capital_adjustment', null);
        $this->assertSame(self::OBSERVED_INSURER_FLOOR, $this->sentTo('sims/fulllife')['capital']);
    }

    // ------------------------------------------------------------- (a)

    public function test_an_insurer_adjustment_is_reported_with_the_requested_and_applied_capital(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => 150000]), 200)]);

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 125000]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('capital_adjustment.requested', 125000)
            ->assertJsonPath('capital_adjustment.applied', 150000)
            ->assertJsonPath('capital_adjustment.message', 'A Real Vida ajustou o capital seguro de 125 000 € para 150 000 €.');

        // O que fica guardado é o que o visitante pediu; a resposta da API guarda o aplicado.
        $simulation = Simulation::sole();
        $this->assertSame(125000, (int) $simulation->capital);
        $this->assertSame(150000, (int) $simulation->api_response['capital']);
    }

    /**
     * MED-1 (revisão #337): 130 000 → 120 000 é uma DESCIDA. Dizer «ajustou
     * para o mínimo do produto» seria falso — o capital não subiu até ao
     * mínimo, foi baixado até ele. A frase honesta é «de X para Y». (E, desde
     * que o simulador público recusa tudo abaixo do mínimo antes de chamar, a
     * descida é a única forma de um visitante ver um ajuste em 120 000.)
     */
    public function test_a_capital_lowered_to_the_minimum_is_not_called_a_raise_to_the_minimum(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => self::MIN]), 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 130000]))
            ->assertOk()
            ->assertJsonPath('capital_adjustment.message', 'A Real Vida ajustou o capital seguro de 130 000 € para 120 000 €.');
    }

    /** Quadrante «desceu, e não para o mínimo»: também é a frase genérica. */
    public function test_a_capital_lowered_to_a_value_other_than_the_minimum_is_a_plain_adjustment(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => 150000]), 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 200000]))
            ->assertOk()
            ->assertJsonPath('capital_adjustment.message', 'A Real Vida ajustou o capital seguro de 200 000 € para 150 000 €.');
    }

    /**
     * Os quatro quadrantes de uma vez (MED-1): só «subiu ATÉ ao mínimo» pode
     * dizer «mínimo do produto»; subidas para outro valor e QUALQUER descida
     * dizem «de X para Y».
     */
    public function test_only_a_raise_up_to_the_minimum_is_called_the_product_minimum(): void
    {
        $minimum = 'A Real Vida ajustou o capital para o mínimo do produto: 120 000 €.';
        $generic = fn (string $from, string $to) => "A Real Vida ajustou o capital seguro de {$from} para {$to}.";

        $cases = [
            // [pedido, aplicado, mensagem esperada]
            'sobe até ao mínimo'      => [50000, self::MIN, $minimum],
            'sobe para outro valor'   => [130000, 150000, $generic('130 000 €', '150 000 €')],
            'desce até ao mínimo'     => [200000, self::MIN, $generic('200 000 €', '120 000 €')],
            'desce para outro valor'  => [200000, 150000, $generic('200 000 €', '150 000 €')],
        ];

        $staff = User::factory()->create(['can_access_insurance' => true]);

        // Um único registo de fake, com o capital devolvido a mudar por
        // iteração: Http::fake() ACUMULA stubs e o primeiro a casar é que
        // conta, por isso registá-lo dentro do ciclo devolveria sempre a
        // resposta do primeiro caso.
        $this->fakeRealVida([
            self::VP_QUOTE => fn () => Http::response($this->vpQuote(['capital' => $this->quotedCapital]), 200),
        ]);

        foreach ($cases as $name => [$requested, $applied, $expected]) {
            $this->quotedCapital = $applied;

            // Pelo simulador do staff: é o único que aceita um capital abaixo
            // do mínimo, e portanto o único onde a subida até ao mínimo existe.
            $this->actingAs($staff)
                ->postJson(route('simulate-vp'), $this->vpPayload(['capital' => $requested]))
                ->assertOk()
                ->assertJsonPath('capital_adjustment.message', $expected, "quadrante: {$name}");
        }
    }

    public function test_no_notice_when_the_insurer_keeps_the_requested_capital(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote(['capital' => 150000]), 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 150000]))
            ->assertOk()->assertJsonPath('capital_adjustment', null);
    }

    public function test_no_notice_when_the_insurer_does_not_echo_a_capital(): void
    {
        $quote = $this->vpQuote();
        unset($quote['capital']);
        $this->fakeRealVida([self::VP_QUOTE => Http::response($quote, 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['capital' => 150000]))
            ->assertOk()->assertJsonPath('capital_adjustment', null);
    }

    // ------------------------------------------------------------- (c) VH

    public function test_vida_habitacao_reports_a_first_year_capital_above_the_requested_one(): void
    {
        $this->fakeRealVida([self::VH_QUOTE => Http::response(
            $this->vhSoap(true, '', [[1, 50000, 100.0], [2, 48000, 98.0]]),
            200,
            ['Content-Type' => 'text/xml']
        )]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload(['capitalEmDivida' => 30000]))
            ->assertOk()
            ->assertJsonPath('capital_adjustment.requested', 30000)
            ->assertJsonPath('capital_adjustment.applied', 50000)
            ->assertJsonPath('capital_adjustment.message', 'A Real Vida ajustou o capital seguro de 30 000 € para 50 000 €.');
    }

    public function test_vida_habitacao_amortisation_is_not_an_adjustment(): void
    {
        // Com «capital atualizado» a projeção desce ano a ano; só uma SUBIDA
        // no 1.º ano é um ajuste da seguradora.
        $this->fakeRealVida([self::VH_QUOTE => Http::response(
            $this->vhSoap(true, '', [[1, 148500.25, 100.0], [2, 145000, 98.0]]),
            200,
            ['Content-Type' => 'text/xml']
        )]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload(['capitalEmDivida' => 150000]))
            ->assertOk()->assertJsonPath('capital_adjustment', null);
    }

    public function test_vida_habitacao_without_a_projection_has_no_notice(): void
    {
        $this->fakeRealVida([self::VH_QUOTE => Http::response($this->vhSoap(), 200, ['Content-Type' => 'text/xml'])]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())
            ->assertOk()->assertJsonPath('capital_adjustment', null);
    }

    // ------------------------------------------------------------- página

    public function test_the_public_page_tells_the_form_the_minimum_capital_and_the_age_limits(): void
    {
        $this->get(route('simulate.vp.public'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('minCapital', self::MIN)
                ->where('ageLimits.min', ProductLimits::VIDA_PLENO_MIN_AGE)
                ->where('ageLimits.max', ProductLimits::VIDA_PLENO_MAX_AGE));

        $this->get(route('simulate.personal-accidents.public'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ageLimits.min', ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE)
                ->where('ageLimits.max', ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE));
    }

    /**
     * Os formulários do staff dizem a IDADE (o limite é o mesmo para toda a
     * gente e quem cota tem de o ler antes de submeter), mas NÃO a dica do
     * capital mínimo: esse portão é só do público — no interno quem ajusta o
     * capital é a seguradora, e o que se mostra é o ajuste dela.
     */
    public function test_the_staff_pages_show_the_age_limits_but_not_the_capital_minimum(): void
    {
        $staff = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($staff)->get(route('simulate.vp'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->missing('minCapital')
                ->where('ageLimits.min', ProductLimits::VIDA_PLENO_MIN_AGE)
                ->where('ageLimits.max', ProductLimits::VIDA_PLENO_MAX_AGE));

        $this->actingAs($staff)->get(route('simulate.personal-accidents'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ageLimits.min', ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE)
                ->where('ageLimits.max', ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE));
    }
}
