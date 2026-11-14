<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100808 — as consultas anónimas do simulador de Acidentes Pessoais
 * devolviam ao visitante o corpo e o status HTTP da Real Vida numa resposta
 * de erro, e a mensagem da exceção (com o anfitrião da seguradora) num 500.
 * Agora qualquer falha é a resposta de uma falha da seguradora: 503 e a frase
 * genérica, para o visitante e para o staff. A Real Vida nunca é chamada.
 */
class PublicPersonalAccidentsLookupErrorsTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const UNAVAILABLE = 'Não foi possível contactar a seguradora. Tente novamente dentro de instantes.';

    private const SECRET_BODY = '{"detail":"INTERNAL-RV-STACK sims-db-07 /opt/rv/api"}';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.real_vida.vp.username' => 'u',
            'services.real_vida.vp.password' => 'p',
        ]);
    }

    public static function lookups(): array
    {
        return [
            'profissões' => ['/simular/acidentes-pessoais/profissoes', '*sims/apg/profession*'],
            'perguntas' => ['/simular/acidentes-pessoais/perguntas/5', '*sims/apg/question/*'],
        ];
    }

    private function assertGenericFailure($response): void
    {
        $response->assertStatus(503)
            ->assertExactJson(['success' => false, 'error' => self::UNAVAILABLE]);
        $this->assertStringNotContainsString('INTERNAL-RV-STACK', $response->getContent());
        $this->assertStringNotContainsString('realvidaseguros', $response->getContent());
    }

    public static function lookupsAndStatuses(): array
    {
        $rows = [];
        foreach (self::lookups() as $name => [$url, $pattern]) {
            foreach ([400, 403, 418, 500, 502] as $status) {
                $rows["{$name} {$status}"] = [$url, $pattern, $status];
            }
        }

        return $rows;
    }

    #[DataProvider('lookupsAndStatuses')]
    public function test_an_insurer_error_response_is_never_passed_to_the_visitor(string $url, string $pattern, int $status): void
    {
        $this->fakeRealVida([$pattern => Http::response(self::SECRET_BODY, $status)]);

        $this->assertGenericFailure($this->getJson($url));
    }

    #[DataProvider('lookups')]
    public function test_a_connection_failure_does_not_leak_the_exception_message(string $url, string $pattern): void
    {
        $this->fakeRealVida([$pattern => fn () => throw new ConnectionException(
            'cURL error 28: Connection timed out for https://sims.realvidaseguros.pt/sims/apg INTERNAL-RV-STACK'
        )]);

        $this->assertGenericFailure($this->getJson($url));
    }

    #[DataProvider('lookups')]
    public function test_an_empty_token_is_the_same_generic_failure(string $url, string $pattern): void
    {
        $this->fakeRealVida(['*authentication/authenticate*' => Http::response(['token' => ''], 200)]);

        $this->assertGenericFailure($this->getJson($url));
    }

    #[DataProvider('lookups')]
    public function test_staff_get_the_same_generic_failure(string $url, string $pattern): void
    {
        $this->fakeRealVida([$pattern => Http::response(self::SECRET_BODY, 500)]);

        $this->assertGenericFailure($this->actingAs(User::factory()->create())->getJson($url));
    }

    #[DataProvider('lookups')]
    public function test_a_200_error_object_is_a_generic_failure_too(string $url, string $pattern): void
    {
        $this->fakeRealVida([$pattern => Http::response(['error' => 'INTERNAL-RV-STACK em manutenção'], 200)]);

        $this->assertGenericFailure($this->getJson($url));
    }
}
