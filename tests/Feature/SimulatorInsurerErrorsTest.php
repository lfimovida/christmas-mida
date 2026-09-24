<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use App\Services\Insurance\ProductLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-1153 — o simulador público de Acidentes Pessoais devolvia um 500 com a
 * string crua da API («API call failed: Erro de validação (código: 1002) -
 * Campo: Birthday») quando a seguradora recusava a data de nascimento, e
 * aceitava um tomador de 11 anos. Mesmo padrão do LF-100177 (saúde):
 * validação nossa ANTES de chamar a seguradora, e a recusa da seguradora
 * traduzida num 422 em português. Os `catch` de VH e VP tinham o mesmo
 * problema (500 com `$e->getMessage()` em claro).
 *
 * Cada teste «não é 500» falha se o `catch` voltar a devolver 500.
 */
class SimulatorInsurerErrorsTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const RAW_PA_REJECTION = ['Birthday' => [1002]];

    private function staffUser(): User
    {
        return User::factory()->create(['can_access_insurance' => true]);
    }

    /** Nada do que a API disse — código, campo em inglês, prefixo interno — chega ao browser. */
    private function assertNoRawInsurerText(string $body): void
    {
        foreach (['API call failed', 'Error calling', '1002', 'Birthday', 'Exception', 'cURL', 'stack'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, "A resposta ao visitante contém texto cru da API: «{$needle}»");
        }
    }

    // ------------------------------------------------- Acidentes Pessoais

    public function test_personal_accidents_insurer_rejection_is_a_422_in_portuguese_not_a_500(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response(self::RAW_PA_REJECTION, 400)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'A seguradora não aceitou o campo «Data de Nascimento». Verifique o valor e tente novamente.');
        $this->assertNoRawInsurerText($response->getContent());
        $this->assertSame(0, Simulation::count(), 'A recusa da seguradora não é uma simulação.');
    }

    public function test_personal_accidents_insurer_rejection_without_a_field_is_still_portuguese(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response('Bad Request', 400)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(422)
            ->assertJsonPath('error', 'A seguradora não aceitou os dados introduzidos. Verifique-os e tente novamente.');
        $this->assertNoRawInsurerText($response->getContent());
    }

    public function test_a_problem_details_body_names_the_field_not_the_status_key(): void
    {
        // ASP.NET ProblemDetails: `status: 400` at the top level must not be
        // read as an error code on a field called «status».
        $this->fakeRealVida([self::PA_QUOTE => Http::response([
            'type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.1',
            'title' => 'One or more validation errors occurred.',
            'status' => 400,
            'traceId' => '00-abc-01',
            'errors' => ['Birthday' => ['The field Birthday is invalid.']],
        ], 400)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(422)
            ->assertJsonPath('error', 'A seguradora não aceitou o campo «Data de Nascimento». Verifique o valor e tente novamente.');
        $this->assertStringNotContainsString('status', $response->json('error'));
        $this->assertStringNotContainsString('The field', $response->getContent());
    }

    public function test_an_error_dto_body_is_a_generic_sentence_not_a_field_called_code(): void
    {
        // Real Vida's documented ErrorDto ({code, message, requestId}).
        $this->fakeRealVida([self::PA_QUOTE => Http::response([
            'code' => 1002, 'message' => 'Validation error - Birthday', 'requestId' => 'r-1',
        ], 400)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(422)
            ->assertJsonPath('error', 'A seguradora não aceitou os dados introduzidos. Verifique-os e tente novamente.');
        $this->assertNoRawInsurerText($response->getContent());
    }

    public function test_personal_accidents_insurer_outage_is_not_a_raw_500(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response('<html>Internal Server Error — stack trace</html>', 500)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertNoRawInsurerText($response->getContent());
    }

    public function test_personal_accidents_token_failure_is_not_a_raw_500(): void
    {
        $this->fakeRealVida(['*authentication/authenticate*' => Http::response('Unauthorized', 401)]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertStringNotContainsString('token', strtolower($response->getContent()));
    }

    public function test_an_eleven_year_old_is_rejected_before_the_insurer_is_called(): void
    {
        $this->fakeRealVida();
        $birthday = now()->subYears(11)->format('Y-m-d') . 'T00:00:00.000Z';

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => $birthday]));

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', ProductLimits::ageLimitMessage(ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE, ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE));
        $this->assertArrayHasKey('birthday', $response->json('errors'));
        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());
    }

    public function test_a_birth_date_of_1900_is_rejected_before_the_insurer_is_called(): void
    {
        $this->fakeRealVida();

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => '1900-01-01T00:00:00.000Z']));

        $response->assertStatus(422)
            ->assertJsonPath('error', 'Limite de idade entre os 18 e os 70 anos');
        $this->assertRealVidaNotCalled();
    }

    public function test_personal_accidents_age_bounds_are_inclusive(): void
    {
        $this->fakeRealVida();

        $youngest = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE)->format('Y-m-d');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => $youngest]))->assertOk();

        $oldest = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE)->format('Y-m-d');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => $oldest]))->assertOk();

        $tooOld = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE + 1)->format('Y-m-d');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => $tooOld]))->assertStatus(422);
    }

    public function test_personal_accidents_missing_or_garbage_fields_are_a_422_not_a_500(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => '']))
            ->assertStatus(422)->assertJsonPath('error', 'Introduza a data de nascimento');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => 'ontem']))
            ->assertStatus(422)->assertJsonPath('error', 'Introduza uma data de nascimento válida');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['birthday' => ['x']]))
            ->assertStatus(422);
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['payment' => 1]))
            ->assertStatus(422)->assertJsonPath('error', 'Selecione o tipo de pagamento');
        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['version' => 99]))
            ->assertStatus(422)->assertJsonPath('error', 'Selecione a versão do seguro');

        $this->assertRealVidaNotCalled();
    }

    public function test_the_internal_personal_accidents_simulator_gets_the_same_422(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response(self::RAW_PA_REJECTION, 400)]);

        $response = $this->actingAs($this->staffUser())
            ->postJson(route('simulate-personal-accidents'), $this->paPayload());

        $response->assertStatus(422);
        $this->assertNoRawInsurerText($response->getContent());
    }

    /**
     * OS LIMITES DE IDADE VALEM PARA TODA A GENTE (decisão do André,
     * 22/09/2026 — reverte o M3 da revisão, que os tinha tirado do simulador
     * interno). A razão é a emissão: uma cotação fora dos limites de
     * subscrição não pode ser emitida, e um consultor que a apresente só
     * descobre o problema quando já prometeu um preço ao cliente.
     *
     * O teste tem as DUAS metades de propósito. Só a recusa passaria com um
     * validador que recusasse tudo — é preciso ver o dentro-dos-limites a
     * cotar para saber que o portão é o da idade e não um portão fechado.
     */
    public function test_the_internal_personal_accidents_simulator_has_the_same_age_gate(): void
    {
        $this->fakeRealVida();
        $staff = $this->staffUser();

        $response = $this->actingAs($staff)
            ->postJson(route('simulate-personal-accidents'), $this->paPayload(['birthday' => '1900-01-01']));

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', ProductLimits::ageLimitMessage(
                ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE,
                ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE
            ));
        $this->assertArrayHasKey('birthday', $response->json('errors'), 'O erro tem de sair debaixo do campo.');
        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());

        // Controlo positivo: dentro dos limites, o staff cota na mesma.
        $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $this->paPayload())->assertOk();
        $this->assertSame(1, Simulation::count());
    }

    /** As mesmas fronteiras do público, pelo endpoint interno (inclusivas). */
    public function test_the_internal_personal_accidents_age_bounds_are_the_public_ones(): void
    {
        $this->fakeRealVida();
        $staff = $this->staffUser();

        $youngest = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE)->format('Y-m-d');
        $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $this->paPayload(['birthday' => $youngest]))
            ->assertOk();

        $oldest = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE)->format('Y-m-d');
        $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $this->paPayload(['birthday' => $oldest]))
            ->assertOk();

        $tooYoung = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MIN_AGE - 1)->format('Y-m-d');
        $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $this->paPayload(['birthday' => $tooYoung]))
            ->assertStatus(422);

        $tooOld = now()->subYears(ProductLimits::PERSONAL_ACCIDENTS_MAX_AGE + 1)->format('Y-m-d');
        $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $this->paPayload(['birthday' => $tooOld]))
            ->assertStatus(422);
    }

    /**
     * M2 (revisão #337): um erro NOSSO no caminho da cotação (TypeError…) dá
     * o mesmo 503 fixo ao visitante, mas tem de chegar ao handler de exceções
     * (Sentry/GlitchTip) — antes ficava só numa linha de Log::error.
     */
    public function test_a_bug_of_ours_is_a_503_for_the_visitor_and_is_reported(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::PA_QUOTE => fn () => throw new \TypeError('argument #1 must be of type array, null given')]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertStringNotContainsString('TypeError', $response->getContent());
        $this->assertStringNotContainsString('argument #1', $response->getContent());

        // O que chega ao handler é o TypeError em si (o `catch (\Exception)`
        // interno não o apanha), com o stack trace intacto.
        Exceptions::assertReported(\TypeError::class);
        Exceptions::assertReportedCount(1);
    }

    /**
     * LOW-3 (revisão #337): uma avaria da seguradora dá o mesmo 503 ao
     * visitante, mas NÃO é um bug nosso — não pode encher o GlitchTip a cada
     * simulação falhada enquanto a Real Vida estiver em baixo. Fica no log.
     */
    public function test_an_insurer_outage_is_a_503_but_is_not_reported(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::PA_QUOTE => Http::response('<html>502 Bad Gateway</html>', 502)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');

        Exceptions::assertNothingReported();
    }

    public function test_an_insurer_connection_failure_is_not_reported_either(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([
            self::PA_QUOTE => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
        ]);

        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());

        $response->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertStringNotContainsString('cURL', $response->getContent());

        Exceptions::assertNothingReported();
    }

    /** O mesmo para a autenticação: um 5xx no token é a seguradora, não nós. */
    public function test_a_token_endpoint_outage_is_not_reported(): void
    {
        Exceptions::fake();
        $this->fakeRealVida(['*authentication/authenticate*' => Http::response('Service Unavailable', 503)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503);

        Exceptions::assertNothingReported();
    }

    /**
     * Um 401 a MEIO do voo (token expirado entre a autenticação e a cotação)
     * é infraestrutura, não um bug nosso: 503 ao visitante, nada no GlitchTip.
     */
    public function test_an_expired_token_mid_flight_is_not_reported(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::PA_QUOTE => Http::response('{"message":"Unauthorized"}', 401)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');

        Exceptions::assertNothingReported();
    }

    /**
     * O corpo que o visitante vê é O MESMO nos dois lados da fronteira do
     * `report()` — a diferença é só o que chega ao GlitchTip.
     */
    public function test_the_503_body_is_identical_whether_or_not_it_is_reported(): void
    {
        Exceptions::fake();

        $this->fakeRealVida([self::PA_QUOTE => Http::response('502 Bad Gateway', 502)]);
        $vendor = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());
        $vendor->assertStatus(503);

        $this->fakeRealVida([self::PA_QUOTE => fn () => throw new \TypeError('argument #1 must be of type array, null given')]);
        $ours = $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload());
        $ours->assertStatus(503);

        $this->assertSame($vendor->getContent(), $ours->getContent());
        Exceptions::assertReported(\TypeError::class);
        Exceptions::assertReportedCount(1);
    }

    /**
     * O silêncio do LOW-3 é só para as avarias DELES. Um 404 (mudaram a rota,
     * ou escrevemos mal o URL), um 405 (verbo errado) e um 429 são bugs
     * NOSSOS: o visitante vê o mesmo 503, mas a exceção tem de chegar ao
     * GlitchTip — senão desaparece com a cara do fornecedor, que é exactamente
     * o que o M2 veio impedir (revisão 3 do #337).
     */
    public static function ourHttpMistakes(): array
    {
        return ['404 rota mudada' => [404], '405 verbo errado' => [405], '429 excesso de pedidos' => [429], '418' => [418]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ourHttpMistakes')]
    public function test_a_status_that_is_not_an_insurer_outage_is_reported(int $status): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::PA_QUOTE => Http::response('nope', $status)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');

        Exceptions::assertReported(\RuntimeException::class);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ourHttpMistakes')]
    public function test_the_same_holds_for_vida_pleno(int $status): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::VP_QUOTE => Http::response('nope', $status)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertStatus(503);

        Exceptions::assertReported(\RuntimeException::class);
    }

    /** Mas um 401 na AUTENTICAÇÃO são as NOSSAS credenciais — isso é para ver. */
    public function test_bad_insurer_credentials_are_reported(): void
    {
        Exceptions::fake();
        $this->fakeRealVida(['*authentication/authenticate*' => Http::response('Unauthorized', 401)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');

        Exceptions::assertReported(\RuntimeException::class);
    }

    /**
     * LOW-4 (revisão #337): um POST directo ao simulador do staff sem os
     * campos obrigatórios rebentava lá dentro e saía como 503 «seguradora
     * indisponível» (mais um evento no GlitchTip) por um erro de input.
     */
    public function test_the_staff_personal_accidents_endpoint_rejects_missing_fields_with_a_422(): void
    {
        Exceptions::fake();
        $this->fakeRealVida();
        $staff = $this->staffUser();

        foreach ([
            'birthday' => 'Introduza a data de nascimento',
            'payment'  => 'Selecione o tipo de pagamento',
            'version'  => 'Selecione a versão do seguro',
        ] as $field => $message) {
            $payload = $this->paPayload();
            unset($payload[$field]);

            $this->actingAs($staff)->postJson(route('simulate-personal-accidents'), $payload)
                ->assertStatus(422)
                ->assertJsonPath('error', $message);
        }

        $this->assertRealVidaNotCalled();
        Exceptions::assertNothingReported();
    }

    public function test_an_insurer_refusal_is_not_reported_as_an_exception(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::PA_QUOTE => Http::response(self::RAW_PA_REJECTION, 400)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())->assertStatus(422);

        Exceptions::assertNothingReported();
    }

    public function test_the_raw_insurer_message_is_still_logged_for_support(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response(self::RAW_PA_REJECTION, 400)]);
        $logPath = storage_path('logs/test-insurer-rejection-' . uniqid() . '.log');
        config([
            'logging.default' => 'insurer_test',
            'logging.channels.insurer_test' => ['driver' => 'single', 'path' => $logPath, 'level' => 'debug'],
        ]);

        try {
            $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())->assertStatus(422);

            $log = (string) file_get_contents($logPath);
            $this->assertStringContainsString('1002', $log, 'O código da seguradora tem de ficar no log para o suporte.');
            $this->assertStringContainsString('Birthday', $log);
            // O que continua a NÃO ir para o log: a data de nascimento pedida.
            $this->assertStringNotContainsString('1980-05-01', $log);
        } finally {
            @unlink($logPath);
        }
    }

    // ------------------------------------------------------- Vida Pleno

    public function test_vida_pleno_insurer_rejection_is_a_422_in_portuguese(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response(['birthDay' => [1002]], 400)]);

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload());

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'A seguradora não aceitou o campo «Data de Nascimento». Verifique o valor e tente novamente.');
        $this->assertNoRawInsurerText($response->getContent());
        $this->assertSame(0, Simulation::count());
    }

    public function test_vida_pleno_keeps_its_mapped_messages_and_error_type(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response(['award' => [984]], 400)]);

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload());

        $response->assertStatus(422)
            ->assertJsonPath('error_type', 'minimum_premium');
        $this->assertStringContainsString('93,66', $response->json('error'));
    }

    public function test_vida_pleno_insurer_outage_is_not_a_raw_500(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response('Service Unavailable', 503)]);

        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload());

        $response->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertNoRawInsurerText($response->getContent());
    }

    public function test_vida_pleno_age_out_of_bounds_is_rejected_before_the_insurer_is_called(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['birthDay1Insurance' => '1900-01-01T00:00:00.000Z']))
            ->assertStatus(422)
            ->assertJsonPath('error', ProductLimits::ageLimitMessage(ProductLimits::VIDA_PLENO_MIN_AGE, ProductLimits::VIDA_PLENO_MAX_AGE));

        $child = now()->subYears(11)->format('Y-m-d') . 'T00:00:00.000Z';
        $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'numberOfInsurances' => 2,
            'birthDay2Insurance' => $child,
        ]))->assertStatus(422)->assertJsonValidationErrorFor('birthDay2Insurance');

        $this->assertRealVidaNotCalled();
    }

    public function test_the_internal_vida_pleno_simulator_gets_the_same_422(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response(['birthDay' => [1002]], 400)]);

        $response = $this->actingAs($this->staffUser())->postJson(route('simulate-vp'), $this->vpPayload());

        $response->assertStatus(422);
        $this->assertNoRawInsurerText($response->getContent());
    }

    /**
     * O mesmo portão de idade no Vida Pleno interno (decisão do André,
     * 22/09/2026). Com as duas metades: recusa fora dos limites, cotação
     * dentro deles — um validador que recusasse tudo passava só na primeira.
     */
    public function test_the_internal_vida_pleno_simulator_has_the_same_age_gate(): void
    {
        $this->fakeRealVida();
        $staff = $this->staffUser();

        $response = $this->actingAs($staff)
            ->postJson(route('simulate-vp'), $this->vpPayload(['birthDay1Insurance' => '1900-01-01T00:00:00.000Z']));

        $response->assertStatus(422)
            ->assertJsonPath('error', ProductLimits::ageLimitMessage(
                ProductLimits::VIDA_PLENO_MIN_AGE,
                ProductLimits::VIDA_PLENO_MAX_AGE
            ));
        $this->assertArrayHasKey('birthDay1Insurance', $response->json('errors'));
        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());

        // Controlo positivo.
        $this->actingAs($staff)->postJson(route('simulate-vp'), $this->vpPayload())->assertOk();
        $this->assertSame(1, Simulation::count());
    }

    /** O 2.º titular do Vida Pleno interno tem o mesmo portão. */
    public function test_the_internal_vida_pleno_second_insured_has_the_same_age_gate(): void
    {
        $this->fakeRealVida();

        $response = $this->actingAs($this->staffUser())->postJson(route('simulate-vp'), $this->vpPayload([
            'numberOfInsurances' => 2,
            'birthDay2Insurance' => '1900-01-01T00:00:00.000Z',
        ]));

        $response->assertStatus(422);
        $this->assertArrayHasKey('birthDay2Insurance', $response->json('errors'));
        $this->assertRealVidaNotCalled();
    }

    // --------------------------------------------------- Vida Habitação

    public function test_vida_habitacao_soap_fault_is_not_a_raw_500(): void
    {
        $fault = '<soap:Envelope><soap:Body><soap:Fault><faultstring>Server was unable to process request. ---> Object reference not set</faultstring></soap:Fault></soap:Body></soap:Envelope>';
        $this->fakeRealVida([self::VH_QUOTE => Http::response($fault, 500, ['Content-Type' => 'text/xml'])]);

        $response = $this->postJson(route('simulate-vh-public'), $this->vhPayload());

        $response->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
        $this->assertStringNotContainsString('Object reference', $response->getContent());
        $this->assertStringNotContainsString('faultstring', $response->getContent());
        $this->assertSame(0, Simulation::count());
    }

    public function test_vida_habitacao_insurer_refusal_stays_a_readable_400(): void
    {
        // O simulador RVH valida ele próprio (idades, prazos) e responde
        // sucesso=false com a razão em português — isso já era um 400 legível
        // e continua a sê-lo.
        $this->fakeRealVida([self::VH_QUOTE => Http::response(
            $this->vhSoap(false, '<b>Idade do 1º titular inválida</b><br />'),
            200,
            ['Content-Type' => 'text/xml']
        )]);

        $response = $this->postJson(route('simulate-vh-public'), $this->vhPayload(['dataNascimento1' => '1900-01-01']));

        $response->assertStatus(400)->assertJsonPath('error', 'Idade do 1º titular inválida');
        $this->assertSame(0, Simulation::count());
    }

    /**
     * O VH classificava por prefixo de mensagem e mandava TUDO para o silêncio
     * — até um 400, que nos irmãos vira um 422 legível. Agora classifica pelo
     * estado HTTP, como eles (revisão 3 do #337).
     */
    public function test_vida_habitacao_turns_an_insurer_400_into_a_readable_422(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::VH_QUOTE => Http::response('<error>bad request</error>', 400, ['Content-Type' => 'text/xml'])]);

        $response = $this->postJson(route('simulate-vh-public'), $this->vhPayload());

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'A seguradora não aceitou os dados introduzidos. Verifique-os e tente novamente.');
        $this->assertStringNotContainsString('bad request', $response->getContent());
        $this->assertSame(0, Simulation::count());
        Exceptions::assertNothingReported();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ourHttpMistakes')]
    public function test_vida_habitacao_reports_our_own_http_mistakes(int $status): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::VH_QUOTE => Http::response('nope', $status)]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())->assertStatus(503);

        Exceptions::assertReported(\App\Exceptions\InsurerHttpException::class);
    }

    public function test_vida_habitacao_outages_stay_silent(): void
    {
        Exceptions::fake();
        $this->fakeRealVida([self::VH_QUOTE => Http::response('<html>502</html>', 502)]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())->assertStatus(503);

        Exceptions::assertNothingReported();
    }

    public function test_the_internal_vida_habitacao_simulator_gets_the_same_503(): void
    {
        $this->fakeRealVida([self::VH_QUOTE => Http::response('boom', 500)]);

        $response = $this->actingAs($this->staffUser())->postJson(route('simulate-vh'), $this->vhPayload());

        $response->assertStatus(503);
        $this->assertStringNotContainsString('boom', $response->getContent());
    }

    // -------------------------------------------------- Saúde (mesmo catch)

    public function test_health_insurer_outage_is_not_a_raw_500_either(): void
    {
        $this->fakeRealVida(['*sims/health/*' => Http::response('Gateway Timeout', 504)]);
        $this->seed(\Database\Seeders\FamilyRelationshipSeeder::class);

        $response = $this->postJson(route('simulate-health-public'), [
            'policyHolderAge' => '31', 'amount' => '0', 'houseHolders' => [], 'email' => '', 'phone' => '',
        ]);

        $response->assertStatus(503)
            ->assertJsonPath('error', 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.');
    }
}
