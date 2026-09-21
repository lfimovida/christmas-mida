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
 * Quando falhar, o cartão mudou de audiência: alinhe a constante (e confirme com
 * a L&F que a mudança é mesmo intencional). A derivação segue imports, não
 * condições de render — se um dia o cartão passar a ser escondido por um `if`
 * dentro do componente, este teste vai acusar diferença e obrigar a olhar, que é
 * precisamente o que se pretende.
 */
class MidaLeadCentreAudienceTest extends TestCase
{
    private const PAGES = 'resources/js/Pages/Homepage';

    private const CARD = 'ResponsibilityCards/LeadCenter';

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

        $this->assertNotEmpty($withCard, 'A derivação não encontrou uma única homepage com o cartão — o caminho mudou e o teste ficaria vazio.');
        $this->assertNotEmpty($withoutCard, 'A derivação diz que TODAS as homepages mostram o cartão; a decisão de 17/09/2026 diz o contrário.');

        $expected = MidaNavigation::LEAD_CENTRE_ROLES;
        sort($expected);

        $this->assertSame(
            $expected,
            $withCard,
            'A audiência do cartão «Centro de Leads» divergiu de MidaNavigation::LEAD_CENTRE_ROLES. '
            . 'Quem vê o cartão: ' . implode(', ', $withCard) . '. Quem não vê: ' . implode(', ', $withoutCard) . '.'
        );

        // Os três perfis que a decisão de produto excluiu têm de continuar de fora.
        foreach (['CreditManager', 'MarketingDirector', 'Trainee'] as $excluded) {
            $this->assertContains($excluded, $withoutCard);
            $this->assertNotContains($excluded, MidaNavigation::LEAD_CENTRE_ROLES);
        }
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
    }

    // ------------------------------------------------------------ derivação --

    /**
     * Um ficheiro mostra o cartão se o importa e o usa como tag, ou se algum dos
     * seus imports locais o fizer. `$seen` corta ciclos de import.
     */
    private function rendersTheCard(string $file, array &$seen = []): bool
    {
        $real = realpath($file);
        if ($real === false || isset($seen[$real])) {
            return false;
        }
        $seen[$real] = true;

        $source = (string) file_get_contents($real);
        preg_match_all('/import\s+(\w+)[^;]*?from\s+["\']([^"\']+)["\']/', $source, $imports, PREG_SET_ORDER);
        foreach ($imports as [, $local, $path]) {
            $target = $this->resolve($path, $real);
            if ($target === null) {
                continue;   // pacote npm, não um componente nosso
            }
            if (str_ends_with($path, self::CARD)) {
                if (preg_match('/<' . preg_quote($local, '/') . '\b/', $source)) {
                    return true;
                }

                continue;
            }
            if ($this->rendersTheCard($target, $seen)) {
                return true;
            }
        }

        return false;
    }

    /** Resolve um import `@/…` ou relativo para um ficheiro do repositório. */
    private function resolve(string $path, string $from): ?string
    {
        if (str_starts_with($path, '@/')) {
            $base = self::repo('resources/js/' . substr($path, 2));
        } elseif (str_starts_with($path, '.')) {
            $base = dirname($from) . '/' . $path;
        } else {
            return null;
        }

        foreach ([$base, $base . '.jsx', $base . '.js', $base . '/index.jsx'] as $candidate) {
            if (is_file($candidate)) {
                return (string) realpath($candidate);
            }
        }

        return null;
    }
}
