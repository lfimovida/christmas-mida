<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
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
 *
 * DUAS CORRECÇÕES a uma versão anterior deste comentário, porque uma razão errada
 * para uma conclusão certa é uma armadilha para quem vier a seguir:
 *
 *  - «22 s entre a última recusa e o primeiro sucesso, logo não é estrangulamento»
 *    NÃO SERVE. Há intervalos de 21,9 s e 22,2 s na parte SAUDÁVEL da mesma
 *    corrida: 22 s é a cadência normal e não carrega informação nenhuma. O
 *    estrangulamento fica excluído por outras razões — a sincronização com a
 *    renovação do cliente, o volume muito abaixo de qualquer limite do Azure, e o
 *    facto de um reload curar (um limite do lado deles não se repõe com um F5).
 *  - A conta `a − 1` para a DURAÇÃO está superada: o Azure dá ~75 s de graça
 *    depois do `exp`, por isso a concordância com os ~2,8 min era em parte sorte.
 *    A previsão que se mantém intacta — e que é a que interessa — é a do FIM da
 *    janela: `POST do cliente + 9 min`, que não depende nem de `a` nem da graça.
 *
 * Explica-se ainda por que é que a pista do token tinha sido (bem) posta de lado:
 * procurou-se a fronteira no `exp` (e a graça de ~75 s escondeu-a), e a fronteira
 * que manda é a da cache do SERVIDOR, invisível no browser.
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

        // Estes testes comparam instantes ao segundo. Sem congelar o relógio, um
        // pedido que atravesse a viragem de um segundo faz falhar uma asserção
        // correcta — e um teste que falha de vez em quando ensina toda a gente a
        // ignorá-lo. O `travel()` mais abaixo continua a andar a partir daqui.
        $this->freezeTime();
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

    public function test_a_resposta_manda_os_dois_prazos_para_nenhum_relogio_mandar_sozinho(): void
    {
        $this->fakeAzure();

        $corpo = $this->pedir();

        // O absoluto sozinho promoveria o relógio do BROWSER a terceiro árbitro:
        // um portátil atrasado calcularia vida positiva num token já recusado. O
        // relativo sozinho ignoraria a viagem da resposta. O cliente fica com o
        // mínimo dos dois, por isso nenhum relógio pode ALARGAR a validade.
        $this->assertArrayHasKey('expires_in', $corpo);
        $this->assertSame(
            $corpo['expires_at'] - now()->getTimestamp(),
            $corpo['expires_in'],
            'os dois prazos têm de descrever o MESMO instante'
        );
        $this->assertGreaterThanOrEqual(self::SAFETY, $corpo['expires_in']);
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
            $this->assertSame(
                $restante,
                $corpo['expires_in'],
                "aos {$decorrido}s os dois prazos discordam entre si"
            );

            $this->travel(30)->seconds();
        }
    }

    public function test_uma_entrada_em_cache_quase_morta_e_recusada_na_LEITURA(): void
    {
        // A margem é aplicada em dois sítios — no PRAZO com que a entrada é
        // guardada e na GUARDA com que é lida — e os testes acima só exercitam o
        // primeiro, porque a própria cache expira a entrada a tempo. Este exercita
        // o segundo: uma entrada escrita com prazo longo e um token quase morto
        // lá dentro, que é o que fica de um deploy anterior ou de um token que
        // veio com menos vida do que se supunha. Sem a guarda na leitura, era
        // servido — e é exactamente o bug do LF-100278 outra vez.
        $this->fakeAzure();

        $agora = now()->getTimestamp();
        Cache::put('mida.speech.token', [
            'token' => $this->jwt($agora + 30, 'quase-morto'),
            'expires_at' => $agora + 30,
        ], 600);

        $corpo = $this->pedir();

        $this->assertGreaterThanOrEqual(
            self::SAFETY,
            $corpo['expires_in'],
            'a guarda da leitura tem de recusar a entrada e pedir um token novo'
        );
        $this->assertSame($this->expClaim($corpo['token']), $corpo['expires_at']);
        Http::assertSentCount(1);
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

    /**
     * LF-100553 — a voz é a opção escolhida em Definições Gerais, e o catálogo
     * passou a ter vozes cujo locale próprio NÃO é pt-PT (a Ava é en-US a falar
     * português europeu como locale secundário). O browser decide pelo prefixo
     * do nome se embrulha o texto em <lang xml:lang="pt-PT">, por isso o nome
     * tem de chegar tal e qual.
     */
    public function test_a_opcao_escolhida_em_definicoes_gerais_chega_ao_browser(): void
    {
        $this->fakeAzure();

        GeneralSetting::setValue('mida_speech_voice', 'ava');
        $r = $this->pedir();
        $this->assertSame('en-US-Ava:DragonHDLatestNeural', $r['voice']);
        $this->assertSame('0%', $r['rate']);
        $this->assertSame('0%', $r['pitch']);
        $this->assertNull($r['style']);

        GeneralSetting::setValue('mida_speech_voice', 'fernanda_warm');
        $r = $this->pedir();
        $this->assertSame('pt-PT-FernandaNeural', $r['voice']);
        $this->assertSame('-4%', $r['rate'], 'as opções antigas mantêm a prosódia afinada ao ouvido');
    }

    /** Sem definição, ou com uma opção que já não existe, manda a primeira do catálogo. */
    public function test_sem_opcao_valida_a_primeira_do_catalogo_e_a_ava(): void
    {
        $this->fakeAzure();

        $this->assertSame('ava', array_key_first(config('services.mida.speech.voices')));

        GeneralSetting::setValue('mida_speech_voice', '');
        $this->assertSame('en-US-Ava:DragonHDLatestNeural', $this->pedir()['voice']);

        GeneralSetting::setValue('mida_speech_voice', 'opcao-que-ja-nao-existe');
        $this->assertSame('en-US-Ava:DragonHDLatestNeural', $this->pedir()['voice']);

        // Um nome de voz cru (o que a definição guardava antes de haver opções) continua a ser tolerado.
        GeneralSetting::setValue('mida_speech_voice', 'pt-PT-RaquelNeural');
        $this->assertSame('pt-PT-RaquelNeural', $this->pedir()['voice']);
    }

    /** LF-100580 — a Harper (MAI-Voice) foi retirada: uma definição guardada com «harper_flash» cai na Ava. */
    public function test_definicao_harper_flash_guardada_cai_na_primeira_opcao(): void
    {
        $this->fakeAzure();

        $this->assertArrayNotHasKey('harper_flash', config('services.mida.speech.voices'));

        GeneralSetting::setValue('mida_speech_voice', 'harper_flash');
        $r = $this->pedir();
        $this->assertSame('en-US-Ava:DragonHDLatestNeural', $r['voice']);
        $this->assertSame('0%', $r['rate']);
    }

    /** Cada opção do catálogo tem tudo o que o speechToken e a página de definições leem. */
    public function test_todas_as_opcoes_do_catalogo_estao_completas(): void
    {
        foreach (config('services.mida.speech.voices') as $id => $meta) {
            foreach (['label', 'voice', 'rate', 'pitch', 'styles'] as $k) {
                $this->assertArrayHasKey($k, $meta, "opção {$id} sem {$k}");
            }
            $this->assertMatchesRegularExpression('/^[+-]?\d{1,2}%$/', $meta['rate'], "rate de {$id}");
            $this->assertMatchesRegularExpression('/^[+-]?\d{1,2}%$/', $meta['pitch'], "pitch de {$id}");
            $this->assertIsArray($meta['styles']);
        }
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
