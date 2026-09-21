<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\Lead;
use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        // apagar a data passaria a ser a maneira de obter 57 anos de prazo.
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
                ->where('limits.maxTermYears', RealVidaHabitacaoSimulator::MAX_TERM_YEARS)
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
}
