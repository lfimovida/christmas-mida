<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaNavigation;
use PHPUnit\Framework\TestCase;

/**
 * A Mida não pode oferecer um ecrã que a plataforma acabou de esconder.
 *
 * A rota /leads só exige sessão + email confirmado, e era isso que a navegação
 * da Mida espelhava. Mas em 17/09/2026 (LF-100250) o produto decidiu que os
 * perfis de crédito, marketing e academia NÃO recebem o cartão «Centro de
 * Leads» — decisão registada em tests/js/homepageLeadCenterCard.test.mjs. A
 * Mida abria /leads exactamente para esses três: não é fuga de dados (o
 * LeadController filtra por estrutura), é a assistente a contradizer o produto.
 *
 * Não existe em PHP uma lista partilhada de onde derivar a audiência do cartão:
 * ela vive nos imports JSX de cada homepage. Em vez de copiar a lista à mão e
 * esperar que ninguém a mexa, este teste RECALCULA-a a partir da árvore de
 * componentes — Pages/Homepage/<Role>.jsx → … → ResponsibilityCards/LeadCenter —
 * e exige que coincida com MidaNavigation::LEAD_CENTRE_ROLES.
 *
 * ------------------------------------------- o que este teste NÃO garante ----
 * A revisão da PR #347 provou que o docblock anterior mentia. Dizia que um `if`
 * dentro do componente seria acusado; não é. Esta é a lista honesta:
 *
 *   APANHA  mudanças de FORMA dos imports — mover o cartão, renomeá-lo,
 *           passá-lo a re-exportação de barril, tirá-lo de uma homepage.
 *           O assertNotEmpty apanha a perda total; a comparação de
 *           test_the_derivation_sees_every_file_that_mentions_the_card()
 *           apanha a perda parcial e diz que a culpa é da derivação, não da
 *           audiência (senão lê-se o vermelho errado e procura-se no sítio
 *           errado).
 *   APANHA  desde a revisão #347, um cartão escondido por uma CONDIÇÃO na
 *           mesma expressão JSX (`{x && <LeadCenterCard/>}`, `a ? b : <…/>`):
 *           a derivação não sabe avaliar a condição, por isso recusa-se a
 *           adivinhar e falha a dizer isso mesmo.
 *   NÃO APANHA  uma condição mais longe da tag — um `return null` no topo do
 *           componente, um wrapper condicional, uma prop que o esconde por
 *           CSS. Quem governa o comportamento da Mida é a CONSTANTE escrita à
 *           mão; a derivação é uma armadilha, não uma fonte de verdade.
 *   NÃO APANHA  nada para um perfil que o tests/js/homepageLeadCenterCard.test.mjs
 *           não enumere — é esse o único teste que lê render a sério. Por isso
 *           ele enumera agora os 7 perfis de LEAD_CENTRE_ROLES.
 *
 * Quando falhar, o cartão mudou de audiência: alinhe a constante (e confirme com
 * a L&F que a mudança é mesmo intencional).
 */
class MidaLeadCentreAudienceTest extends TestCase
{
    use DerivesHomepageCardAudience;

    private const PAGES = 'resources/js/Pages/Homepage';

    private const RESPONSIBILITIES = 'resources/js/Components/Homepage/Responsibilities';

    private const CARD = 'ResponsibilityCards/LeadCenter';

    private string $card = self::CARD;

    /** Ficheiros onde a tag do cartão só aparece atrás de uma condição JSX. */
    private array $conditional = [];

    /** Ficheiros onde a derivação encontrou a tag do cartão, sem condição. */
    private array $renderers = [];

    /** Raiz do repositório: este teste não arranca a aplicação, logo não há base_path(). */
    private static function repo(string $path): string
    {
        return dirname(__DIR__, 3) . '/' . $path;
    }

    public function test_the_mida_leads_destination_has_the_audience_of_the_card(): void
    {
        $withCard = [];
        $withoutCard = [];
        foreach (glob(self::repo(self::PAGES . '/*.jsx')) as $page) {
            $role = basename($page, '.jsx');
            if ($this->rendersTheCard($page)) {
                $withCard[] = $role;
            } else {
                $withoutCard[] = $role;
            }
        }
        sort($withCard);

        $this->assertSame([], $this->conditional, 'O cartão «Centro de Leads» passou a ser renderizado atrás de uma condição ('
            . implode(', ', $this->conditional) . '). A derivação segue imports, não sabe avaliar condições: '
            . 'a audiência real deixou de ser derivável e MidaNavigation::LEAD_CENTRE_ROLES tem de ser decidida à mão, '
            . 'com o caso novo enumerado em tests/js/homepageLeadCenterCard.test.mjs.');

        $this->assertNotEmpty($withCard, 'A derivação não encontrou uma única homepage com o cartão — o caminho mudou e o teste ficaria vazio.');
        $this->assertNotEmpty($withoutCard, 'A derivação diz que TODAS as homepages mostram o cartão; a decisão de 17/09/2026 diz o contrário.');

        $expected = MidaNavigation::LEAD_CENTRE_ROLES;
        sort($expected);

        $this->assertSame(
            $expected,
            $withCard,
            'A audiência do cartão «Centro de Leads» divergiu de MidaNavigation::LEAD_CENTRE_ROLES. '
            . 'Quem vê o cartão: ' . implode(', ', $withCard) . '. Quem não vê: ' . implode(', ', $withoutCard) . '. '
            . 'ANTES de mexer na constante: se test_the_derivation_sees_every_file_that_mentions_the_card() também '
            . 'estiver vermelho, foi a DERIVAÇÃO que se partiu (um import mudou de forma), não a audiência.'
        );

        // Os três perfis que a decisão de produto excluiu têm de continuar de fora.
        foreach (['CreditManager', 'MarketingDirector', 'Trainee'] as $excluded) {
            $this->assertContains($excluded, $withoutCard);
            $this->assertNotContains($excluded, MidaNavigation::LEAD_CENTRE_ROLES);
        }
    }

    /**
     * O discriminador entre «a audiência mudou» e «a derivação partiu-se».
     *
     * Todo o ficheiro de responsabilidades que MENCIONA o cartão tem de ser um
     * ficheiro onde a derivação o ENCONTROU. Trocar um import directo por uma
     * re-exportação de barril mantém a app a funcionar e a menção no sítio, mas
     * a derivação deixa de o ver — é exactamente esse o vermelho que interessa
     * distinguir do outro.
     */
    public function test_the_derivation_sees_every_file_that_mentions_the_card(): void
    {
        foreach (glob(self::repo(self::PAGES . '/*.jsx')) as $page) {
            $this->rendersTheCard($page);
        }

        $mentions = [];
        foreach ($this->responsibilityFiles() as $file) {
            if (preg_match('/\bLeadCenter\b/', (string) file_get_contents($file))) {
                $mentions[] = $file;
            }
        }
        sort($mentions);

        $seen = array_unique(array_merge($this->renderers, $this->conditional));
        sort($seen);

        $this->assertNotEmpty($mentions, 'Nenhum ficheiro de responsabilidades menciona o cartão — o nome mudou.');
        $this->assertSame(
            array_map(fn ($f) => basename($f), $mentions),
            array_map(fn ($f) => basename($f), $seen),
            'Há ficheiros que mencionam o cartão «Centro de Leads» e que a derivação não alcança a partir de '
            . 'nenhuma homepage. O import mudou de forma (barril, re-exportação, renomeação): a derivação está cega, '
            . 'e qualquer divergência de audiência que o outro teste acuse é consequência disto, não uma decisão de produto.'
        );
    }

    /** A decisão que este alinhamento persegue tem de continuar a existir, escrita. */
    public function test_the_product_decision_is_still_recorded_by_the_js_test(): void
    {
        $recorded = self::repo('tests/js/homepageLeadCenterCard.test.mjs');
        $this->assertFileExists($recorded);

        $source = (string) file_get_contents($recorded);
        $this->assertStringContainsString('Decision 17/09/2026', $source);
        foreach (['CreditManagerResponsibilities', 'MarketingDirectorResponsibilities', 'TraineeResponsibilities'] as $excluded) {
            $this->assertStringContainsString($excluded, $source);
        }

        // O único teste que lê render a sério tem de cobrir TODOS os perfis a
        // quem a Mida abre /leads — a revisão #347 mostrou que faltava lá o
        // NationalCoordinator, e era por isso que esconder o cartão para ele
        // deixava tudo verde.
        foreach (MidaNavigation::LEAD_CENTRE_ROLES as $role) {
            $this->assertStringContainsString($role, $source, "O perfil {$role} abre /leads mas não é enumerado pelo teste de render.");
        }
    }
}
