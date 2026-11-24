<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulateController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100806 — as consultas anónimas do simulador de Acidentes Pessoais
 * (profissões, perguntas por profissão) falam com a Real Vida, que limita o IP
 * do nosso servidor. O throttle simulator-lookups é por IP (60/min); muitos IPs
 * juntos não tinham teto, e as perguntas não tinham cache. Agora:
 *  - as perguntas de cada profissão ficam em cache (uma ida à seguradora por hora);
 *  - um pedido anónimo que falhe a cache conta num orçamento por IP e num teto
 *    global por hora; esgotado, 503 igual a uma falha da seguradora, sem a chamar;
 *  - quem tem sessão (staff) não conta nem é travado.
 * A Real Vida nunca é chamada (Http::fake).
 */
class PublicPersonalAccidentsLookupCapTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const QUESTIONS = [['id' => 1, 'pergunta' => 'Pratica desportos radicais?']];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.real_vida.vp.username' => 'u',
            'services.real_vida.vp.password' => 'p',
        ]);
    }

    private function fakeInsurer(): void
    {
        $this->fakeRealVida([
            '*sims/apg/question/*' => Http::response(self::QUESTIONS, 200),
            '*sims/apg/profession*' => Http::response([['id' => 5, 'nome' => 'Professor']], 200),
        ]);
    }

    /** Pedidos de dados (perguntas/profissões) que saíram para a seguradora, sem contar a autenticação. */
    private function lookupCalls(): int
    {
        return Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), 'sims/apg/question/')
            || str_contains($r->url(), 'sims/apg/profession'))->count();
    }

    /** Esgota o teto global como se muitos IPs o tivessem gasto. */
    private function exhaustGlobalCap(): void
    {
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_LOOKUP_MISSES_KEY, 3600);
        }
    }

    public function test_the_questions_of_a_profession_are_cached(): void
    {
        $this->fakeInsurer();

        for ($i = 0; $i < 5; $i++) {
            $this->getJson('/simular/acidentes-pessoais/perguntas/5')
                ->assertOk()
                ->assertJsonPath('data', self::QUESTIONS);
        }

        $this->assertSame(1, $this->lookupCalls(), 'cada pedido repetido foi à Real Vida');

        // Outra profissão é outra entrada.
        $this->getJson('/simular/acidentes-pessoais/perguntas/6')->assertOk();
        $this->assertSame(2, $this->lookupCalls());
    }

    public function test_a_failed_questions_lookup_is_not_cached(): void
    {
        $this->fakeRealVida(['*sims/apg/question/*' => Http::sequence()
            ->push('erro', 500)
            ->push(self::QUESTIONS, 200)]);

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertStatus(503); // LF-100808: falha genérica, como uma falha da seguradora
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', self::QUESTIONS);
    }

    /** Revisão do #1131: um 200 com um objeto de erro não entra na cache como se fosse a lista. */
    public function test_a_200_error_object_is_never_cached_as_questions_or_professions(): void
    {
        $this->fakeRealVida([
            '*sims/apg/question/*' => Http::sequence()
                ->push(['error' => 'Serviço em manutenção'], 200)
                ->push(self::QUESTIONS, 200),
            '*sims/apg/profession*' => Http::sequence()
                ->push(['error' => 'Serviço em manutenção'], 200)
                ->push([['id' => 5, 'nome' => 'Professor']], 200),
        ]);

        $this->getJson('/simular/acidentes-pessoais/perguntas/5');
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', self::QUESTIONS);

        $this->getJson('/simular/acidentes-pessoais/profissoes')->assertStatus(503);
        $this->getJson('/simular/acidentes-pessoais/profissoes')->assertOk()->assertJsonPath('data.0.nome', 'Professor');

        $this->assertSame(4, $this->lookupCalls(), 'um objeto de erro ficou em cache');
    }

    public function test_an_empty_questions_list_is_kept_10_minutes_not_an_hour(): void
    {
        $this->fakeRealVida(['*sims/apg/question/*' => Http::sequence()
            ->push([], 200)
            ->push(self::QUESTIONS, 200)]);

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', []);

        $this->travel(9)->minutes();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', []);
        $this->assertSame(1, $this->lookupCalls(), 'a lista vazia não ficou em cache');

        $this->travel(2)->minutes();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', self::QUESTIONS);
        $this->assertSame(2, $this->lookupCalls(), 'a lista vazia ficou mais de 10 min');
    }

    public function test_the_global_cap_refuses_an_anonymous_miss_with_the_busy_message_without_calling_the_insurer(): void
    {
        $this->fakeInsurer();
        $this->exhaustGlobalCap();
        Log::spy();

        foreach (['/simular/acidentes-pessoais/perguntas/5', '/simular/acidentes-pessoais/profissoes'] as $url) {
            $this->getJson($url)
                ->assertStatus(503)
                ->assertJsonPath('success', false)
                // revisão t3y a2: a mesma mensagem do teto das simulações públicas (#1127)
                ->assertJsonPath('error', 'Simulador temporariamente indisponível, tente mais tarde ou peça contacto');
        }

        $this->assertSame(0, $this->lookupCalls());
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'realvidaseguros.pt'));
        // Um erro por hora (GlitchTip), não um por pedido recusado.
        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_cached_answer_is_served_even_with_the_cap_exhausted(): void
    {
        $this->fakeInsurer();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk();
        $this->getJson('/simular/acidentes-pessoais/profissoes')->assertOk();
        $this->exhaustGlobalCap();

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk()->assertJsonPath('data', self::QUESTIONS);
        $this->getJson('/simular/acidentes-pessoais/profissoes')->assertOk();
        $this->assertSame(2, $this->lookupCalls());
    }

    public function test_one_ip_cannot_spend_the_global_cap_alone(): void
    {
        $this->fakeInsurer();

        // Ids diferentes: cada um falha a cache.
        $perIp = SimulateController::PUBLIC_LOOKUP_MISSES_PER_IP_PER_HOUR;
        for ($id = 1; $id <= $perIp; $id++) {
            $this->getJson("/simular/acidentes-pessoais/perguntas/{$id}")->assertOk();
        }
        $this->getJson('/simular/acidentes-pessoais/perguntas/9999')->assertStatus(503);
        $this->assertSame($perIp, $this->lookupCalls());

        // Outro IP ainda tem o seu orçamento: o global não foi gasto por um só.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->getJson('/simular/acidentes-pessoais/perguntas/9999')->assertOk();
        $this->assertLessThan(SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR, $perIp);
    }

    public function test_only_cache_misses_count_against_the_cap(): void
    {
        $this->fakeInsurer();

        for ($i = 0; $i < SimulateController::PUBLIC_LOOKUP_MISSES_PER_IP_PER_HOUR + 5; $i++) {
            $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk();
        }

        $this->assertSame(1, RateLimiter::attempts(SimulateController::PUBLIC_LOOKUP_MISSES_KEY));
    }

    public function test_staff_are_neither_counted_nor_refused(): void
    {
        $this->fakeInsurer();
        $this->exhaustGlobalCap();
        $staff = User::factory()->create();

        $this->actingAs($staff)->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk();
        $this->actingAs($staff)->getJson('/simular/acidentes-pessoais/profissoes')->assertOk();
        $this->assertSame(2, $this->lookupCalls());
        $this->assertSame(SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR, RateLimiter::attempts(SimulateController::PUBLIC_LOOKUP_MISSES_KEY));
    }

    /**
     * Revisão t3y a2 (#1131): consultas e simulações anónimas gastam o MESMO teto
     * global, por isso juntas nunca passam das 120 operações por hora na Real Vida.
     */
    public function test_lookups_and_public_simulations_share_one_global_budget(): void
    {
        $this->fakeInsurer();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk();
        $this->assertSame(1, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));

        $this->exhaustGlobalCap();
        $this->getJson('/simular/acidentes-pessoais/perguntas/6')->assertStatus(503);
        $this->assertSame(1, $this->lookupCalls());
    }

    /** Revisão t3y a2: sem o lock (outro pedido a reservar) a consulta é recusada, nunca passa sem contar. */
    public function test_a_lookup_is_refused_when_the_budget_lock_cannot_be_taken(): void
    {
        $this->fakeInsurer();
        $held = \Illuminate\Support\Facades\Cache::lock(SimulateController::PUBLIC_INSURER_CALLS_KEY.':lock', 30);
        $this->assertTrue($held->get());
        try {
            $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertStatus(503);
        } finally {
            $held->release();
        }
        $this->assertSame(0, $this->lookupCalls());
        $this->assertSame(0, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));
    }
}
