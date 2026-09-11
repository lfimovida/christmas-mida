<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditSimulatorController;
use ReflectionClass;
use Tests\Fixtures\MarketingConsentDouble;
use Tests\TestCase;

/**
 * LF-264 (H-D) — o literal `'simulator'` do controlador e a constante
 * `MarketingConsent::SOURCE_SIMULATOR` têm de continuar a dizer o mesmo.
 *
 * O literal em `CreditSimulatorController::MARKETING_CONSENT_SOURCE` é
 * DELIBERADO e está certo: a classe `App\Models\MarketingConsent` chega com o
 * #195/#209 e pode não existir quando o simulador for para o ar — é essa a
 * razão de ser do `class_exists` no caminho de recurso. Não é para mudar.
 *
 * O que ele não tem é ligação nenhuma à constante, e por isso derivaria em
 * silêncio se alguém editasse `SOURCE_SIMULATOR`. Em runtime o dano é
 * contido — `marketingConsentSource()` prefere a constante quando ela existe —
 * mas o literal é exatamente o valor usado NA JANELA em que a classe ainda não
 * existe, que é a única altura em que ninguém está a olhar. Uma origem órfã aí
 * deixa as linhas do simulador fora de todos os filtros por origem do
 * backoffice de consentimentos, sem erro nenhum.
 *
 * Estes dois testes transformam essa divergência silenciosa num teste a falhar:
 *
 *  - contra o DUPLO (`Tests\Fixtures\MarketingConsentDouble`), que é a forma do
 *    #209 e o que as suites vizinhas aliasam para `App\Models\MarketingConsent`
 *    — corre HOJE, e apanha o caso de o duplo e o controlador se separarem, que
 *    faria a suite inteira passar a testar o valor errado sem dar por isso;
 *  - contra o MODELO VERDADEIRO, quando ele existir — hoje salta com uma
 *    mensagem que diz porquê, e acorda sozinho no dia em que o #195/#209
 *    aterrarem, sem uma linha de alteração.
 *
 * ORDEM DOS FICHEIROS: como CreditSimulatorConsentFallbackTest, esta classe tem
 * de correr ANTES de CreditSimulatorMarketingConsentTest, que aliasa o duplo
 * para `App\Models\MarketingConsent` (o `class_alias` não se desfaz dentro do
 * mesmo processo). Daí o nome — "Consent" < "Marketing" na ordem por que o
 * PHPUnit percorre o diretório. E se algum dia deixar de correr antes, o teste
 * do modelo verdadeiro não passa a mentir: distingue "a classe verdadeira
 * aterrou" de "foi o alias de um teste anterior" e salta em vez de comparar a
 * constante do duplo consigo própria.
 */
class CreditSimulatorConsentSourceDriftTest extends TestCase
{
    /**
     * O nome do modelo canónico vem da PRÓPRIA constante privada do
     * controlador, para uma renomeação lá não deixar este teste a vigiar uma
     * classe que já ninguém usa.
     */
    private function canonicalModel(): string
    {
        return (string) (new ReflectionClass(CreditSimulatorController::class))
            ->getConstant('MARKETING_CONSENT_MODEL');
    }

    public function test_the_double_and_the_controller_agree_on_the_source(): void
    {
        $this->assertSame(
            MarketingConsentDouble::SOURCE_SIMULATOR,
            CreditSimulatorController::MARKETING_CONSENT_SOURCE,
            'O duplo do #209 e o literal do controlador deixaram de dizer o mesmo. '
            .'É o duplo que as suites de consentimento do simulador aliasam para '
            .'App\Models\MarketingConsent, por isso separá-los faz essas suites passarem '
            .'a validar uma origem que o registo canónico não conhece.'
        );
    }

    public function test_the_hardcoded_source_matches_the_model_constant_once_it_lands(): void
    {
        $model = $this->canonicalModel();

        if (! class_exists($model)) {
            $this->markTestSkipped(
                $model.' ainda não existe neste ramo — chega com o #195/#209. Não há constante '
                .'para comparar; o literal do controlador é, de propósito, o que sustenta a janela '
                .'em que a classe falta. Este teste acorda sozinho quando o modelo aterrar.'
            );
        }

        $resolved = (new ReflectionClass($model))->getName();

        if ($resolved !== $model) {
            $this->markTestSkipped(
                $model.' está aliasada para '.$resolved.', o que só acontece se '
                .'CreditSimulatorMarketingConsentTest tiver corrido primeiro. Comparar a constante '
                .'do duplo aqui não provava nada sobre o modelo verdadeiro — essa comparação já é '
                .'feita em test_the_double_and_the_controller_agree_on_the_source. Ver o docblock '
                .'desta classe quanto à ordem dos ficheiros.'
            );
        }

        $constant = $model.'::SOURCE_SIMULATOR';

        $this->assertTrue(
            defined($constant),
            $model.' existe mas já não define SOURCE_SIMULATOR. O literal do controlador ficou órfão: '
            .'as linhas do simulador vão parar ao registo com uma origem que ninguém filtra.'
        );

        $this->assertSame(
            constant($constant),
            CreditSimulatorController::MARKETING_CONSENT_SOURCE,
            'SOURCE_SIMULATOR mudou e CreditSimulatorController::MARKETING_CONSENT_SOURCE não foi atrás. '
            .'O literal é deliberado (a classe pode não existir quando o simulador for para o ar) — a '
            .'correção é atualizar o literal para o novo valor, não substituí-lo pela constante.'
        );
    }
}
