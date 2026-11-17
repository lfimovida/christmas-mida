<?php

namespace Tests\Unit\Mida;

use App\Support\HomepageNavigationAccess;
use PHPUnit\Framework\TestCase;

/**
 * LF-100271 — as duas audiências de HomepageNavigationAccess são escritas à mão
 * (a Mida e a prop `homepageNavigation` lêem-nas). Este teste recalcula-as a
 * partir da árvore de componentes, como MidaLeadCentreAudienceTest faz para o
 * Centro de Leads, e falha se divergirem nos dois sentidos: um papel a mais na
 * lista (a Mida manda-o para um ecrã que não tem) ou um cartão novo numa
 * homepage (o cartão não se desenha, porque a prop diz false, e a Mida recusa).
 *
 * «Apólices em Risco» vive em «Gestão Financeira» (TopLevel/Financial-
 * Responsibilities), que o ResponsibilitiesContainer esconde ao Coordinator e
 * ao NationalCoordinator (shouldShowSection) e que a homepage do
 * OperationsDirector desliga (`disableFinancial`) — e, desde LF-100353 (revisão
 * do #651), também em «Área Comercial», que os três veem. A derivação segue
 * imports, não avalia condições: antes esses três papéis saíam à mão; agora
 * chegam ao cartão pela Comercial e contam. O teste continua a confirmar no
 * código-fonte que a Financeira lhes fica escondida, para que a Comercial seja
 * de facto o caminho. Os limites da derivação estão no docblock de
 * MidaLeadCentreAudienceTest.
 */
class MidaHomepageCardAudienceTest extends TestCase
{
    use DerivesHomepageCardAudience;

    private const PAGES = 'resources/js/Pages/Homepage';

    private const RESPONSIBILITIES = 'resources/js/Components/Homepage/Responsibilities';

    private const CONTAINER = 'resources/js/Components/Homepage/ResponsibilitiesContainer.jsx';

    /** Homepages que chegam a «Gestão Financeira» pelo contentor mas não a mostram: o cartão de risco chega-lhes pela Comercial. */
    private const FINANCIAL_SECTION_HIDDEN = ['Coordinator', 'NationalCoordinator', 'OperationsDirector'];

    private string $card = '';

    private array $conditional = [];

    private array $renderers = [];

    /** Papel → primeiro ficheiro onde a derivação encontrou a tag. */
    private array $reachedVia = [];

    private static function repo(string $path): string
    {
        return dirname(__DIR__, 3) . '/' . $path;
    }

    /** @return list<string> homepages (papéis) cuja árvore desenha o cartão */
    private function derive(string $card): array
    {
        $this->card = $card;
        $this->conditional = [];

        $this->reachedVia = [];
        $roles = [];
        foreach (glob(self::repo(self::PAGES . '/*.jsx')) as $page) {
            $this->renderers = [];
            if ($this->rendersTheCard($page)) {
                $roles[] = basename($page, '.jsx');
                $this->reachedVia[basename($page, '.jsx')] = basename(end($this->renderers));
            }
        }
        sort($roles);

        $this->assertSame([], $this->conditional, "{$card}: o cartão passou a estar atrás de uma condição JSX; a audiência deixou de ser derivável.");

        return $roles;
    }

    public function test_personal_commissions_audience_is_the_credit_card_tree(): void
    {
        $derived = $this->derive('ResponsibilityCards/Credit');
        $this->assertContains('Consultant', $derived);

        $expected = HomepageNavigationAccess::PERSONAL_COMMISSIONS_ROLES;
        sort($expected);
        $this->assertSame($expected, $derived,
            'O cartão «Crédito» (comissões pessoais) mudou de homepages; alinhe HomepageNavigationAccess::PERSONAL_COMMISSIONS_ROLES.');
    }

    public function test_at_risk_audience_is_the_policies_at_risk_card_tree(): void
    {
        $derived = $this->derive('ResponsibilityCards/PoliciesAtRisk');
        $this->assertContains('Consultant', $derived);

        $expected = HomepageNavigationAccess::AT_RISK_POLICIES_ROLES;
        sort($expected);
        $this->assertSame($expected, $derived,
            'O cartão «Apólices em Risco» mudou de homepages; alinhe HomepageNavigationAccess::AT_RISK_POLICIES_ROLES.');
    }

    /**
     * LF-100572 — «Histórico de Simulações» on every homepage of someone with
     * a team (decision of 29/10/2026). The page itself opens to every profile,
     * so no prop gates it: the list here is the whole audience. CEO, SuperAdmin
     * (as CEO), Coordinator, NationalCoordinator and OperationsDirector reach it
     * through «Área Comercial».
     */
    public function test_simulation_history_card_reaches_every_homepage_with_a_team(): void
    {
        $this->assertSame([
            'CEO', 'Coordinator', 'CreditTeamManager', 'JuniorDistrictDirector', 'NationalCoordinator',
            'NorthCoordinator', 'OperationsDirector', 'SouthCoordinator', 'TeamDirector',
        ], $this->derive('ResponsibilityCards/SimulationHistory'));
    }

    /** A Financeira continua escondida a estes papéis: o cartão de risco chega-lhes pela Comercial, não por lá. */
    public function test_the_hidden_financial_section_is_still_hidden(): void
    {
        $container = (string) file_get_contents(self::repo(self::CONTAINER));
        foreach (['Coordinator', 'NationalCoordinator'] as $role) {
            $this->assertMatchesRegularExpression(
                "/userRole === '{$role}'\\) \\{\\s*return[^;]*'Gestão Financeira'/",
                $container,
                "shouldShowSection já não esconde «Gestão Financeira» ao {$role}."
            );
        }

        $operations = (string) file_get_contents(self::repo(self::PAGES . '/OperationsDirector.jsx'));
        $this->assertMatchesRegularExpression('/<ResponsibilitiesContainer\s+disableFinancial\b/', $operations);

        // Os três chegam ao cartão pela «Área Comercial» (LF-100353), que o contentor lhes mostra.
        $this->derive('ResponsibilityCards/PoliciesAtRisk');
        foreach (self::FINANCIAL_SECTION_HIDDEN as $role) {
            $this->assertSame('CommercialResponsibilities.jsx', $this->reachedVia[$role] ?? null, $role);
        }
    }
}
