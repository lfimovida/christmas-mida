<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100278 — «a Mida fica muda durante ~2 minutos e volta sozinha».
 *
 * A causa é esta cache, e é nossa.
 *
 * O token do Azure Speech vive 10 minutos A PARTIR DA EMISSÃO. Isto guardava-o
 * numa cache de 9 minutos FIXOS — «para um utilizador conversador não martelar o
 * STS» — e do outro lado o browser fazia `expiresAt = Date.now() + 9 min`, ou
 * seja, assumia que um token acabado de RECEBER tinha acabado de ser EMITIDO.
 *
 * Só que a cache é PARTILHADA por todos os separadores. Quem abria a página
 * quando a entrada já tinha `a` minutos recebia um token com `10 − a` minutos de
 * vida real e acreditava nele durante 9 — uma janela de `a − 1` minutos em que
 * cada ligação ao Azure levava 401 no upgrade do websocket. Um 401 no upgrade
 * chega ao browser como um fecho 1006 sem razão nenhuma: zero SSML enviado
 * (nada chegou a ser pedido), consola muda, e o SDK a engolir o fecho num
 * `catch (e) { // TODO: What goes here? }`. A cura, sem reload, era a renovação
 * dos 9 minutos do lado do cliente — daí o «volta sozinha».
 *
 * A captura de browser em `1a6ca6a9d` fecha a conta, e fecha-a nos três números
 * de uma vez, com um único parâmetro livre (`a`):
 *
 *   1.º socket .............. minuto 0,72  ⇒ o cliente renova ao minuto 9,72
 *   1.ª recusa .............. minuto 6,86  ⇒ o token morria aí (emitido 10 min
 *                                            antes ⇒ a ≈ 3,8 min de cache)
 *   última recusa ........... minuto 9,65  (ainda antes da renovação)
 *   recuperação ............. minuto 10,02 (o 1.º socket DEPOIS da renovação)
 *   duração prevista `a − 1`  ≈ 2,8 min    observado ≈ 2,8–3,1 min
 *
 * Nove recusas seguidas, todas `opened:false`, `sends:0`, fecho 1006 sem razão.
 * Um limite de débito do Azure não sararia exactamente na nossa fronteira de
 * renovação, com 22 s entre a última recusa e o primeiro sucesso — e um reload
 * também não reporia um limite do lado deles. Explica-se ainda por que é que a
 * pista do token tinha sido (bem) posta de lado: a fronteira que interessa é a
 * da cache do SERVIDOR, e essa é invisível no browser.
 *
 * A invariante que estes testes fixam: **um token entregue tem sempre vida
 * suficiente, e a resposta diz quando ele morre de verdade.** O prazo é lido do
 * `exp` do próprio JWT, não de uma constante nossa sobre um prazo do Azure.
 *
 * NOTA: precisa de MySQL (as migrações são MySQL-only), como os outros testes
 * de feature da Mida.
 */
class MidaSpeechTokenTest extends TestCase
{
    use RefreshDatabase;

    /** Margem de segurança do controlador, em segundos. */
    private const SAFETY = 120;

    /** O que o controlador assume quando o token não é um JWT legível. */
    private const ASSUMED = 300;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        Role::findOrCreate('CEO', 'web');

        config()->set('services.mida.enabled', true);
        config()->set('services.mida.speech.key', 'chave-de-teste');
        config()->set('services.mida.speech.region', 'swedencentral');
        config()->set('services.mida.voice_roles', 'CEO');

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->user->assignRole('CEO');
    }

    /** Um JWT com o `exp` pedido — a mesma forma que o STS do Azure devolve. */
    private function jwt(int $expiresAt, string $nonce = 'a'): string
    {
        $b64 = fn (array $v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');

        return $b64(['alg' => 'HS256', 'typ' => 'JWT'])
            .'.'.$b64(['region' => 'swedencentral', 'exp' => $expiresAt, 'jti' => $nonce])
            .'.assinatura';
    }

    /** O Azure devolve sempre um token novo, com 10 minutos de vida. */
    private function fakeAzure(): void
    {
        $n = 0;
        Http::fake([
            '*/sts/v1.0/issueToken' => function () use (&$n) {
                $n++;

                return Http::response($this->jwt(now()->getTimestamp() + 600, "token-{$n}"));
            },
        ]);
    }

    private function pedir(): array
    {
        $res = $this->actingAs($this->user)->postJson('/web-api/mida/speech/token');
        $res->assertOk();

        return $res->json();
    }

    public function test_a_resposta_diz_quando_o_token_morre_de_verdade(): void
    {
        $this->fakeAzure();

        $corpo = $this->pedir();

        $this->assertArrayHasKey('expires_at', $corpo, 'sem isto o browser tem de adivinhar — e adivinhava mal');
        $this->assertSame(
            $this->expClaim($corpo['token']),
            $corpo['expires_at'],
            'o prazo entregue é o `exp` do próprio token, não uma conta nossa'
        );
        $this->assertSame(
            now()->getTimestamp() + 600,
            $corpo['expires_at'],
            'os 10 minutos vêm do Azure e são lidos, não assumidos'
        );
    }

    public function test_regressao_um_token_quase_morto_nunca_e_servido_da_cache(): void
    {
        $this->fakeAzure();

        $primeiro = $this->pedir();

        // Oito minutos e vinte depois sobram 100 segundos de vida real. A cache
        // antiga, de 9 minutos fixos, ainda serviria este token — e o browser
        // acreditaria nele por mais 9 minutos. São esses os ~7 minutos de Mida
        // muda do LF-100278.
        $this->travel(500)->seconds();

        $segundo = $this->pedir();

        $this->assertNotSame(
            $primeiro['token'],
            $segundo['token'],
            'servir um token com 100 s de vida é exactamente o bug do LF-100278'
        );
        $this->assertGreaterThanOrEqual(
            self::SAFETY,
            $segundo['expires_at'] - now()->getTimestamp(),
            'um token entregue tem de trazer margem para o handshake'
        );
    }

    public function test_a_cache_continua_a_poupar_o_sts_enquanto_o_token_serve(): void
    {
        $this->fakeAzure();

        $primeiro = $this->pedir();
        $this->travel(60)->seconds();
        $segundo = $this->pedir();

        $this->assertSame(
            $primeiro['token'],
            $segundo['token'],
            'a razão de ser da cache não se perde: um token com vida é reaproveitado'
        );
        Http::assertSentCount(1);
    }

    public function test_a_invariante_vale_em_qualquer_momento_da_vida_do_token(): void
    {
        $this->fakeAzure();

        // Percorre a vida inteira de um token em passos de 30 s. Em NENHUM
        // instante a resposta pode trazer um token sem margem — que é o que
        // distingue esta correcção de um número diferente na mesma cache.
        for ($decorrido = 0; $decorrido <= 20 * 60; $decorrido += 30) {
            $corpo = $this->pedir();
            $restante = $corpo['expires_at'] - now()->getTimestamp();

            $this->assertGreaterThanOrEqual(
                self::SAFETY,
                $restante,
                "aos {$decorrido}s o token entregue só tinha {$restante}s de vida"
            );
            $this->assertSame(
                $this->expClaim($corpo['token']),
                $corpo['expires_at'],
                "aos {$decorrido}s o prazo anunciado não é o do token entregue"
            );

            $this->travel(30)->seconds();
        }
    }

    public function test_um_token_que_nao_seja_um_jwt_legivel_assume_o_minimo(): void
    {
        // O STS pode passar a devolver outra coisa. Nesse caso assume-se o
        // mínimo plausível — pedir um token a mais custa um pedido à nossa
        // própria API; confiar a mais custa dois minutos de assistente muda.
        Http::fake(['*/sts/v1.0/issueToken' => Http::response('um-token-opaco-qualquer')]);

        $corpo = $this->pedir();

        $this->assertSame(now()->getTimestamp() + self::ASSUMED, $corpo['expires_at']);
        $this->assertLessThan(
            now()->getTimestamp() + 9 * 60,
            $corpo['expires_at'],
            'nunca os 9 minutos de antes'
        );
    }

    public function test_a_voz_continua_a_ser_um_portao_por_papel(): void
    {
        $this->fakeAzure();

        Role::findOrCreate('Consultant', 'web');
        $outro = User::factory()->create(['email_verified_at' => now()]);
        $outro->assignRole('Consultant');

        $this->actingAs($outro)->postJson('/web-api/mida/speech/token')->assertNotFound();
        Http::assertNothingSent();
    }

    private function expClaim(string $jwt): int
    {
        $parts = explode('.', $jwt);
        $b64 = strtr($parts[1], '-_', '+/');

        return (int) json_decode(
            base64_decode($b64.str_repeat('=', (4 - strlen($b64) % 4) % 4), true),
            true
        )['exp'];
    }
}
