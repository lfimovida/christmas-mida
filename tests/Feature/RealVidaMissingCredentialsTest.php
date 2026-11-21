<?php

namespace Tests\Feature;

use App\Exceptions\InsurerNotConfiguredException;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100406 — sem credenciais da Real Vida (stagings, ensaio do go-live: RV_*
 * vazios) a página de Acidentes Pessoais pedia um token com Username/Password
 * vazios: um pedido para fora, um HTTP 400 e um ERROR «Failed to retrieve
 * token» no log por cada visita. Agora nada sai, o visitante vê o erro que a
 * página já tinha (503 «Não foi possível contactar a seguradora») e o log leva
 * UM warning.
 *
 * Cada teste começa pela âncora positiva — com credenciais, o mesmo pedido
 * chega mesmo à Real Vida falsa — para o «nada foi enviado» não passar só
 * porque o fake ou a rota estão partidos.
 */
class RealVidaMissingCredentialsTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const UNAVAILABLE = 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.';

    private const PROFESSIONS = '*sims/apg/profession*';

    private const QUESTIONS = '*sims/apg/question/*';

    /** Variáveis que os testes de config/ mexem; limpas nas três formas no fim. */
    private const RV_VARS = ['RV_USERNAME', 'RV_PASSWORD', 'RV_USERNAME_VP', 'RV_PASSWORD_VP', 'RV_USERNAME_VH', 'RV_PASSWORD_VH'];

    protected function tearDown(): void
    {
        foreach (self::RV_VARS as $var) {
            $this->unsetEnv($var);
        }

        parent::tearDown();
    }

    private function fakeWithLookups(): void
    {
        $this->fakeRealVida([
            self::PROFESSIONS => Http::response([['code' => 101, 'name' => 'Advogado', 'risk' => 1]], 200),
            self::QUESTIONS => Http::response([], 200),
        ]);
    }

    private function sentCount(): int
    {
        return Http::recorded()->count();
    }

    /** '' é o que a Coolify entrega por uma variável não definida; null é «não existe». */
    public static function blankCredentials(): array
    {
        return [
            'username vazio' => [['services.real_vida.vp.username' => '']],
            'password vazia' => [['services.real_vida.vp.password' => '']],
            'ambos null' => [['services.real_vida.vp.username' => null, 'services.real_vida.vp.password' => null]],
            'só espaços' => [['services.real_vida.vp.username' => '   ']],
        ];
    }

    #[DataProvider('blankCredentials')]
    public function test_the_professions_list_does_not_call_real_vida_without_credentials(array $blank): void
    {
        $this->fakeWithLookups();

        // Âncora: com credenciais, a lista pede o token e as profissões.
        $this->getJson(route('simulate-personal-accidents-professions'))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Advogado');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'authentication/authenticate'));
        $before = $this->sentCount();
        Cache::forget('rv_personal_accidents_professions');

        config($blank);

        $response = $this->getJson(route('simulate-personal-accidents-professions'));

        $response->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', self::UNAVAILABLE);
        $this->assertSame($before, $this->sentCount(), 'Sem credenciais saiu um pedido para a Real Vida.');
    }

    public function test_the_questions_lookup_does_not_call_real_vida_without_credentials(): void
    {
        $this->fakeWithLookups();

        $this->getJson(route('simulate-personal-accidents-questions', ['professionId' => 101]))->assertOk();
        $before = $this->sentCount();
        $this->assertGreaterThan(0, $before);
        // LF-100806: as perguntas passaram a ter cache, como a lista de profissões.
        Cache::forget('rv_personal_accidents_questions:101');

        config(['services.real_vida.vp.username' => '']);

        $this->getJson(route('simulate-personal-accidents-questions', ['professionId' => 101]))
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);
        $this->assertSame($before, $this->sentCount());
    }

    /** Um WARNING, uma vez — não um ERROR por visita, que era o ruído do card. */
    public function test_missing_credentials_log_one_warning_and_no_error(): void
    {
        $this->fakeWithLookups();
        config(['services.real_vida.vp.username' => '', 'services.real_vida.vp.password' => '']);
        Log::spy();

        $this->getJson(route('simulate-personal-accidents-professions'))->assertStatus(503);
        $this->getJson(route('simulate-personal-accidents-professions'))->assertStatus(503);
        $this->getJson(route('simulate-personal-accidents-questions', ['professionId' => 101]))->assertStatus(503);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains($message, 'Real Vida: credenciais em falta (vp)'))
            ->once();
        Log::shouldNotHaveReceived('error');
        Http::assertNothingSent();
    }

    public function test_the_public_personal_accidents_quote_is_a_503_not_reported_and_nothing_sent(): void
    {
        Exceptions::fake();
        $this->fakeRealVida();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())->assertOk();
        $before = $this->sentCount();
        $this->assertGreaterThan(0, $before);

        config(['services.real_vida.vp.password' => '']);
        Log::spy();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);
        $this->assertSame($before, $this->sentCount());
        Exceptions::assertNothingReported();
        // O ramo genérico da seguradora em baixo faz Log::error por pedido.
        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');
    }

    /** Um aviso por conjunto: o do vp não pode calar o do vh durante 24 h. */
    public function test_each_credential_set_warns_on_its_own(): void
    {
        $this->fakeRealVida();
        config([
            'services.real_vida.vp.username' => '',
            'services.real_vida.vh.username' => '',
        ]);
        Log::spy();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload())->assertStatus(503);
        $this->postJson(route('simulate-vh-public'), $this->vhPayload())->assertStatus(503);

        foreach (['vp', 'vh'] as $set) {
            Log::shouldHaveReceived('warning')
                ->withArgs(fn ($message) => str_contains($message, "Real Vida: credenciais em falta ({$set})"))
                ->once();
        }
        Http::assertNothingSent();
    }

    /** O VH é SOAP e não pede token: as credenciais iam no envelope, vazias. */
    public function test_the_public_vida_habitacao_quote_does_not_send_the_soap_without_credentials(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'apiSimuladorRH'));
        $before = $this->sentCount();

        config(['services.real_vida.vh.username' => '']);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);
        $this->assertSame($before, $this->sentCount());
    }

    /** O Mapa de Simulações e o simulador de crédito chamam o serviço directamente. */
    public function test_the_vida_habitacao_service_refuses_before_sending(): void
    {
        $this->fakeRealVida();
        $input = ['numPessoas' => 1, 'prazo' => 30, 'capitalEmDivida' => 150000, 'dataNascimento1' => '1980-05-01'];

        $this->assertTrue(app(RealVidaHabitacaoSimulator::class)->simulate($input)['sucesso']);
        $before = $this->sentCount();

        config(['services.real_vida.vh.password' => '']);

        try {
            app(RealVidaHabitacaoSimulator::class)->simulate($input);
            $this->fail('Sem credenciais o VH devia recusar.');
        } catch (InsurerNotConfiguredException $e) {
            // pt-PT: o quoteLifeInsurance() mostra-a à Gestora de Crédito.
            $this->assertStringContainsString('Preencha o valor do seguro à mão', $e->getMessage());
        }
        $this->assertSame($before, $this->sentCount());
    }

    /** Sem cache não se sabe se já se avisou: avisa-se (e continua a não sair nada). */
    public function test_a_failing_cache_still_warns_and_still_refuses(): void
    {
        $this->fakeWithLookups();
        config(['services.real_vida.vp.username' => '']);
        Log::spy();
        // Só o add() falha; o resto da cache (lista de profissões) funciona.
        Cache::extend('rv-add-falha', fn () => Cache::repository(new class extends ArrayStore
        {
            public function add($key, $value, $seconds)
            {
                throw new \RuntimeException('cache em baixo');
            }
        }));
        config(['cache.stores.rv-add-falha' => ['driver' => 'rv-add-falha'], 'cache.default' => 'rv-add-falha']);
        Cache::forgetDriver('rv-add-falha');

        $this->getJson(route('simulate-personal-accidents-professions'))
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains($message, 'Real Vida: credenciais em falta (vp)'))
            ->once();
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------ config/

    /**
     * A Coolify passa RV_USERNAME_VP como "" quando não está definida. Com
     * env() o recuo para RV_USERNAME nunca acontecia; com EnvDefault acontece.
     */
    public function test_an_empty_specific_variable_falls_back_to_the_general_one(): void
    {
        // Âncora: cada chave lê a SUA variável — quatro valores distintos,
        // para uma troca vp/vh ou username/password ficar à vista.
        $keys = [
            'RV_USERNAME_VP' => ['vp', 'username'],
            'RV_PASSWORD_VP' => ['vp', 'password'],
            'RV_USERNAME_VH' => ['vh', 'username'],
            'RV_PASSWORD_VH' => ['vh', 'password'],
        ];
        foreach (array_keys($keys) as $var) {
            $this->setEnv($var, "valor-{$var}");
        }
        $this->setEnv('RV_USERNAME', 'utilizador-geral');
        $this->setEnv('RV_PASSWORD', 'palavra-geral');

        $config = $this->freshRealVidaConfig();
        foreach ($keys as $var => [$set, $field]) {
            $this->assertSame("valor-{$var}", $config[$set][$field], "{$set}.{$field} não lê {$var}");
        }

        // Vazia (o que a Coolify entrega) → a geral do mesmo campo.
        foreach ($keys as $var => [$set, $field]) {
            $this->setEnv($var, '');
            $this->assertSame(
                $field === 'username' ? 'utilizador-geral' : 'palavra-geral',
                $this->freshRealVidaConfig()[$set][$field],
                "{$var} vazia não recuou para a geral"
            );
            $this->setEnv($var, "valor-{$var}");
        }
    }

    /** Um espaço colado na Coolify não pode esconder as credenciais gerais. */
    public function test_a_whitespace_only_specific_variable_falls_back_to_the_general_one(): void
    {
        $this->setEnv('RV_USERNAME', 'utilizador-geral');
        $this->setEnv('RV_USERNAME_VP', 'utilizador-vp');
        $this->assertSame('utilizador-vp', $this->freshRealVidaConfig()['vp']['username']);

        $this->setEnv('RV_USERNAME_VP', '   ');

        $this->assertSame('utilizador-geral', $this->freshRealVidaConfig()['vp']['username']);
    }

    /** Uma credencial é texto: sai tal e qual — sem trim, e "false"/"true" não viram booleanos. */
    public function test_a_credential_comes_out_exactly_as_written(): void
    {
        $this->setEnv('RV_USERNAME', 'utilizador-geral');

        foreach ([' utilizador-vp ', 'false', 'true'] as $written) {
            $this->setEnv('RV_USERNAME_VP', $written);
            $this->assertSame($written, $this->freshRealVidaConfig()['vp']['username'], "«{$written}» não saiu tal e qual");
        }
    }

    public function test_all_variables_empty_leaves_no_credentials(): void
    {
        $this->setEnv('RV_USERNAME_VH', 'utilizador-vh');
        $this->assertSame('utilizador-vh', $this->freshRealVidaConfig()['vh']['username']);

        foreach (self::RV_VARS as $var) {
            $this->setEnv($var, '');
        }

        $config = $this->freshRealVidaConfig();
        foreach (['vh', 'vp'] as $set) {
            $this->assertTrue(blank($config[$set]['username']), "{$set}.username devia ficar vazio");
            $this->assertTrue(blank($config[$set]['password']), "{$set}.password devia ficar vazio");
        }
    }

    private function freshRealVidaConfig(): array
    {
        return (require config_path('services.php'))['real_vida'];
    }

    /** As três formas: o repositório do Env lê $_SERVER, $_ENV e getenv(). */
    private function setEnv(string $var, string $value): void
    {
        putenv("{$var}={$value}");
        $_ENV[$var] = $value;
        $_SERVER[$var] = $value;
    }

    private function unsetEnv(string $var): void
    {
        putenv($var);
        unset($_ENV[$var], $_SERVER[$var]);
    }
}
