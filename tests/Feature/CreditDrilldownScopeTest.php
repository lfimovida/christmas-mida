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
 * LF-1374 — os «Mais >>» dos contadores de CRÉDITO abrem o conjunto que o
 * cartão contou.
 *
 * Dois defeitos da mesma família do cartão «Pendentes» dos seguros, ambos no
 * bloco «Intermediação».
 *
 * F2 — o «Mais >>» de «Pendentes» não levava NINGUÉM. `Team.jsx` e
 *      `Personal.jsx` chamavam `route("processes")` nu, enquanto os cinco
 *      irmãos do mesmo bloco passam pelo `creditLink(...)`, que leva
 *      `consultant_ids`. Como Diretora de Equipa em `/painel/equipa`, cartão a
 *      4 e quadro a 6: os dois a mais são os processos DA PRÓPRIA diretora,
 *      que o separador Equipa exclui de propósito. No Pessoal da mesma pessoa,
 *      cartão a 2 e quadro a 4.
 *
 *      E o defeito era mais fundo do que o link: o
 *      `ProcessManagementController::index()` não recebia sequer a `Request`,
 *      por isso o quadro não podia honrar o narrowing NEM QUE o link o
 *      levasse — os `consultant_ids` só eram lidos no
 *      `getProposalsWithSearch()`, por onde o quadro não passa. Medido: com os
 *      parâmetros no URL, o quadro continuava a responder 6. Corrigem-se os
 *      dois lados.
 *
 * F1 — os «Mais >>» de crédito de um Coordenador Nacional abriam um quadro
 *      vazio. Os links levam `scope=network&network_role=<Papel>`; o
 *      `ProposalsController` implementa esse contrato (`networkScopeIds`), e é
 *      por isso que os links de SEGUROS dos mesmos separadores passam. O
 *      `ProcessManagementController` não tinha uma única ocorrência de
 *      `networkScopeIds` nem de `network_role`: ignorava os dois em silêncio.
 *
 *      O contraste é o que fazia disto um achado e não um artefacto de dados:
 *      MESMO utilizador, MESMOS parâmetros, MESMA página — um controlador
 *      honrava-os, o outro não. O marcador passa a ser lido também aqui.
 *
 *      O que NÃO se corrige, e fica preso num teste próprio: para um
 *      Coordenador Nacional o âmbito de papel do crédito continua a ser a
 *      subárvore, não a empresa, por isso a lista continua mais curta do que um
 *      contador de rede. Isso é o LF-100236 (branch `task15`) — uma decisão de
 *      visibilidade que viaja com os seus guards de documentos, e da qual não
 *      pode sair metade daqui.
 */
class CreditDrilldownScopeTest extends TestCase
{
    use RefreshDatabase;

    /** Uma fase aberta qualquer: nenhuma das quatro terminais. */
    private const OPEN_STAGE = 'Documentos Aprovados';

    private User $de;
    private User $consultantA;
    private User $consultantB;

    private User $nc;
    /** Consultor sem qualquer ligação ao Coordenador Nacional. */
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'NationalCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
            [2, 'funding-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug,
                    'name' => $name,
                    'business_sector_id' => $sector,
                ])->save();
            }
        }

        $this->de = $this->person('Diretora de Equipa', 'TeamDirector');
        $this->consultantA = $this->person('Consultor A', 'Consultant', $this->de);
        $this->consultantB = $this->person('Consultora B', 'Consultant', $this->de);

        $this->nc = $this->person('Coordenadora Nacional', 'NationalCoordinator');
        $this->outsider = $this->person('Consultor Sem Chefia', 'Consultant');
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

    private function creditProcess(User $owner, string $stage = self::OPEN_STAGE): Proposal
    {
        return Proposal::factory()->credit()->stage($stage)->create([
            'creator_id' => $owner->id,
        ]);
    }

    private function props(User $viewer, string $route, array $query = []): array
    {
        $payload = [];

        $this->actingAs($viewer)->get(route($route, $query))
            ->assertInertia(function (Assert $page) use (&$payload) {
                $payload = $page->toArray()['props'];
            });

        return $payload;
    }

    /** Quantos processos o quadro `/processos` mostra, somando as suas colunas. */
    private function boardTotal(array $props): int
    {
        $active = collect($props['stages'] ?? [])->sum('count');
        $completed = collect($props['completed'] ?? [])->sum();

        return (int) $active + (int) $completed;
    }

    // ------------------------------------------------------------------
    // F2 — «Pendentes» (crédito) não leva ninguém
    // ------------------------------------------------------------------

    /**
     * Separador Equipa de um Diretor de Equipa: o cartão conta a equipa, o
     * quadro mostra a equipa MAIS o próprio diretor.
     *
     * Reproduz o 4 contra 6 visto em dev. A propriedade que fica presa é a
     * mesma de sempre — o cartão conta N e o «Mais >>» abre N — e não «o URL
     * tem consultant_ids».
     */
    public function test_the_equipa_pendentes_board_shows_more_than_the_card_counted(): void
    {
        // Quatro da equipa…
        $this->creditProcess($this->consultantA);
        $this->creditProcess($this->consultantA);
        $this->creditProcess($this->consultantB);
        $this->creditProcess($this->consultantB);
        // …e dois do próprio diretor, que o separador Equipa não conta.
        $this->creditProcess($this->de);
        $this->creditProcess($this->de);

        $resultados = $this->props($this->de, 'dashboard.team')['resultados'];

        $this->assertSame(
            4,
            $resultados['proposals_funding']['pendentes'],
            'o cartão «Pendentes» da Intermediação devia contar só a equipa'
        );

        $scopeIds = $resultados['team']['scope_ids'];
        $this->assertNotContains(
            $this->de->id,
            $scopeIds,
            'o separador Equipa de um DE não inclui o próprio: se passar a incluir, este teste deixa de medir o defeito'
        );

        // O link tal como o componente o monta hoje: `route("processes")`, nu.
        $bare = $this->boardTotal($this->props($this->de, 'processes'));

        // E o mesmo destino com as pessoas que o contador usou — o que os
        // outros cinco contadores do bloco já enviam.
        $scoped = $this->boardTotal($this->props($this->de, 'processes', [
            'consultant_ids' => implode(',', $scopeIds),
            'team_roots' => implode(',', $resultados['team']['roots']),
        ]));

        $this->assertSame(
            4,
            $scoped,
            'com as pessoas do contador, o quadro tem de mostrar exatamente o que o cartão contou'
        );

        // E a mordida: sem as pessoas, o quadro é outro conjunto. Era este o
        // quadro que o «Mais >>» abria — 6 sobre um cartão de 4.
        $this->assertSame(
            6,
            $bare,
            'o quadro sem narrowing devia continuar a ser o universo do papel; '
            . 'se passar a coincidir com o cartão, este teste deixa de medir nada'
        );
    }

    /**
     * Separador Pessoal do MESMO diretor: o cartão conta só os processos dele,
     * o quadro mostra os da equipa toda.
     *
     * O mesmo defeito na outra aba — o `Personal.jsx` também manda
     * `route("processes")` nu. Para um consultor isto não se nota (o
     * `getFilteredProposalsQuery()` já o fecha em si próprio); para quem tem
     * equipa, nota-se sempre.
     */
    public function test_the_pessoal_pendentes_board_shows_more_than_the_card_counted(): void
    {
        $this->creditProcess($this->de);
        $this->creditProcess($this->de);
        $this->creditProcess($this->consultantA);
        $this->creditProcess($this->consultantB);

        $resultados = $this->props($this->de, 'dashboard')['resultados'];

        $this->assertSame(
            2,
            $resultados['proposals_funding']['pendentes'],
            'o cartão «Pendentes» do Pessoal conta só o próprio'
        );

        $bare = $this->boardTotal($this->props($this->de, 'processes'));
        $scoped = $this->boardTotal($this->props($this->de, 'processes', [
            'consultant_id' => $resultados['viewer_id'],
        ]));

        $this->assertSame(2, $scoped, 'com o consultant_id do contador, o quadro tem de mostrar 2');
        $this->assertSame(
            4,
            $bare,
            'o quadro sem narrowing é o universo do papel — a equipa toda do diretor'
        );
    }

    // ------------------------------------------------------------------
    // F1 — o contrato `scope=network` só existia de um dos lados
    // ------------------------------------------------------------------

    /**
     * O marcador de rede passa a ser LIDO pelo lado do crédito.
     *
     * O achado era o contraste: mesmo utilizador, mesmos parâmetros, mesma
     * página — o `ProposalsController` honrava `scope=network&network_role=…`
     * e o `ProcessManagementController` não tinha uma única ocorrência de
     * nenhum dos dois, caindo no `getTeamMembers()` em silêncio.
     *
     * A prova de que agora é lido não é o número final: é o marcador MUDAR a
     * resposta. Por isso o coordenador leva mesmo uma subárvore — um consultor
     * e uma diretora de equipa, cada um com o seu processo. Sem marcador vê os
     * dois; com `network_role=Consultant` vê um, porque o contador de que o
     * link parte é «os consultores da rede», não «toda a gente abaixo de mim».
     * Um teste que só medisse o vazio do QA não distinguiria «lido» de
     * «ignorado».
     */
    public function test_the_credit_board_now_reads_the_network_marker(): void
    {
        $subordinateConsultant = $this->person('Consultor do Coordenador', 'Consultant', $this->nc);
        $subordinateDirector = $this->person('Diretora do Coordenador', 'TeamDirector', $this->nc);

        $this->creditProcess($subordinateConsultant);
        $this->creditProcess($subordinateDirector);

        $network = ['scope' => 'network', 'network_role' => 'Consultant'];

        $withoutMarker = $this->boardTotal($this->props($this->nc, 'processes'));
        $withMarker = $this->boardTotal($this->props($this->nc, 'processes', $network));

        $this->assertSame(2, $withoutMarker, 'sem marcador, o quadro é a subárvore inteira do coordenador');
        $this->assertSame(
            1,
            $withMarker,
            'com o marcador, o quadro tem de estreitar aos consultores — se responder o mesmo que sem ele, voltou a ser ignorado'
        );

        // E o marcador NÃO é uma permissão: para quem não lê a rede, resolve a
        // «sem restrição» e a página fica exatamente como estava.
        $this->creditProcess($this->consultantA);

        $this->assertSame(
            $this->boardTotal($this->props($this->de, 'processes')),
            $this->boardTotal($this->props($this->de, 'processes', $network)),
            'um Diretor de Equipa não lê a rede: o marcador tem de ser inerte para ele'
        );
    }

    /**
     * O QUE CONTINUA POR FAZER, escrito aqui para não se perder: o contador de
     * rede conta a empresa e a lista de crédito continua a ser a subárvore.
     *
     * O contraste com os seguros está no mesmo teste de propósito. A página de
     * revisão de seguros trata o Coordenador Nacional como o Coordinator (vê a
     * empresa toda desde o #340), por isso lá o marcador basta. No crédito o
     * `getFilteredProposalsQuery()` mete-o no ramo da subárvore, e é POR ISSO
     * que a lista fica curta — não por o parâmetro ser ignorado, que já não é.
     *
     * Alargar o crédito a toda a empresa para os coordenadores é uma decisão de
     * visibilidade, não um acerto de ecrã: é o LF-100236 (branch `task15`), que
     * traz também os guards dos documentos. Metade dela não pode sair daqui.
     *
     * Este teste PRENDE a diferença para que, no dia em que o LF-100236 entrar,
     * falhe e obrigue a atualizar a expectativa — em vez de a lacuna ficar a
     * viver em silêncio outra vez.
     */
    public function test_the_network_counter_still_outruns_the_credit_list_until_lf_100236(): void
    {
        $insurance = Proposal::factory()->insurance()->create([
            'creator_id' => $this->outsider->id,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->value('id'),
            'created_at' => now()->startOfMonth()->addDays(3),
        ]);
        $this->creditProcess($this->outsider);

        $resultados = $this->props($this->nc, 'dashboard.cs')['resultados'];

        $this->assertContains(
            $this->outsider->id,
            $resultados['team']['scope_ids'],
            'o separador C\'S conta todos os consultores da empresa'
        );
        $this->assertSame(1, $resultados['proposals_funding']['pendentes'], 'e o cartão de crédito conta-o');

        $network = ['scope' => 'network', 'network_role' => 'Consultant'];

        // SEGUROS — a linha de base: o mesmo marcador chega para ver a proposta
        // de quem está fora da subárvore.
        $insuranceIds = collect($this->props($this->nc, 'proposal.review', $network + [
            'status_id' => ProposalStatus::PENDING_FILTER_VALUE,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ])['proposals'])->pluck('id')->all();

        $this->assertSame([$insurance->id], $insuranceIds, 'o lado dos seguros vê a empresa toda');

        // CRÉDITO — o marcador é lido, mas o âmbito do papel é a subárvore.
        $this->assertSame(
            0,
            $this->boardTotal($this->props($this->nc, 'processes', $network)),
            'se isto deixar de ser 0, o LF-100236 entrou: atualizar esta expectativa e o comentário do creditLink()'
        );
    }
}
