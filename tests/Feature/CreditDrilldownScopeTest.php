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

    /**
     * Os ids que a lista de uma etapa devolve — o quadro só manda contagens,
     * e há afirmações que só se fazem com ids.
     */
    private function stageProposalIds(User $viewer, array $query = [], string $stage = self::OPEN_STAGE): array
    {
        $props = $this->props($viewer, 'process.stage', $query + ['stage' => $stage]);

        return collect($props['proposals'] ?? [])->pluck('id')->sort()->values()->all();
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

        // E um da equipa FORA do período por omissão. O contador passa pelo
        // applyDateRange (mês atual) e o creditLink larga o período de propósito
        // (decisão de 5 de agosto), por isso o quadro mostra-o e o cartão não.
        // Sem esta linha os dois lados usariam a mesma data e o teste não
        // distinguia «as pessoas certas» de «o mesmo número» — e a única
        // divergência que sobra, que é o período e SÓ o período, ficava por
        // afirmar.
        $stale = $this->creditProcess($this->consultantA);
        $stale->forceFill(['created_at' => now()->subMonths(3)])->save();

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

        // 4 do mês + 1 de há três meses: as PESSOAS são exatamente as do
        // contador, e a única diferença que sobra é o período.
        $this->assertSame(
            5,
            $scoped,
            'com as pessoas do contador, o quadro tem de mostrar os processos dessas pessoas e de mais ninguém'
        );

        // E a mordida: sem as pessoas, o quadro é outro conjunto. Era este o
        // quadro que o «Mais >>» abria — os processos do próprio diretor a mais.
        $this->assertSame(
            7,
            $bare,
            'o quadro sem narrowing devia continuar a ser o universo do papel; '
            . 'se passar a coincidir com o estreitado, este teste deixa de medir nada'
        );

        // Dito com os ids, porque é a afirmação que interessa: a diferença
        // entre o que o cartão contou e o que o link abre é SÓ o período — as
        // pessoas são exatamente as mesmas, e o processo de há três meses é a
        // única coisa a mais.
        $listed = $this->stageProposalIds($this->de, [
            'consultant_ids' => implode(',', $scopeIds),
        ]);

        $this->assertContains($stale->id, $listed, 'o processo fora do mês está na lista, porque o link não leva período');
        $this->assertSame(
            5,
            count($listed),
            'e mais nada: nenhum processo do próprio diretor entrou'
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
     *
     * SOZINHO NÃO CHEGA, e é de propósito: afirma 0, e 0 também seria a
     * resposta se o `networkScopeIds()` voltasse a devolver null, isto é, se o
     * marcador voltasse a ser ignorado. Quem distingue «lido» de «ignorado» é o
     * `test_the_credit_board_now_reads_the_network_marker`. Os dois andam a par
     * — não apagar um a pensar que o outro cobre os dois casos.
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
        // de quem está fora da subárvore (LF-1503 devolveu a lista ao Nacional).
        $insuranceIds = collect($this->props($this->nc, 'proposal.review', $network + [
            'status_id' => ProposalStatus::PENDING_FILTER_VALUE,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ])['proposals'])->pluck('id')->all();

        $this->assertSame([$insurance->id], $insuranceIds, 'o lado dos seguros vê a empresa toda');

        // CRÉDITO — o marcador é lido, mas o âmbito do papel é a subárvore.
        $board = $this->props($this->nc, 'processes', $network);

        $this->assertSame(
            0,
            $this->boardTotal($board),
            'se isto deixar de ser 0, o LF-100236 entrou: acrescentar NationalCoordinator a '
            . 'ProcessManagementController::SEES_EVERY_PROCESS_ROLES é a mudança que o faz, e traz '
            . 'consigo o canViewProposalDocuments(). Atualizar esta expectativa, a etiqueta do chip '
            . 'afirmada logo abaixo e o comentário do creditLink() no Team.jsx.'
        );

        // AS DUAS METADES NUM SÓ TESTE, de propósito.
        //
        // O chip da lacuna e a contagem da lacuna dependem os dois do
        // SEES_EVERY_PROCESS_ROLES, mas por caminhos diferentes. Afirmados em
        // testes separados, uma resolução de conflito com o `task15` que
        // voltasse a pôr o array em linha — deixando a constante com os quatro
        // papéis — punha só este número vermelho, enquanto o teste do chip
        // continuava VERDE a afirmar a frase da lacuna. O chip ficava preso
        // para sempre a dizer que a lista é só da estrutura, numa instalação em
        // que já não é, e nada ficava vermelho por isso.
        //
        // Juntos, as duas metades não podem ser resolvidas em separado.
        $this->assertSame(
            'consultores da rede L&F',
            $board['activeFilters']['team']['label'],
            'enquanto a lacuna existir, o chip tem de ser o da lacuna — e quando ela fechar, '
            . 'este assert cai ao mesmo tempo que o de cima'
        );
    }

    // ------------------------------------------------------------------
    // O chip: o estreitamento tem de ser visível, verdadeiro e reversível
    // ------------------------------------------------------------------

    /**
     * No caminho do marcador o chip NÃO enumera a rede.
     *
     * A primeira versão desta funcionalidade chamava aqui o `networkScopeIds()`
     * e produzia uma etiqueta com a contagem de TODOS os consultores da empresa
     * — em produção, 378 — por cima de um quadro a 0, porque o âmbito de
     * crédito de um Coordenador Nacional continua a ser a subárvore. A lacuna
     * do LF-100236 passava de invisível a afirmada em voz alta e errada, que é
     * pior do que o silêncio que o chip veio corrigir. Também carregava 378
     * utilizadores e mandava os 378 nomes nas props.
     *
     * Enquanto o marcador nomear mais gente do que o âmbito alcança, o chip diz
     * o conjunto sem contagem e diz que a lista é mais curta do que o contador.
     */
    public function test_the_network_chip_does_not_claim_a_set_the_board_cannot_show(): void
    {
        $this->creditProcess($this->outsider);

        $filters = $this->props($this->nc, 'processes', [
            'scope' => 'network',
            'network_role' => 'Consultant',
        ])['activeFilters'];

        $this->assertNotNull($filters['team'], 'o estreitamento tem de continuar visível');
        $this->assertSame('consultores da rede L&F', $filters['team']['label']);
        $this->assertSame([], $filters['team']['names'], 'não se mandam os nomes de toda a rede nas props');
        // O que o chip tem de dizer é o MECANISMO — porquê está no teste
        // seguinte, que é o caso em que uma comparação de tamanhos seria falsa.
        $this->assertStringContainsString(
            'da tua estrutura',
            $filters['team']['note'],
            'o chip tem de dizer de que conjunto é esta lista'
        );
        $this->assertStringContainsString(
            'não os da rede toda',
            $filters['team']['note'],
            'e de que conjunto não é — é essa a lacuna do LF-100236'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\d/',
            $filters['team']['label'],
            'uma contagem aqui seria a contagem da rede, não a do que o quadro mostra'
        );
    }

    /**
     * A frase do chip diz o MECANISMO, e por isso é verdade também com a
     * subárvore povoada — que é o caso em que a anterior era falsa.
     *
     * A primeira frase escrita aqui foi «esta lista é mais curta do que o
     * contador do dashboard», e é falsa exatamente no caso que ela existe para
     * cobrir. A comparação tem DUAS variáveis por baixo: as pessoas (subárvore
     * vs rede) E o período — o contador passa pelo applyDateRange do mês
     * corrente, o quadro não tem filtro de data (decisão de 5 de agosto). Com
     * processos com mais de um mês, que é o caso normal de um processo de
     * crédito, a segunda inverte a primeira.
     *
     * Este teste mede as duas formas. O teste anterior usa a subárvore VAZIA,
     * que é o único caso em que a comparação calhava ser verdadeira — pregar a
     * frase só nessa forma era pregá-la onde ela não podia falhar.
     */
    public function test_the_network_chip_says_the_mechanism_so_it_holds_with_a_populated_subtree(): void
    {
        $mine = $this->person('Consultor do Coordenador', 'Consultant', $this->nc);

        // Um do mês (que o contador conta) e dois antigos (que o contador não
        // conta e o quadro mostra à mesma).
        $this->creditProcess($mine);
        foreach ([1, 2] as $i) {
            $old = $this->creditProcess($mine);
            $old->forceFill(['created_at' => now()->subMonths($i + 1)])->save();
        }

        // E alguém de fora da subárvore, para o «não os da rede toda» ter
        // conteúdo.
        $this->creditProcess($this->outsider);

        $network = ['scope' => 'network', 'network_role' => 'Consultant'];

        $counter = $this->props($this->nc, 'dashboard.cs')['resultados']['proposals_funding']['pendentes'];
        $board = $this->props($this->nc, 'processes', $network);

        // A MEDIÇÃO que derrubou a frase antiga: contador 2, quadro 3. A lista
        // é MAIS LONGA do que o contador, não mais curta.
        $this->assertSame(2, $counter, 'o contador conta a rede, no mês corrente');
        $this->assertSame(3, $this->boardTotal($board), 'o quadro mostra a subárvore, sem limite de data');
        $this->assertGreaterThan(
            $counter,
            $this->boardTotal($board),
            'é este o caso em que dizer «mais curta do que o contador» seria mentira'
        );

        $note = $board['activeFilters']['team']['note'];

        // A frase é a mesma nas duas formas, porque descreve o que a query fez
        // em vez de prever o número que sai.
        $this->assertStringContainsString('da tua estrutura', $note);
        $this->assertStringContainsString('não os da rede toda', $note);
        $this->assertStringNotContainsStringIgnoringCase(
            'mais curta',
            $note,
            'uma comparação de tamanhos aqui depende do período e inverte-se sozinha'
        );
        $this->assertStringNotContainsStringIgnoringCase('contador', $note);
    }

    /**
     * As chaves que um corpo de método PHP lê do `$request`, em qualquer das
     * formas em que as pode ler (LF-100292): aspas simples OU duplas, os
     * acessores `input`/`filled`/`query`/`get`/`string`/`integer`/`boolean`/
     * `float`/`date`/`has`, e o acesso por propriedade (`$request->consultant_id`).
     *
     * A regex original só via aspas simples e três acessores: uma chave lida de
     * outra maneira era invisível ao teste, e uma chave invisível passa sem que
     * ninguém a acrescente do lado do cliente.
     *
     * @return list<string>
     */
    private function requestKeysRead(string $body): array
    {
        $accessors = 'input|filled|query|get|string|integer|boolean|float|date|has';

        preg_match_all(
            "/\\\$request->(?:(?:{$accessors})\\((['\"])([^'\"]+)\\1|([a-z_][a-z0-9_]*)\\b(?!\\())/i",
            $body,
            $matches,
            PREG_SET_ORDER
        );

        return array_values(array_unique(array_map(
            fn (array $m) => ($m[2] ?? '') !== '' ? $m[2] : $m[3],
            $matches
        )));
    }

    /**
     * A rede do teste de chaves tem de ver TODAS as formas de leitura; senão a
     * igualdade de listas abaixo mede só o que está perto da forma antiga.
     */
    public function test_the_request_key_extraction_sees_every_way_of_reading_a_key(): void
    {
        $body = <<<'PHP'
            $a = $request->input('single_quoted');
            $b = $request->filled("double_quoted");
            $c = $request->query('from_query');
            $d = $request->get("via_get");
            $e = $request->string('via_string');
            $f = $request->boolean("via_boolean");
            $g = $request->consultant_group;
            $h = $request->user();
            $i = $request->route('not_a_query_key_but_a_known_accessor_miss');
        PHP;

        $keys = $this->requestKeysRead($body);
        sort($keys);

        $this->assertSame(
            ['consultant_group', 'double_quoted', 'from_query', 'single_quoted', 'via_boolean', 'via_get', 'via_string'],
            $keys,
            'uma leitura nova com aspas duplas, get/string ou por propriedade tem de aparecer'
        );
    }

    /**
     * As chaves que estreitam do lado do servidor e as que o cliente transporta
     * e limpa são a MESMA lista.
     *
     * Do lado do JS as duas já estão presas uma à outra (o `ActiveListFilters`
     * deriva as suas do `CREDIT_SCOPE_KEYS`). A terceira — o que este
     * controlador de facto lê — não estava presa a nada: acrescentar amanhã uma
     * sexta chave de estreitamento em PHP deixava todos os testes JS verdes e
     * fazia o clique seguinte deitá-la fora, que é o defeito original
     * restaurado em silêncio.
     *
     * Lê-se o ficheiro JS de propósito, em vez de reescrever a lista aqui: uma
     * quarta cópia seria mais uma coisa a divergir.
     */
    public function test_the_server_narrowing_keys_are_the_ones_the_client_carries(): void
    {
        $js = file_get_contents(base_path('resources/js/lib/creditListScope.js'));
        $this->assertNotFalse($js);

        $this->assertSame(
            1,
            preg_match('/export const CREDIT_SCOPE_KEYS = \\[(.*?)\\];/s', $js, $m),
            'CREDIT_SCOPE_KEYS não encontrada em resources/js/lib/creditListScope.js'
        );

        preg_match_all('/"([^"]+)"/', $m[1], $found);
        $carried = $found[1];
        sort($carried);

        $php = file_get_contents(base_path('app/Http/Controllers/ProcessManagementController.php'));
        $this->assertNotFalse($php);

        // Os três métodos que leem chaves de âmbito do request: os dois que
        // estreitam e o que descreve o estreitamento no ecrã. Uma chave lida
        // fora destes não é uma chave de âmbito.
        $read = [];

        foreach (['narrowingIds', 'networkMarkerRole', 'activeListFilters'] as $method) {
            $start = strpos($php, "function {$method}(");
            $this->assertNotFalse($start, "método {$method}() não encontrado");

            $next = strpos($php, "\n    private function ", $start + 1);
            $body = substr($php, $start, $next === false ? null : $next - $start);

            $read = array_merge($read, $this->requestKeysRead($body));
        }

        $read = array_values(array_unique($read));
        sort($read);

        $this->assertSame(
            $carried,
            $read,
            'o servidor estreita por uma lista de chaves e o cliente transporta outra: '
            . 'a que sobrar de um dos lados é um filtro que o clique seguinte deita fora, '
            . 'ou um ✕ que não limpa nada'
        );
    }

    /**
     * O ✕ do chip desfaz mesmo o estreitamento do marcador.
     *
     * O `clear()` apagava só `consultant_ids` e `team_roots`, e no caminho do
     * marcador nenhum dos dois está no URL: o «undo» reconstruía a mesma página
     * — mesmo chip, mesmo total, nada desfeito. É a armadilha que o próprio
     * `activeListFilters()` documenta ao esconder o chip do consultor: um ✕ que
     * não muda nada diz ao leitor que há mais por trás do que há.
     *
     * Este teste mede o lado do servidor da mesma propriedade: sem as chaves do
     * chip, o quadro deixa de estar estreitado. O lado do cliente deixou de
     * poder divergir — o `ActiveListFilters` importa a lista de chaves do
     * `creditListScope` em vez de a reescrever.
     */
    public function test_clearing_the_chip_keys_undoes_the_network_narrowing(): void
    {
        $subordinateConsultant = $this->person('Consultor do Coordenador', 'Consultant', $this->nc);
        $subordinateDirector = $this->person('Diretora do Coordenador', 'TeamDirector', $this->nc);

        $this->creditProcess($subordinateConsultant);
        $this->creditProcess($subordinateDirector);

        $narrowed = $this->boardTotal($this->props($this->nc, 'processes', [
            'scope' => 'network',
            'network_role' => 'Consultant',
        ]));

        // Exatamente o que o ✕ faz: o mesmo URL sem as chaves do chip.
        $cleared = $this->boardTotal($this->props($this->nc, 'processes'));

        $this->assertSame(1, $narrowed);
        $this->assertSame(
            2,
            $cleared,
            'limpar as chaves do chip tem de devolver o quadro por inteiro; se der o mesmo, o ✕ é inerte'
        );
    }

    /**
     * Um `network_role` que não é uma string não pode ser um 500.
     *
     * `?network_role[]=Consultant` chega como array; um `(string)` em cima
     * levanta «Array to string conversion» e transforma um URL escrito à mão
     * num erro 500 para qualquer utilizador autenticado — bug nosso no
     * GlitchTip, não dele. O lado dos seguros tem este teste desde o #340
     * (NationalCoordinatorDashboardNumbersTest); a cópia do crédito não tinha, e
     * o comentário que explica o cuidado já tinha divergido entre os dois.
     */
    public function test_a_malformed_network_marker_is_inert_and_not_a_500(): void
    {
        // Um consultor E um não-consultor na subárvore (LF-100292): com só o
        // consultor, honrar o marcador ou ignorá-lo dava 1 nos dois casos e a
        // metade «inerte» não discriminava nada.
        $this->creditProcess($this->person('Consultor do Coordenador', 'Consultant', $this->nc));
        $this->creditProcess($this->person('Diretora do Coordenador', 'TeamDirector', $this->nc));

        $plain = $this->boardTotal($this->props($this->nc, 'processes'));

        // O fixture tem de poder distinguir: o marcador VÁLIDO estreita.
        $this->assertSame(2, $plain);
        $this->assertSame(1, $this->boardTotal($this->props($this->nc, 'processes', [
            'scope' => 'network',
            'network_role' => 'Consultant',
        ])), 'sem isto, «inerte» seria indistinguível de «honrado»');

        foreach ([
            ['scope' => 'network', 'network_role' => ['Consultant']],
            ['scope' => 'network', 'network_role' => 'CEO'],
            ['scope' => 'network'],
            ['scope' => 'equipa', 'network_role' => 'Consultant'],
        ] as $query) {
            $this->assertSame(
                $plain,
                $this->boardTotal($this->props($this->nc, 'processes', $query)),
                'um marcador malformado tem de ser inerte: ' . json_encode($query)
            );
        }
    }

    /**
     * O quadro estreitado não larga o estreitamento ao primeiro clique.
     *
     * Medido antes: `/processos?consultant_ids=A,B` mostrava a coluna a 4 e
     * abria uma lista de 6, com o chip no ecrã a afirmar um filtro ativo. As
     * navegações internas eram `route(...)` nus, que reconstroem o URL pelo
     * nome da rota e deitam fora a query string. É o mesmo defeito do cartão
     * «Pendentes» uma interação mais tarde, e pior: aqui o ecrã AFIRMA o filtro
     * que o clique descarta.
     *
     * A correção é do lado do cliente (o helper `creditRoute`), por isso o que
     * se prende aqui é a outra metade — que o destino honra o estreitamento
     * quando ele chega. Sem esta metade, levar os parâmetros não serviria de
     * nada; foi exatamente esse o defeito do `index()`.
     */
    public function test_the_stage_list_honours_the_narrowing_the_board_was_showing(): void
    {
        $this->creditProcess($this->consultantA);
        $this->creditProcess($this->consultantB);
        $this->creditProcess($this->de);

        $scopeIds = [$this->consultantA->id, $this->consultantB->id];
        $carried = ['consultant_ids' => implode(',', $scopeIds)];

        $column = collect($this->props($this->de, 'processes', $carried)['stages'])
            ->firstWhere('label', self::OPEN_STAGE)['count'];

        $this->assertSame(2, $column, 'a coluna do quadro conta já estreitada');
        $this->assertSame(
            2,
            count($this->stageProposalIds($this->de, $carried)),
            'e o clique na coluna tem de abrir esses mesmos dois'
        );
    }
}
