<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditSimulatorController;
use App\Models\CreditSimulatorSetting;
use App\Models\Lead;
use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100235 — as três regras que tornam a simulação realista, exercidas pelos
 * ENDPOINTS (e não só pelo motor).
 *
 * O trabalho original (branch `task14`) trouxe 12 testes unitários do serviço,
 * mas nenhum que atravessasse a validação: e é lá que vive metade da regra —
 * o prazo é RECUSADO pelo controlador, o rendimento só é aceite no simulador
 * INTERNO, e os limites que o frontend usa para explicar saem do payload.
 *
 * O caso que o cliente relatou está aqui com os números dele:
 * «eu que tenho 50 anos não posso fazer um crédito com a vigência do contrato
 * de mais 40 anos porque isso terminaria aos 90 anos» — 50 anos → máximo 25.
 */
class CreditSimulatorRealisticRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // O simulador público sai desligado de origem (opção A, 01/09); estes
        // testes exercem as regras, não o interruptor.
        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true]);

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->andReturn(['monthly' => 23.45, 'annual' => 281.40, 'raw' => []]);
        });
    }

    private function internalUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    /** Uma data de nascimento de quem faz hoje exatamente `$years` anos. */
    private function bornYearsAgo(int $years): string
    {
        return now()->subYears($years)->format('Y-m-d');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 25,
            'birth_date_1' => $this->bornYearsAgo(50),
            'birth_date_2' => null,
        ], $overrides);
    }

    private function internalSimulate(User $user, array $overrides = [])
    {
        return $this->actingAs($user)
            ->postJson(route('credit-simulator.internal.simulate'), $this->payload($overrides));
    }

    // ------------------------------------------------- 1. idade limite (75)

    public function test_the_client_example_a_fifty_year_old_cannot_have_forty_years(): void
    {
        // O caso do feedback, tal como ele o escreveu: 50 anos + 40 de prazo
        // terminaria aos 90. O simulador recusa e DIZ qual é o máximo.
        $response = $this->internalSimulate($this->internalUser(), ['term_years' => 40]);

        $response->assertStatus(422)->assertJsonValidationErrors('term_years');
        $message = $response->json('errors.term_years.0');
        $this->assertStringContainsString('25', $message, 'a mensagem tem de dar o máximo (25), não só recusar');
        $this->assertStringContainsString('75', $message, 'e tem de dizer porquê: pago aos 75');
    }

    public function test_twenty_five_years_is_exactly_the_cap_for_a_fifty_year_old(): void
    {
        $user = $this->internalUser();

        // 25 passa (75 − 50); 26 já não. O limite é inclusivo.
        $this->internalSimulate($user, ['term_years' => 25])->assertOk();
        $this->internalSimulate($user, ['term_years' => 26])
            ->assertStatus(422)->assertJsonValidationErrors('term_years');
    }

    public function test_the_public_simulator_enforces_the_same_age_cap(): void
    {
        // A regra não é uma cortesia do simulador interno: a página pública
        // produzia exatamente as mesmas simulações impossíveis.
        $this->post(route('credit-simulator.public.store'), $this->payload(['term_years' => 40]))
            ->assertSessionHasErrors('term_years');

        $this->post(route('credit-simulator.public.store'), $this->payload(['term_years' => 25]))
            ->assertRedirect(route('credit-simulator.public.results'))
            ->assertSessionHasNoErrors();
    }

    // ------------------------------------------------- LF-1726 teto de 40 anos

    public function test_the_client_case_twenty_five_years_old_cannot_have_forty_five_years(): void
    {
        // Validação de 10/11: o público aceitou 45 anos a um cliente de 25
        // (25 + 45 = 70 passa a regra dos 75; o teto era o do segurador, 57).
        $this->post(route('credit-simulator.public.store'), $this->payload([
            'birth_date_1' => $this->bornYearsAgo(25),
            'term_years' => 45,
        ]))->assertSessionHasErrors(['term_years' => 'O prazo máximo do crédito à habitação é de 40 anos.']);

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'birth_date_1' => $this->bornYearsAgo(25),
            'term_years' => 40,
        ]))->assertRedirect(route('credit-simulator.public.results'))->assertSessionHasNoErrors();
    }

    public function test_the_internal_simulator_has_the_same_forty_year_cap_and_blames_the_ceiling_not_the_age(): void
    {
        $user = $this->internalUser();

        $response = $this->internalSimulate($user, ['birth_date_1' => $this->bornYearsAgo(25), 'term_years' => 41]);
        $response->assertStatus(422)->assertJsonValidationErrors('term_years');
        $this->assertSame(['O prazo máximo do crédito à habitação é de 40 anos.'], $response->json('errors.term_years'));

        $this->internalSimulate($user, ['birth_date_1' => $this->bornYearsAgo(25), 'term_years' => 40])->assertOk();
        // A regra da idade continua: 50 anos, 26 de prazo, culpa a idade.
        $this->assertStringContainsString('Com a idade indicada',
            $this->internalSimulate($user, ['term_years' => 26])->json('errors.term_years.0'));
    }

    public function test_the_ceiling_is_configurable_but_never_above_the_insurer(): void
    {
        config(['credit_simulator.max_term_years' => 35]);
        $this->assertSame(35, CreditSimulatorService::maxTermYears());
        config(['credit_simulator.max_term_years' => 99]);
        $this->assertSame(RealVidaHabitacaoSimulator::MAX_TERM_YEARS, CreditSimulatorService::maxTermYears());
        config(['credit_simulator.max_term_years' => 0]);
        $this->assertSame(40, CreditSimulatorService::maxTermYears(), 'valor ilegível no ambiente');
    }

    public function test_one_message_names_the_limit_that_binds(): void
    {
        // 50 anos + 45: manda a idade (25), não o teto — como o formulário diz.
        $response = $this->internalSimulate($this->internalUser(), ['term_years' => 45]);
        $response->assertStatus(422);
        $errors = $response->json('errors.term_years');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('o prazo máximo é de 25 anos', $errors[0]);
    }

    public function test_two_holders_are_capped_by_the_oldest(): void
    {
        $user = $this->internalUser();

        // 35 e 55 → manda o de 55: máximo 20, e os 25 que o mais novo permitia
        // deixam de passar.
        $both = ['birth_date_1' => $this->bornYearsAgo(35), 'birth_date_2' => $this->bornYearsAgo(55)];

        $this->internalSimulate($user, $both + ['term_years' => 20])->assertOk();
        $this->internalSimulate($user, $both + ['term_years' => 25])
            ->assertStatus(422)->assertJsonValidationErrors('term_years');
    }

    public function test_a_second_holder_without_a_date_does_not_lift_the_cap(): void
    {
        $user = $this->internalUser();

        // Dois titulares, só um com data: quem tem data continua a mandar — a
        // data em falta não pode ser lida como "não há limite".
        $this->internalSimulate($user, [
            'birth_date_1' => $this->bornYearsAgo(60),
            'birth_date_2' => null,
            'term_years' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors('term_years');

        $this->internalSimulate($user, [
            'birth_date_1' => $this->bornYearsAgo(60),
            'birth_date_2' => null,
            'term_years' => 15,
        ])->assertOk();
    }

    public function test_a_borrower_past_the_age_limit_is_told_it_is_impossible(): void
    {
        // Com 80 anos não há prazo nenhum que sirva: "o prazo máximo é de 0
        // anos" mandaria a pessoa procurar um número que não existe.
        $response = $this->internalSimulate($this->internalUser(), [
            'birth_date_1' => $this->bornYearsAgo(80),
            'term_years' => 10,
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('term_years');
        $this->assertStringContainsString('não é possível simular', $response->json('errors.term_years.0'));
    }

    public function test_a_borrower_just_below_the_floor_is_told_it_is_impossible_too(): void
    {
        // 72 anos deixa 3 anos de prazo, abaixo do piso do crédito à habitação
        // (5). "Entre 5 e 3 anos" não é uma instrução.
        $response = $this->internalSimulate($this->internalUser(), [
            'birth_date_1' => $this->bornYearsAgo(72),
            'term_years' => 5,
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('term_years');
        $this->assertStringContainsString('não é possível simular', $response->json('errors.term_years.0'));
    }

    public function test_the_birth_date_stays_required_so_the_age_rule_cannot_be_skipped(): void
    {
        // A regra do prazo IGNORA uma data ausente ou ilegível. Isso só é o
        // lado seguro porque a data é obrigatória e validada: sem esta garantia,
        // apagar a data passaria a ser a maneira de obter o prazo máximo (40).
        $user = $this->internalUser();

        foreach ([null, '', 'não-é-uma-data'] as $bad) {
            $this->internalSimulate($user, ['birth_date_1' => $bad, 'term_years' => 40])
                ->assertStatus(422)
                ->assertJsonValidationErrors('birth_date_1');
        }

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'birth_date_1' => null,
            'term_years' => 40,
        ]))->assertSessionHasErrors('birth_date_1');
    }

    public function test_the_pages_receive_the_age_limit_so_they_can_explain_it(): void
    {
        // O frontend calcula o mesmo prazo máximo para o poder EXPLICAR antes
        // de submeter; os limites têm de vir do servidor, não de constantes
        // copiadas para o JavaScript.
        $assert = function (AssertableInertia $page) {
            $page->where('limits.maxAgeAtPayoff', 75)
                ->where('limits.maxEffortRatePct', 45)
                ->where('limits.maxTermYears', 40)
                ->has('limits.financingTypes', 3);
        };

        $this->get(route('credit-simulator.public'))
            ->assertInertia(fn (AssertableInertia $page) => $assert($page->component('Public/SimularCredito')));

        $this->actingAs($this->internalUser())
            ->get(route('credit-simulator.internal'))
            ->assertInertia(fn (AssertableInertia $page) => $assert($page->component('Simulate/CreditSimulator')));
    }

    // --------------------------------------------- 2. taxa de esforço (45%)

    public function test_the_internal_simulator_returns_the_effort_rate_and_flags_it(): void
    {
        // Rendimento curto para o capital → esforço bem acima dos 45%, mas a
        // simulação CORRE (decisão LF: assinala, não bloqueia).
        $response = $this->internalSimulate($this->internalUser(), [
            'loan_amount' => 180000,
            'term_years' => 25,
            'income_1' => 900,
            'income_2' => null,
        ])->assertOk();

        $scenario = $response->json('scenarios.0');
        $this->assertNotNull($scenario['taxa_esforco']);
        $this->assertTrue($scenario['taxa_esforco_excede']);
        $this->assertEquals(45, $scenario['taxa_esforco_limite']);
    }

    public function test_the_two_incomes_are_added(): void
    {
        $user = $this->internalUser();

        $one = $this->internalSimulate($user, ['income_1' => 1500, 'income_2' => null])->assertOk();
        $two = $this->internalSimulate($user, ['income_1' => 1500, 'income_2' => 1500])->assertOk();

        // O mesmo crédito com o dobro do rendimento: metade do esforço.
        $this->assertEqualsWithDelta(
            $one->json('scenarios.0.taxa_esforco') / 2,
            $two->json('scenarios.0.taxa_esforco'),
            0.1
        );
    }

    public function test_the_public_simulator_never_takes_income(): void
    {
        // RGPD (decisão LF): rendimento é do simulador interno. Mesmo POSTado à
        // força, a página pública não o aceita nem o guarda em sessão, e os
        // cenários saem sem taxa de esforço.
        $this->post(route('credit-simulator.public.store'), $this->payload([
            'income_1' => 900,
            'income_2' => 900,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $inputs = session('credit_simulator_public')['inputs'] ?? [];
        $this->assertArrayHasKey('income_1', $inputs);
        $this->assertNull($inputs['income_1'], 'o rendimento POSTado não pode entrar na sessão pública');
        $this->assertNull($inputs['income_2']);

        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->where('scenarios.0.taxa_esforco', null)
                ->where('scenarios.0.taxa_esforco_excede', false));
    }

    // ------------------------------------------ 3. tipo de financiamento

    public function test_a_transfer_drops_the_purchase_taxes_through_the_endpoint(): void
    {
        $user = $this->internalUser();

        $taxOf = fn ($r) => (float) str_replace(
            ['.', ','], ['', '.'],
            $r->json('scenarios.0.banks.0.impostos_escritura')
        );

        $acquisition = $this->internalSimulate($user, ['financing_type' => 'aquisicao'])->assertOk();
        $transfer = $this->internalSimulate($user, ['financing_type' => 'transferencia'])->assertOk();
        $measure = $this->internalSimulate($user, ['financing_type' => 'medida_100'])->assertOk();

        $this->assertGreaterThan($taxOf($transfer), $taxOf($acquisition));
        $this->assertSame($taxOf($transfer), $taxOf($measure));
        // O Selo do CRÉDITO continua a ser devido nos três.
        $this->assertGreaterThan(0, $taxOf($transfer));
    }

    public function test_an_unknown_financing_type_is_refused(): void
    {
        $this->internalSimulate($this->internalUser(), ['financing_type' => 'oferta'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('financing_type');
    }

    public function test_the_financing_type_defaults_to_acquisition(): void
    {
        // Um pedido antigo (sem o campo) continua a ser uma aquisição — é o que
        // o simulador sempre calculou.
        $user = $this->internalUser();

        $without = $this->internalSimulate($user)->assertOk();
        $with = $this->internalSimulate($user, ['financing_type' => CreditSimulatorService::FINANCING_ACQUISITION])
            ->assertOk();

        $this->assertSame(
            $without->json('scenarios.0.banks.0.impostos_escritura'),
            $with->json('scenarios.0.banks.0.impostos_escritura')
        );
    }

    public function test_simulating_internally_still_creates_no_lead(): void
    {
        $this->internalSimulate($this->internalUser(), ['income_1' => 2000])->assertOk();

        $this->assertSame(0, Lead::count());
    }

    // ------------------------------------------------------------------------
    // Os achados da revisão adversarial do #348. Cada um destes testes nasceu de
    // uma reprodução da revisão, não de uma leitura do código.
    // ------------------------------------------------------------------------

    /**
     * F1 — o rendimento POSTado à força chegava à SESSÃO pelo caminho do 422.
     *
     * A afirmação anterior («mesmo que alguém o envie à força o servidor não o
     * aceita») era verdadeira para o `$validated`, para os cenários e para a
     * base de dados. Não era para o flash de old input: quando a validação
     * falha, o Laravel devolve TODO o input à sessão para o formulário se
     * repintar, e `session[_old_input][income_1]` ficava com o número. A falha
     * de validação é exatamente o caminho que ninguém inspeciona.
     *
     * O teste procura pelo VALOR, não pelo nome do campo, e varre a sessão
     * inteira: uma guarda por lista de nomes só apanha os nomes de que alguém
     * se lembrou — foi um varrimento pelo valor que fechou a fuga do payload no
     * #340 depois de duas tentativas falhadas com listas de nomes.
     */
    public function test_a_forced_income_never_reaches_the_session_on_the_422_path(): void
    {
        $needle = '913377.41';

        // 40 anos de prazo com 50 de idade: o 422 garantido.
        $this->post(route('credit-simulator.public.store'), $this->payload([
            'term_years' => 40,
            'income_1' => $needle,
            'income_2' => $needle,
        ]))->assertSessionHasErrors('term_years');

        $this->assertValueAbsentFrom(session()->all(), $needle, 'sessão (caminho do 422)');

        // E o caminho VÁLIDO continua limpo, que é o que a revisão já tinha
        // confirmado — este teste guarda os dois, para quem mexer aqui não
        // fechar um e reabrir o outro.
        $this->post(route('credit-simulator.public.store'), $this->payload([
            'income_1' => $needle,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $this->assertValueAbsentFrom(session()->all(), $needle, 'sessão (caminho válido)');
    }

    /**
     * A MESMA fuga, do lado INTERNO: ali o rendimento é um campo legítimo, e é
     * por isso que o flash de old input o devolvia à sessão. O formulário fala
     * por axios (JSON, sem redirect), mas a rota aceita um POST normal — e
     * nesse caminho o 422 é um redirect com todo o input.
     *
     * Esta é a asserção que a guarda geral (`dontFlash` em bootstrap/app.php)
     * tem de matar; o `forgetIncome` do endpoint público não corre aqui.
     */
    public function test_the_internal_form_post_does_not_flash_income_to_the_session(): void
    {
        $needle = '913377.41';

        $this->actingAs($this->internalUser())
            ->post(route('credit-simulator.internal.simulate'), $this->payload([
                'term_years' => 40,
                'income_1' => $needle,
            ]))
            ->assertSessionHasErrors('term_years');

        $this->assertValueAbsentFrom(session()->all(), $needle, 'sessão (simulador interno)');
    }

    /**
     * E a guarda do endpoint PÚBLICO, que apaga os campos do pedido inteiro
     * antes de qualquer coisa os ver, tem de ser observável por si — senão é
     * uma guarda que se pode apagar sem nada ficar vermelho (foi essa a lição
     * do F3 desta mesma revisão).
     *
     * O que a torna observável é o aviso: o formulário público não TEM campos
     * de rendimento, por isso um `income_1` que chegue ali é uma sonda ou um
     * erro nosso, e a equipa quer saber. No registo vão os NOMES dos campos e
     * nunca o valor.
     */
    public function test_income_posted_to_the_public_endpoint_is_stripped_and_reported(): void
    {
        Log::shouldReceive('info')->andReturnNull();
        Log::shouldReceive('error')->andReturnNull();
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return str_contains($message, 'campos de rendimento recebidos e descartados')
                    && $context['campos'] === ['income_1', 'income_2']
                    && ! str_contains(json_encode($context), '913377.41');
            });

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'income_1' => '913377.41',
            'income_2' => '913377.41',
        ]))->assertRedirect(route('credit-simulator.public.results'));
    }

    /**
     * E o outro meio da promessa do nome: que o rendimento foi mesmo APAGADO.
     *
     * O teste acima afirma o «reported» — o aviso. Só ele deixava apagar as três
     * chamadas a `remove()` (mantendo a deteção de pé) sem nada ficar vermelho:
     * o `dontFlash` cobre a sessão, por isso nenhum outro teste dava por isso. É
     * a lição do F3 outra vez — uma guarda cuja mutação sobrevive é uma guarda
     * que ninguém dá por removida. Aqui afirma-se o «stripped», diretamente e
     * sobre as três fontes de input que `$request->input()` junta.
     */
    public function test_forgetting_income_really_removes_it_from_every_input_source(): void
    {
        $needle = '913377.41';

        // Query string E corpo, no mesmo pedido: limpar só uma das duas deixava
        // a outra passar, e é `$request->input()` (que as junta) que o flash lê.
        $form = Request::create(
            '/simular-credito?income_1='.$needle.'&loan_amount=180000',
            'POST',
            ['income_2' => $needle, 'term_years' => '25']
        );

        $this->assertSame($needle, $form->input('income_1'), 'pré-condição: o valor está no pedido');
        $this->assertSame($needle, $form->input('income_2'));

        $removed = CreditSimulatorController::forgetIncome($form);

        $this->assertSame(['income_1', 'income_2'], $removed);
        $this->assertNull($form->input('income_1'), 'o rendimento da query string tem de sair');
        $this->assertNull($form->input('income_2'), 'o rendimento do corpo tem de sair');
        $this->assertValueAbsentFrom($form->all(), $needle, 'o pedido depois de forgetIncome()');

        // E o que é legítimo fica: isto não pode ser uma limpeza cega.
        $this->assertSame('180000', $form->input('loan_amount'));
        $this->assertSame('25', $form->input('term_years'));

        // A terceira fonte: um pedido JSON, onde o input vive no `json()` e não
        // no `request`.
        $json = Request::create(
            '/simular-credito',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['income_1' => $needle, 'loan_amount' => 180000])
        );

        $this->assertSame($needle, $json->input('income_1'), 'pré-condição (JSON)');

        $this->assertSame(['income_1'], CreditSimulatorController::forgetIncome($json));
        $this->assertNull($json->input('income_1'), 'o rendimento do corpo JSON tem de sair');
        $this->assertValueAbsentFrom($json->all(), $needle, 'o pedido JSON depois de forgetIncome()');
        $this->assertSame(180000, $json->input('loan_amount'));
    }

    /** Sem rendimento no pedido (o caso normal) não há aviso nenhum. */
    public function test_a_normal_public_submission_reports_nothing(): void
    {
        Log::shouldReceive('info')->andReturnNull();
        Log::shouldReceive('error')->andReturnNull();
        Log::shouldReceive('warning')->never();

        $this->post(route('credit-simulator.public.store'), $this->payload())
            ->assertRedirect(route('credit-simulator.public.results'));
    }

    /** O mesmo, com outro campo a falhar: o 422 não tem de vir da idade. */
    public function test_a_forced_income_never_reaches_the_session_when_other_fields_fail(): void
    {
        $needle = '913377.41';

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'loan_amount' => 10,   // abaixo do piso do crédito à habitação
            'income_1' => $needle,
        ]))->assertSessionHasErrors('loan_amount');

        $this->assertValueAbsentFrom(session()->all(), $needle, 'sessão');
    }

    /**
     * F2 — tirar o rendimento do `$prefill` não o tirava do URL.
     *
     * O Inertia serializa o URL COMPLETO no `data-page`, por isso um
     * `?income_1=1500` continuava no histórico do browser, no Referer e nos
     * registos — e passava a estar TAMBÉM no HTML servido. Agora o pedido é
     * redirecionado para o mesmo endereço sem os campos de rendimento, e o
     * resto da query string (pré-preenchimento legítimo) sobrevive.
     */
    public function test_income_in_the_query_string_is_redirected_out_of_the_url(): void
    {
        $user = $this->internalUser();

        $response = $this->actingAs($user)->get(
            route('credit-simulator.internal').'?loan_amount=180000&income_1=913377.41&financing_type=transferencia'
        );

        $response->assertRedirect();
        $target = $response->headers->get('Location');
        $this->assertStringNotContainsString('income_1', $target);
        $this->assertStringNotContainsString('913377.41', $target);
        $this->assertStringContainsString('loan_amount=180000', $target);
        $this->assertStringContainsString('financing_type=transferencia', $target);

        // E o HTML que o browser acaba por receber não tem lá o número.
        $page = $this->actingAs($user)->get($target);
        $page->assertOk();
        $this->assertStringNotContainsString('913377.41', $page->getContent());
    }

    public function test_the_public_page_also_refuses_to_carry_income_in_the_url(): void
    {
        $response = $this->get(route('credit-simulator.public').'?income_1=913377.41');

        $response->assertRedirect();
        $this->assertStringNotContainsString('913377.41', $response->headers->get('Location'));
    }

    /** Sem rendimento na query string não há redirect nenhum (o caso normal). */
    public function test_a_normal_prefill_link_is_not_redirected(): void
    {
        $this->actingAs($this->internalUser())
            ->get(route('credit-simulator.internal').'?loan_amount=180000')
            ->assertOk();
    }

    /**
     * F4 — o tipo de financiamento não ficava gravado na lead pública.
     *
     * O cliente escolhe «Medida 100%», vê impostos de escritura mais baixos,
     * pede para ser contactado — e a Gestora que refaz a simulação a partir do
     * cartão da lead obtém os números de «Aquisição». Dois conjuntos de valores
     * para o mesmo cliente, sem nada a dizer porquê.
     */
    public function test_the_public_lead_records_the_financing_type_the_client_chose(): void
    {
        $this->simulatePublicly(['financing_type' => CreditSimulatorService::FINANCING_MEASURE_100]);
        $this->requestPublicContact();

        $simulation = Lead::firstOrFail()->creditSimulation;

        $this->assertSame(
            CreditSimulatorService::FINANCING_MEASURE_100,
            $simulation->financing_type,
            'a escolha do cliente tem de sobreviver até ao cartão da lead'
        );
        // E chega ao ecrã: é o `toPayload()` que o Centro de Leads serializa
        // (LeadController::transformLead → `credit_simulation` em Leads/Show).
        $payload = $simulation->toPayload();
        $this->assertSame(CreditSimulatorService::FINANCING_MEASURE_100, $payload['financing_type']);
        $this->assertSame('Medida 100%', $payload['financing_type_label']);
    }

    /**
     * E a verificação que o F4 pede a seguir: mais NADA do que o cliente
     * escolheu está a cair pelo caminho.
     *
     * A comparação é entre o que o controlador aceita como inputs da simulação
     * e o que a linha guardada sabe — não entre duas listas escritas à mão. Um
     * campo novo no formulário que ninguém grave parte este teste.
     */
    public function test_nothing_the_client_chose_is_dropped_from_the_stored_simulation(): void
    {
        $chosen = [
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 25,
            'financing_type' => CreditSimulatorService::FINANCING_TRANSFER,
            'birth_date_1' => $this->bornYearsAgo(40),
            'birth_date_2' => $this->bornYearsAgo(38),
        ];

        $this->simulatePublicly($chosen);
        $this->requestPublicContact();

        $stored = Lead::firstOrFail()->creditSimulation;
        $inputs = session('credit_simulator_public')['inputs'] ?? [];
        $this->assertNotSame([], $inputs);

        // O rendimento é a ÚNICA exceção deliberada: no público não existe (e
        // os dois testes acima garantem que nem forçado lá chega).
        $expected = array_diff(array_keys($inputs), ['income_1', 'income_2']);

        foreach ($expected as $key) {
            $this->assertNotNull(
                $stored->getAttribute($key),
                "a simulação guardada perdeu «{$key}» — o cliente escolheu-o e a Gestora não o vê"
            );
        }

        $this->assertSame(CreditSimulatorService::FINANCING_TRANSFER, $stored->financing_type);
        $this->assertSame(25, $stored->term_years);

        // E uma simulação ANTERIOR a esta coluna não se lê como uma escolha:
        // fica dito que a aquisição é uma suposição, não o que o cliente disse.
        $stored->financing_type = null;
        $this->assertSame('Aquisição (não registado)', $stored->financingTypeLabel());
    }

    /**
     * F5 — a página de resultados pública não dizia o que tinha sido simulado.
     * O tipo de financiamento muda os impostos que estão ali em baixo.
     */
    public function test_the_public_results_page_says_which_financing_type_was_simulated(): void
    {
        $this->simulatePublicly(['financing_type' => CreditSimulatorService::FINANCING_TRANSFER]);

        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->where('financingTypeLabel', 'Transferência (mudança de banco)')
                ->where('inputs.financing_type', CreditSimulatorService::FINANCING_TRANSFER));
    }

    /**
     * Menor, mas é a página a dizer o que não é: numa TRANSFERÊNCIA a nota da
     * TAEG continuava a anunciar «IMT e Selo da aquisição» quando esse encargo
     * está ligado no backoffice. A aritmética estava certa (o breakdown já vem
     * a zero); a FRASE é que não. É o mesmo defeito que o M-A corrigiu para o
     * seguro de vida, e a correção é a mesma: a lista descreve o que ENTROU no
     * cálculo deste cenário.
     */
    public function test_a_transfer_does_not_announce_the_purchase_taxes_in_the_taeg_note(): void
    {
        // Pela base de dados, que é a fonte de verdade: o construtor do
        // controlador corre `CreditSimulatorSettings::apply()` e um
        // `config()->set` aqui seria reescrito antes de o motor o ler.
        CreditSimulatorSetting::updateOrCreate(
            ['key' => 'taeg_charges'],
            ['value' => array_merge(
                (array) config('credit_simulator.taeg_charges', []),
                ['impostos_aquisicao' => true]
            )]
        );
        $user = $this->internalUser();

        $acquisition = $this->internalSimulate($user, ['financing_type' => 'aquisicao'])->assertOk();
        $transfer = $this->internalSimulate($user, ['financing_type' => 'transferencia'])->assertOk();

        $this->assertContains('IMT e Selo da aquisição', $acquisition->json('scenarios.0.taeg_includes'));
        $this->assertNotContains(
            'IMT e Selo da aquisição',
            $transfer->json('scenarios.0.taeg_includes'),
            'numa transferência não há compra a tributar — a frase não pode anunciar impostos que valem zero'
        );
        // O resto da lista fica como estava.
        $this->assertContains('capital e juros', $transfer->json('scenarios.0.taeg_includes'));
    }

    /**
     * A mensagem do servidor dizia «sobrariam 1 anos» (sem plural) e, a quem já
     * passou a idade limite, «sobrariam 0 anos» — quando sobram −1. O `max(0,…)`
     * do cálculo não pode escorrer para a frase.
     */
    public function test_the_impossible_age_message_gets_the_plural_and_the_arithmetic_right(): void
    {
        $user = $this->internalUser();

        // 74 anos: sobra exatamente 1 — singular.
        $one = $this->internalSimulate($user, ['birth_date_1' => $this->bornYearsAgo(74), 'term_years' => 5]);
        $one->assertStatus(422);
        $message = $one->json('errors.term_years.0');
        $this->assertStringContainsString('sobraria apenas 1 ano,', $message);
        $this->assertStringNotContainsString('1 anos', $message);

        // 73 anos: sobram 2 — plural.
        $two = $this->internalSimulate($user, ['birth_date_1' => $this->bornYearsAgo(73), 'term_years' => 5]);
        $two->assertStatus(422);
        $this->assertStringContainsString('sobrariam apenas 2 anos', $two->json('errors.term_years.0'));

        // 76 anos: não sobra nada. A frase não pode inventar um «0».
        $past = $this->internalSimulate($user, ['birth_date_1' => $this->bornYearsAgo(76), 'term_years' => 5]);
        $past->assertStatus(422);
        $pastMessage = $past->json('errors.term_years.0');
        $this->assertStringContainsString('não é possível simular', $pastMessage);
        $this->assertStringContainsString('já foi atingida', $pastMessage);
        $this->assertStringNotContainsString('sobrariam 0', $pastMessage);
        $this->assertStringNotContainsString('-1', $pastMessage);
    }

    /**
     * Um rendimento de 0,01 € produzia uma taxa de esforço de 9 156 700%,
     * mostrada tal e qual. O número está certo e não informa ninguém: lê-se
     * como uma avaria do simulador.
     */
    public function test_an_absurd_effort_rate_is_written_as_a_ceiling_not_as_seven_digits(): void
    {
        $response = $this->internalSimulate($this->internalUser(), ['income_1' => 0.01])->assertOk();

        $this->assertSame('> 1.000%', $response->json('scenarios.0.taxa_esforco_label'));
        $this->assertTrue($response->json('scenarios.0.taxa_esforco_excede'));
        // O número exato continua no payload para quem o quiser — o que muda é
        // o que se escreve no ecrã.
        $this->assertGreaterThan(1000, $response->json('scenarios.0.taxa_esforco'));
    }

    public function test_a_normal_effort_rate_is_written_in_portuguese(): void
    {
        $response = $this->internalSimulate($this->internalUser(), ['income_1' => 3000])->assertOk();

        $this->assertMatchesRegularExpression(
            '/^\d{1,3},\d%$/',
            $response->json('scenarios.0.taxa_esforco_label')
        );
    }

    /**
     * Rendimento ESCRITO a 0 (≠ campo vazio): a linha da taxa de esforço
     * desaparecia sem dizer porquê. É o defeito que o M-D corrigiu na TAEG.
     */
    public function test_an_income_typed_as_zero_says_why_there_is_no_effort_rate(): void
    {
        $response = $this->internalSimulate($this->internalUser(), ['income_1' => 0])->assertOk();

        $this->assertNull($response->json('scenarios.0.taxa_esforco'));
        $this->assertNotNull($response->json('scenarios.0.taxa_esforco_nota'));
        $this->assertStringContainsString('0 €', $response->json('scenarios.0.taxa_esforco_nota'));
    }

    /** Campo vazio (e o público, que nem campo tem) continua sem nota nenhuma. */
    public function test_no_income_at_all_stays_silent(): void
    {
        $response = $this->internalSimulate($this->internalUser())->assertOk();

        $this->assertNull($response->json('scenarios.0.taxa_esforco'));
        $this->assertNull($response->json('scenarios.0.taxa_esforco_nota'));
    }

    /**
     * LF-100280 — o aviso dos impostos tem de descrever o imposto que EXISTE.
     *
     * A validação em browser do #348 encontrou, num segundo sítio, o defeito que
     * o M-A corrigiu na nota da TAEG: uma frase que nomeia encargos sem
     * perguntar quais entraram no cenário. Aqui fixa-se o que o servidor
     * PROMETE à página — `impostos_aquisicao_incluidos` tem de concordar, tipo a
     * tipo, com os impostos que de facto entraram em `impostos_escritura`.
     *
     * A verificação é sobre os NÚMEROS e não sobre o tipo de financiamento: o
     * que interessa é o que entrou na conta, e é isso que a frase afirma.
     */
    public function test_the_payload_says_whether_the_purchase_taxes_actually_entered(): void
    {
        $user = $this->internalUser();

        $taxOf = fn ($r) => (float) str_replace(
            ['.', ','],
            ['', '.'],
            $r->json('scenarios.0.banks.0.impostos_escritura')
        );

        // Só o Selo do crédito: 0,6% de 180 000 (verba 17.1.3, prazo ≥ 5 anos).
        // É o número que a validação em browser leu no ecrã — 1 080,00 €.
        $seloDoCredito = 180000 * 0.6 / 100;

        $acquisition = $this->internalSimulate($user, ['financing_type' => 'aquisicao'])->assertOk();
        $this->assertTrue(
            $acquisition->json('scenarios.0.impostos_aquisicao_incluidos'),
            'numa aquisição o IMT e o Selo da compra entram mesmo'
        );
        $this->assertGreaterThan(
            $seloDoCredito,
            $taxOf($acquisition),
            'e vêem-se no total: há mais do que o Selo do crédito'
        );

        foreach (['transferencia', 'medida_100'] as $type) {
            $response = $this->internalSimulate($user, ['financing_type' => $type])->assertOk();

            $this->assertFalse(
                $response->json('scenarios.0.impostos_aquisicao_incluidos'),
                "em «{$type}» não há compra a tributar"
            );
            $this->assertEqualsWithDelta(
                $seloDoCredito,
                $taxOf($response),
                0.01,
                "em «{$type}» os impostos de escritura são SÓ o Selo do crédito — é isso que a frase tem de dizer"
            );

            // A resposta é a mesma nos quatro cenários: o tipo de financiamento
            // não muda com a estrutura de taxa.
            foreach ($response->json('scenarios') as $i => $scenario) {
                $this->assertFalse($scenario['impostos_aquisicao_incluidos'], "cenário {$i} de «{$type}»");
            }
        }
    }

    /**
     * E o mesmo pelo simulador PÚBLICO, que é onde a validação em browser
     * encontrou o defeito: a página de resultados recebe a resposta por cenário.
     */
    public function test_the_public_results_carry_the_same_answer(): void
    {
        $this->simulatePublicly(['financing_type' => CreditSimulatorService::FINANCING_TRANSFER]);

        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->where('scenarios.0.impostos_aquisicao_incluidos', false));

        $this->simulatePublicly(['financing_type' => CreditSimulatorService::FINANCING_ACQUISITION]);

        $this->get(route('credit-simulator.public.results'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->where('scenarios.0.impostos_aquisicao_incluidos', true));
    }

    /**
     * Sem valor de aquisição não há IMT nem Selo da compra a entrar, mesmo numa
     * AQUISIÇÃO — e a frase segue os números, não o rótulo do produto. É o caso
     * que mostra porque é que a pergunta não é «que tipo de financiamento é?».
     *
     * LF-100280 (revisão do #349) — mas o NÚMERO não é a história toda, e este
     * teste sozinho chegou a fixar a metade errada. O campo é opcional; a compra
     * existe e o imposto é devido. «Não entraram impostos da compra» é verdade
     * sobre a conta; «não há compra de imóvel a tributar» é uma afirmação sobre
     * a obrigação fiscal do cliente, e a esse cliente é falsa. Por isso o
     * servidor publica também o MOTIVO.
     */
    public function test_an_acquisition_without_an_acquisition_value_has_no_purchase_taxes_either(): void
    {
        $response = $this->internalSimulate($this->internalUser(), [
            'financing_type' => CreditSimulatorService::FINANCING_ACQUISITION,
            'acquisition_value' => null,
        ])->assertOk();

        $this->assertFalse(
            $response->json('scenarios.0.impostos_aquisicao_incluidos'),
            'sem valor de aquisição não há IMT calculado — a frase não o pode anunciar'
        );

        $this->assertSame(
            CreditSimulatorService::NO_ACQUISITION_TAXES_NO_VALUE,
            $response->json('scenarios.0.impostos_aquisicao_motivo'),
            'e o motivo tem de o distinguir de uma transferência: aqui HÁ compra'
        );
    }

    /**
     * LF-100280 — o motivo, caso a caso. É o que impede a página de dizer a
     * mesma frase a duas situações com consequências opostas para o cliente.
     */
    public function test_the_payload_says_why_the_purchase_taxes_did_not_enter(): void
    {
        $user = $this->internalUser();

        // Entraram: não há motivo nenhum a declarar.
        $this->assertNull(
            $this->internalSimulate($user, ['financing_type' => 'aquisicao'])
                ->assertOk()
                ->json('scenarios.0.impostos_aquisicao_motivo')
        );

        // Não há compra a tributar — e aqui dizê-lo é correto.
        foreach (['transferencia', 'medida_100'] as $type) {
            $response = $this->internalSimulate($user, ['financing_type' => $type])->assertOk();

            $this->assertSame(
                CreditSimulatorService::NO_ACQUISITION_TAXES_NO_PURCHASE,
                $response->json('scenarios.0.impostos_aquisicao_motivo'),
                $type
            );

            // A resposta é a mesma nos quatro cenários.
            foreach ($response->json('scenarios') as $i => $scenario) {
                $this->assertSame(
                    CreditSimulatorService::NO_ACQUISITION_TAXES_NO_PURCHASE,
                    $scenario['impostos_aquisicao_motivo'],
                    "cenário {$i} de «{$type}»"
                );
            }
        }

        // Há compra, falta o VALOR: outro motivo, outra frase.
        $semValor = $this->internalSimulate($user, [
            'financing_type' => 'aquisicao',
            'acquisition_value' => null,
        ])->assertOk();

        $this->assertSame(
            CreditSimulatorService::NO_ACQUISITION_TAXES_NO_VALUE,
            $semValor->json('scenarios.0.impostos_aquisicao_motivo')
        );

        // Os dois motivos são mesmo diferentes — é essa diferença que a página
        // usa, e um refactor que os colapse parte aqui.
        $this->assertNotSame(
            CreditSimulatorService::NO_ACQUISITION_TAXES_NO_PURCHASE,
            CreditSimulatorService::NO_ACQUISITION_TAXES_NO_VALUE
        );
    }

    /**
     * LF-100280 — o primeiro escalão do IMT é 0% até 106 346 €, por isso uma
     * compra abaixo disso tem `imt = 0,00` e só paga Selo da aquisição. A
     * condição soma as duas parcelas justamente por causa deste caso: com um
     * `imt > 0` a ressalva desaparecia em TODAS as compras baratas.
     */
    public function test_a_cheap_purchase_still_counts_as_having_purchase_taxes(): void
    {
        $response = $this->internalSimulate($this->internalUser(), [
            'financing_type' => CreditSimulatorService::FINANCING_ACQUISITION,
            'loan_amount' => 90000,
            'acquisition_value' => 100000,
        ])->assertOk();

        $breakdown = CreditSimulatorService::deedTaxesBreakdown(
            90000,
            100000,
            25,
            CreditSimulatorService::FINANCING_ACQUISITION
        );

        $this->assertSame(0.0, $breakdown['imt'], 'o primeiro escalão é 0%');
        $this->assertGreaterThan(0, $breakdown['selo_aquisicao'], 'mas o Selo da aquisição é devido');

        $this->assertTrue(
            $response->json('scenarios.0.impostos_aquisicao_incluidos'),
            'uma compra de 100 000 € TEM impostos da compra — a ressalva não pode sumir'
        );
        $this->assertNull($response->json('scenarios.0.impostos_aquisicao_motivo'));
    }

    // ------------------------------------------------------------- utilitários

    private function simulatePublicly(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.store'), $this->payload($overrides))
            ->assertRedirect(route('credit-simulator.public.results'));
    }

    private function requestPublicContact(array $overrides = [])
    {
        return $this->post(route('credit-simulator.public.contact'), array_merge([
            'client_name' => 'Maria Exemplo',
            'client_email' => 'maria@example.com',
            'client_phone' => '912345678',
            'request_email' => false,
            'request_call' => true,
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
        ], $overrides));
    }

    /**
     * Procura um VALOR em toda a estrutura, seja qual for a chave que o
     * carrega. Uma guarda por lista de nomes só apanha os nomes de que alguém
     * se lembrou; um varrimento pelo valor apanha as falhas da lista.
     */
    private function assertValueAbsentFrom(mixed $haystack, string $needle, string $where): void
    {
        $found = [];
        $walk = function (mixed $node, string $path) use (&$walk, $needle, &$found): void {
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    $walk($value, $path === '' ? (string) $key : $path.'.'.$key);
                }

                return;
            }
            if (is_object($node)) {
                foreach (get_object_vars($node) as $key => $value) {
                    $walk($value, $path.'.'.$key);
                }

                return;
            }
            if (is_scalar($node) && str_contains((string) $node, $needle)) {
                $found[] = $path;
            }
        };
        $walk($haystack, '');

        $this->assertSame(
            [],
            $found,
            "o valor {$needle} apareceu em {$where}: ".implode(', ', $found)
        );
    }
}
