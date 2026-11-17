<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1374 — o «Mais >>» do cartão «Pendentes» do separador Equipa abre o
 * conjunto que o cartão contou.
 *
 * O DEFEITO. `Team.jsx` chamava `proposalsLink()` sem argumento, por isso o
 * link para a lista de revisão saía SEM `status_id`. O cartão contava seis
 * estados pendentes e o link abria TODAS as propostas de seguro do período —
 * aprovadas e recusadas incluídas. Em validação de browser o cartão lia 0 e a
 * lista mostrava 1 (a proposta 44, `proposal_status_id = 1`, «Aprovada»).
 * O número estava certo; a navegação é que mentia.
 *
 * O lado Pessoal (`Personal.jsx`) já passava `proposalsLink('pending')` desde
 * cb38d3e29 (10/08), o commit que criou o sentinela; o lado Equipa ficou para
 * trás — e o comentário que lá estava, escrito a 05/08 em 1df4c20cc, quando
 * ainda era verdade, passou a afirmar o contrário do docblock do
 * `ProposalStatus`.
 *
 * O QUE ESTE FICHEIRO FIXA — e é deliberadamente a propriedade, não o
 * parâmetro:
 *
 *   1. `test_the_equipa_pendentes_drilldown_opens_exactly_the_counted_set`
 *      — o conjunto CONTADO é o conjunto ABERTO, id a id. O argumento do
 *      `proposalsLink(...)` é LIDO DO COMPONENTE (não copiado para aqui), por
 *      isso tirá-lo outra vez volta a partir o teste. Um teste que só
 *      procurasse `status_id=pending` no URL continuaria verde se o cartão
 *      passasse a contar outra coisa.
 *   2. `test_a_drilldown_without_the_status_is_what_broke_it` — a
 *      reprodução: o mesmo link sem `status_id` traz a proposta aprovada.
 *      É o que dá mordida ao ponto 1.
 *   3. `test_a_seventh_pending_status_moves_the_counter_and_the_list_together`
 *      — a promessa do docblock do `ProposalStatus`: um sétimo estado
 *      pendente não pode fazer o contador e a lista discordarem.
 *
 * O QUE NÃO FIXA: o resto dos onze «Mais >>» do componente. Esses são
 * comparados contra os equivalentes do Pessoal em
 * tests/js/teamDashboardDrilldownLinks.test.mjs, que renderiza as duas árvores
 * e compara link a link — aqui só se atravessa a fronteira até à lista para o
 * cartão que estava partido.
 */
class TeamDashboardPendingDrilldownTest extends TestCase
{
    use RefreshDatabase;

    private User $ddj;
    private User $consultant;
    private User $grandchild;
    private User $stranger;

    /** Os dois estados pendentes semeados, por slug. */
    private array $pending = [];
    private ProposalStatus $approved;
    private ProposalStatus $refused;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'JuniorDistrictDirector', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        // DOIS estados pendentes, não um: «Pendentes» é um grupo, e um teste
        // com um único estado não distingue «filtra pelo grupo» de «filtra por
        // um id».
        $this->pending['insurance-pending-validation'] = $this->proposalStatus('insurance-pending-validation', 'Pendente de Validação');
        $this->pending['insurance-pending-payment'] = $this->proposalStatus('insurance-pending-payment', 'Pendente de Pagamento');
        $this->approved = $this->proposalStatus('insurance-approved', 'Aprovada');
        $this->refused = $this->proposalStatus('insurance-refused', 'Recusada');

        $this->ddj = $this->person('DDJ do drill-down', 'JuniorDistrictDirector');
        $this->consultant = $this->person('Consultor do DDJ', 'Consultant', $this->ddj);
        $this->grandchild = $this->person('Consultor do Consultor', 'Consultant', $this->consultant);
        $this->stranger = $this->person('Consultor alheio', 'Consultant');
    }

    private function proposalStatus(string $slug, string $name): ProposalStatus
    {
        $existing = ProposalStatus::where('slug', $slug)->first();

        if ($existing) {
            return $existing;
        }

        $status = new ProposalStatus();
        $status->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();

        return $status->refresh();
    }

    private function person(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function proposal(User $creator, ProposalStatus $status): Proposal
    {
        return Proposal::factory()->insurance()->create([
            'creator_id' => $creator->id,
            'proposal_status_id' => $status->id,
            // A meio do mês corrente: é esse o período por omissão dos dois
            // lados (contador e lista), e é esse que o link leva escrito.
            'created_at' => now()->startOfMonth()->addDays(3),
        ]);
    }

    /**
     * O argumento com que o componente chama `proposalsLink(...)` no cartão
     * «Pendentes» dos seguros, LIDO DO FICHEIRO.
     *
     * Porque é lido e não escrito aqui: se este teste trouxesse o `'pending'`
     * na mão, passaria a medir uma cópia da sua própria expectativa e ficaria
     * verde com o componente outra vez partido — que é exatamente o estado em
     * que o `main` estava. Assim, o que atravessa a fronteira até à lista é o
     * que o componente envia.
     *
     * @return string|null o argumento literal, ou null se a chamada for nua
     *                     (o defeito).
     */
    private function pendingArgumentShippedBy(string $component): ?string
    {
        $src = file_get_contents(base_path("resources/js/Components/Dashboard/{$component}.jsx"));
        $this->assertNotFalse($src, "{$component}.jsx não foi lido");

        // O cartão «Pendentes» dos seguros é o único com status="Pendentes"
        // seguido de `proposalsLink(` — o homónimo dos financiamentos aponta
        // para route("processes").
        $found = preg_match(
            '/status="Pendentes"(?:(?!status=").)*?plusHyperLinkRoute=\{proposalsLink\(([^)]*)\)\}/s',
            $src,
            $m
        );

        $this->assertSame(1, $found, "{$component}.jsx: cartão «Pendentes» com proposalsLink() não encontrado");

        $argument = trim($m[1]);

        return $argument === '' ? null : trim($argument, "'\"");
    }

    /**
     * Os parâmetros do «Mais >>» tal como o `Team.jsx` os monta: os ids que o
     * contador usou (`scope_ids`), as raízes do carrossel e o período — mais o
     * filtro de estado que o componente envia.
     */
    private function drilldownParams(array $resultados, ?string $statusArgument): array
    {
        $params = [
            'user_ids' => implode(',', $resultados['team']['scope_ids']),
            'team_roots' => implode(',', $resultados['team']['roots']),
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ];

        if ($statusArgument !== null) {
            $params['status_id'] = $statusArgument;
        }

        return $params;
    }

    private function teamPayload(User $viewer): array
    {
        $payload = null;

        $this->actingAs($viewer)->get(route('dashboard.team'))
            ->assertInertia(function (Assert $page) use (&$payload) {
                $payload = $page->toArray()['props']['resultados'];
            });

        return $payload;
    }

    /** Os ids das propostas que a lista de revisão devolveu. */
    private function listedProposalIds(User $viewer, array $params): array
    {
        $ids = [];

        $this->actingAs($viewer)->get(route('proposal.review', $params))
            ->assertInertia(function (Assert $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['proposals'])->pluck('id')->sort()->values()->all();
            });

        return $ids;
    }

    /**
     * A propriedade: o cartão conta N e o «Mais >>» abre exatamente esses N.
     *
     * Não «o URL tem status_id=pending» — esse passaria mesmo que o contador
     * mudasse de significado por baixo. O que se compara são os ids: os que o
     * contador incluiu e os que a lista devolveu.
     */
    public function test_the_equipa_pendentes_drilldown_opens_exactly_the_counted_set(): void
    {
        // Dois pendentes, em estados pendentes DIFERENTES e em dois níveis da
        // hierarquia do DDJ (o contador cobre a subárvore).
        $pendingA = $this->proposal($this->consultant, $this->pending['insurance-pending-validation']);
        $pendingB = $this->proposal($this->grandchild, $this->pending['insurance-pending-payment']);

        // O ruído: no mesmo período e nas mesmas pessoas, mas não pendentes.
        // É isto que o link nu trazia a mais.
        $this->proposal($this->consultant, $this->approved);
        $this->proposal($this->grandchild, $this->refused);

        // E alguém de fora, que não pode aparecer em nenhum dos dois lados.
        $this->proposal($this->stranger, $this->pending['insurance-pending-validation']);

        $resultados = $this->teamPayload($this->ddj);

        $counted = [$pendingA->id, $pendingB->id];
        sort($counted);

        $this->assertSame(
            count($counted),
            $resultados['proposals_insurance']['pendentes'],
            'o contador «Pendentes» do separador Equipa não conta os seis estados pendentes da subárvore'
        );

        // O DDJ vê a subárvore inteira também na lista, por isso contador e
        // lista partilham o âmbito — a única coisa que os pode separar aqui é
        // o filtro de estado.
        $this->assertFalse(
            $resultados['team']['drilldown_limited'],
            'âmbito do drill-down estreitado: este teste deixaria de medir o filtro de estado'
        );

        $listed = $this->listedProposalIds(
            $this->ddj,
            $this->drilldownParams($resultados, $this->pendingArgumentShippedBy('Team'))
        );

        $this->assertSame(
            $counted,
            $listed,
            'o «Mais >>» de «Pendentes» não abre o conjunto que o cartão contou'
        );
    }

    /**
     * LF-100264 — a âncora para o Diretor de Equipa: o número do cartão é o
     * número da lista do «Mais >>».
     *
     * Um DE com C1 abaixo e C2 abaixo de C1. O contador sempre contou a
     * subárvore; a lista intersectava com getTeamMembers(), que para um DE são
     * só os diretos, e o C2 caía fora (56 contra 27 na validação em browser).
     * Decisão do André (20/10): para VER, a equipa do DE é a estrutura toda.
     * Comparam-se ids, não só contagens, e com ruído (aprovada, alheio) para a
     * igualdade não ser a de dois conjuntos vazios.
     */
    public function test_a_team_directors_card_and_its_list_count_the_same_two_levels(): void
    {
        $de = $this->person('DE da âncora', 'TeamDirector');
        $c1 = $this->person('C1 da âncora', 'Consultant', $de);
        $c2 = $this->person('C2 da âncora', 'Consultant', $c1);

        $pendingC1 = $this->proposal($c1, $this->pending['insurance-pending-validation']);
        $pendingC2 = $this->proposal($c2, $this->pending['insurance-pending-payment']);
        $this->proposal($c2, $this->approved);
        $this->proposal($this->stranger, $this->pending['insurance-pending-validation']);

        $resultados = $this->teamPayload($de);

        $counted = [$pendingC1->id, $pendingC2->id];
        sort($counted);

        $this->assertContains($c2->id, $resultados['team']['scope_ids'], 'o cartão já não chega ao C2');
        $this->assertSame(2, $resultados['proposals_insurance']['pendentes']);
        $this->assertFalse($resultados['team']['drilldown_limited'], 'o separador ainda avisa que a lista vem mais curta');

        $listed = $this->listedProposalIds(
            $de,
            $this->drilldownParams($resultados, $this->pendingArgumentShippedBy('Team'))
        );

        $this->assertSame(
            $counted,
            $listed,
            'o «Mais >>» do DE não abre o que o cartão contou (o C2 de 2.º nível cai fora?)'
        );
    }

    /**
     * A reprodução, e a mordida do teste acima: o MESMO link sem `status_id`
     * traz a proposta aprovada, que o cartão (com razão) não contou.
     *
     * Este caso não depende do componente — descreve o que o servidor faz com
     * um link sem filtro —, por isso continua a passar depois da correção e
     * continua a explicar porque é que o parâmetro tem de lá estar.
     */
    public function test_a_drilldown_without_the_status_is_what_broke_it(): void
    {
        $pending = $this->proposal($this->consultant, $this->pending['insurance-pending-validation']);
        $approved = $this->proposal($this->consultant, $this->approved);

        $resultados = $this->teamPayload($this->ddj);

        $this->assertSame(1, $resultados['proposals_insurance']['pendentes']);

        $bare = $this->listedProposalIds($this->ddj, $this->drilldownParams($resultados, null));
        $filtered = $this->listedProposalIds($this->ddj, $this->drilldownParams($resultados, 'pending'));

        $expectedBare = [$pending->id, $approved->id];
        sort($expectedBare);

        $this->assertSame($expectedBare, $bare, 'sem status_id a lista devia trazer também a aprovada');
        $this->assertSame([$pending->id], $filtered, 'com status_id=pending a lista devia trazer só a pendente');
        $this->assertNotSame($bare, $filtered, 'se os dois links dessem o mesmo, este ficheiro não mediria nada');
    }

    /**
     * A promessa do docblock de `ProposalStatus`: «um sétimo estado pendente
     * adicionado mais tarde não pode fazê-los discordar».
     *
     * Contador e lista têm de o apanhar os dois — é essa a razão de o sentinela
     * existir em vez de o link enumerar ids.
     */
    public function test_a_seventh_pending_status_moves_the_counter_and_the_list_together(): void
    {
        $seventh = $this->proposalStatus('insurance-pending-seventh', 'Pendente de Sétimo Motivo');
        $proposal = $this->proposal($this->consultant, $seventh);

        $resultados = $this->teamPayload($this->ddj);

        $this->assertSame(
            1,
            $resultados['proposals_insurance']['pendentes'],
            'o contador ignorou um estado com o prefixo de pendente'
        );

        $this->assertSame(
            [$proposal->id],
            $this->listedProposalIds($this->ddj, $this->drilldownParams($resultados, 'pending')),
            'a lista ignorou um estado com o prefixo de pendente'
        );
    }
}
