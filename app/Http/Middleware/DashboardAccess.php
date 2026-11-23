<?php

namespace App\Http\Middleware;

use App\Support\NationalCoordinatorBlockedRoutes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100124 — controlo de papel para o grupo de rotas `/painel/*`.
 *
 * O grupo tinha UM middleware, e não era de autorização: o interruptor
 * "em breve" (DASHBOARDS_AVAILABLE). Com o flag ligado — que é o valor
 * normal — qualquer utilizador autenticado chegava a /painel/producao,
 * /painel/total, /painel/pagamentos, /painel/despesas, /painel/carteiras e
 * /painel/contratos e recebia HTTP 200 com dados financeiros de TODA a
 * empresa. Só 4 das 15 rotas tinham verificação, e feita dentro do
 * controlador (DashboardController::guardTeamTab).
 *
 * Aqui a decisão é por rota e por omissão é RECUSAR: uma rota nova no grupo
 * que ninguém acrescente a este mapa devolve 403 até alguém escrever quem a
 * pode ver. Foi exatamente a falta de "default deny" que criou este furo.
 *
 * Nota sobre o DASHBOARDS_AVAILABLE: este middleware corre ANTES do closure
 * do "em breve", por isso a recusa já não depende do valor da variável de
 * ambiente (que, por causa do LF-100120, chega vazia em alguns ambientes e
 * dava a ilusão de que o furo não existia).
 */
class DashboardAccess
{
    /**
     * Papéis que podem ver cada separador de /painel/*.
     *
     * LEIA ISTO ANTES DE ACRESCENTAR UMA ROTA AO GRUPO `painel`: toda a rota
     * nova do grupo TEM de entrar neste mapa (ou em SELF_SCOPED) ou devolve
     * 403 A TODA A GENTE, o CEO incluído — a recusa por omissão é deliberada.
     * E porque este middleware é o PRIMEIRO do grupo, um `->middleware(['role:
     * …'])` escrito na própria rota NUNCA CHEGA A CORRER: o 403 sai daqui
     * antes. Escrever só o `role:` na rota e não a classificar aqui dá uma
     * rota que parece protegida e está morta. O git não avisa — as duas
     * alterações vivem em ficheiros diferentes e fazem merge limpo.
     *
     * A lista de cada rota foi derivada do que a aplicação já diz hoje:
     *  - os NavButtons que o dashboard de cada papel desenha
     *    (resources/js/Components/Dashboard/*Dashboard.jsx), ou seja quem
     *    recebe o link;
     *  - os ramos por papel que já existem dentro do próprio controlador
     *    (a anonimização para Coordenador em production(), a rede do
     *    coordenador em wallets() — LF-100408);
     *  - config('lf.role_reference'), o mapa de "em que separador aterra
     *    cada papel" usado por DashboardController::index().
     *
     * Há entradas que já não são leitura do código mas DECISÃO DO CLIENTE, e
     * mudá-las sem falar com a L&F é desfazer uma decisão: a decisão 3 da
     * reunião de 20/09/2026 ([[LF-1375]], PR #341) tira à Coordenadora
     * Administrativa o separador de equipa — que ela via vazio, por não ter
     * subordinados — e dá-lhe em troca a Produção da empresa inteira, a mesma
     * da Financeira. Por isso o 'AdministrativeCoordinator' está em
     * 'dashboard.production' e FORA de 'dashboard.team'. As decisões 5 e 6 da
     * mesma reunião tiram-lhe cobranças e pagamentos, que o mapa também já não
     * lhe dá (o CEO e a Financeira mantêm os dois).
     */
    public const ROUTE_ROLES = [
        // Análise (apólices/propostas de toda a empresa).
        //
        // LF-1380 — o Diretor de Operações entra nos separadores que o dashboard
        // dele desenha (OperationsDirectorDashboard.jsx): Análise, C's / DE's /
        // DDJ's, Crédito e Produção (Leads e Cobranças estão em SELF_SCOPED).
        // O que ele lê em cada um — a rede inteira ou só a estrutura dele — é a
        // definição «âmbito de visibilidade por cargo» (VisibilityScope) que
        // decide, no controlador (structureScopeIds / readsWholeNetwork); as
        // Cobranças ficam sempre na estrutura (scopeFor, como as Apólices em
        // Risco). Fica
        // FORA de Contratos (o cartão abre /painel/consulta-contratos, que é só
        // CEO|AdministrativeCoordinator|FinancialDirector), de Equipa, Carteiras, Pagamentos,
        // Despesas e Total.
        'dashboard.analyse' => ['CEO', 'SuperAdmin', 'AdministrativeCoordinator', 'OperationsDirector'],

        // Contratos (contagens e comissões de toda a empresa).
        'dashboard.contracts' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],

        // Separadores de estrutura. As listas são as mesmas que o
        // guardTeamTab() do controlador já usava — o controlador passou a
        // lê-las daqui, para não haver duas verdades. Sem SuperAdmin: o
        // dashboard do SuperAdmin não tem estes separadores para desenhar.
        // Sem AdministrativeCoordinator: decisão 3 de 20/09/2026 ([[LF-1375]],
        // PR #341) — o separador dela deixa de ser este.
        'dashboard.team' => ['CEO', 'TeamDirector', 'JuniorDistrictDirector'],
        // LF-100341: os coordenadores regionais (Norte / Sul) usam o painel do
        // Coordenador, com os mesmos separadores (LF-100326: «como o Coordenador»).
        // OperationsDirector mantém-se (vindo de main / #446 LF-1380).
        'dashboard.ddjs' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.des' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.cs' => ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'],

        // Fecho financeiro da empresa (comissões, salários, entradas).
        'dashboard.payments' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        // «Fecho do mês» da Direção Financeira ([[LF-1376]], PR #343). A rota
        // ainda não existe neste ramo — a entrada fica aqui à espera dela, e é
        // inerte até lá. Sem ela o #343 mergeia limpo e a rota devolve 403 à
        // própria Financeira, porque o `role:CEO|FinancialDirector` que ela
        // traz corre DEPOIS deste middleware e nunca chega a ser consultado.
        // Se o #343 renomear a rota, quem mergeia em segundo ajusta a chave.
        'dashboard.close' => ['CEO', 'FinancialDirector'],
        'dashboard.expenses' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.total' => ['CEO', 'SuperAdmin', 'FinancialDirector'],

        // Crédito: números de financiamento de toda a empresa. O
        // CreditManager (Super Gestor(a) de Crédito) é o papel que aterra
        // aqui — o CreditTeamManager (Gestor(a) de Crédito) é de equipa e
        // este painel não tem variante por equipa.
        'dashboard.credit' => ['CEO', 'SuperAdmin', 'CreditManager', 'OperationsDirector'],

        // Carteiras e Produção: a família de Coordenador é audiência
        // intencional — o controlador tem um ramo para ela. production()
        // anonimiza para os quatro papéis de coordenação; wallets() mostra-lhes
        // nomes, mas só da sua rede (LF-100408, abaixo).
        // O AdministrativeCoordinator entra em 'dashboard.production' por
        // decisão do cliente (3 de 20/09/2026, [[LF-1375]] / PR #341), não por
        // anonimização: vê a produção da empresa com nomes, como a Financeira.
        //
        // LF-100196: os três primeiros veem as carteiras COM nomes e valores —
        // é a lista NAMED_WALLET_ROLES, a mesma que o /equipa usa para decidir
        // quem recebe `wallet_value` (uma audiência só, decidida pelo André a
        // 29/09).
        // LF-100408 (André, 29/09): as carteiras deixaram de anonimizar. A
        // coordenação também vê nomes, mas só da sua rede — o Coordenador
        // Nacional a rede de produção (consultores, DE, DDJ), os outros três a subárvore
        // (DashboardController::walletScopeIds). A produção continua anonimizada.
        'dashboard.wallets' => [...self::NAMED_WALLET_ROLES, 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        //
        // Merge com main (#374–#419): production() passou a anonimizar para os
        // quatro papéis de coordenação, como wallets() — a regra acima («as
        // listas seguem o que cada método sabe anonimizar») dá-lhes a rota.
        'dashboard.production' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'OperationsDirector'],
    ];

    /**
     * LF-100196 (decisão do André, 29/09) — quem vê o valor de carteira de
     * toda a gente COM o nome: no painel de carteiras (a coordenação vê-o com
     * nome só da sua rede, LF-100408) e no /equipa.
     */
    public const NAMED_WALLET_ROLES = ['CEO', 'SuperAdmin', 'FinancialDirector'];

    /**
     * LF-100196 — o DE e o DDJ veem o valor de carteira só de quem está na
     * própria estrutura (a subárvore por `supervisor_id`, o «propria_estrutura»
     * do VisibilityScope). Sempre a própria estrutura, mesmo que a definição
     * alargue a visão da rede: um montante é mais sensível do que um nome.
     */
    public const OWN_STRUCTURE_WALLET_ROLES = ['TeamDirector', 'JuniorDistrictDirector'];

    /**
     * De quem é que este utilizador pode receber o valor de carteira.
     *
     * @return true|list<int> true = de toda a gente; senão, os ids (vazio = de ninguém)
     */
    public static function walletValuesFor(?\App\Models\User $viewer): bool|array
    {
        if ($viewer === null) {
            return [];
        }

        if ($viewer->hasAnyRole(self::NAMED_WALLET_ROLES)) {
            return true;
        }

        if ($viewer->hasAnyRole(self::OWN_STRUCTURE_WALLET_ROLES)) {
            return $viewer->getAllSubordinates()->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        }

        return [];
    }

    /**
     * Rotas do grupo que NÃO levam gate de papel porque o payload já é
     * filtrado pelo utilizador que o pede — bloquear partiria acesso
     * legítimo sem fechar nada.
     *
     *  - dashboard        : separador "Pessoal"; lê $user->visiblePolicies().
     *  - dashboard.leads  : DashboardController::leadsScopeIds() dá "todos"
     *                       só aos papéis company-wide; um Consultant vê os
     *                       seus, um diretor a sua estrutura.
     *  - dashboard.charges: AtRiskPolicyService::scopeFor($user), e só
     *                       CEO/FinancialDirector (CHARGES_COMPANY_WIDE_ROLES)
     *                       veem tudo — a Coordenadora Administrativa saiu
     *                       dessa lista pela decisão 6 de 20/09/2026
     *                       ([[LF-1375]], PR #341) e o controlador manda-a para
     *                       casa. Mantém ainda o 404 de can_access_insurance.
     */
    public const SELF_SCOPED = [
        'dashboard',
        'dashboard.leads',
        'dashboard.charges',
    ];

    /**
     * Quem fica de fora da audiência mas vai para casa em vez de levar 403.
     *
     * Há duas razões diferentes para uma rota recusar, e elas merecem duas
     * respostas diferentes:
     *
     *  - FRONTEIRA DE AUTORIZAÇÃO — o papel não devia sequer lá chegar (um
     *    Consultant em /painel/pagamentos). Resposta: 403. É o default deste
     *    middleware e é o que fecha o LF-100124.
     *  - ÁREA QUE NÃO É DESTE PAPEL — o cliente decidiu que aquele separador
     *    não existe neste dashboard. Resposta: mandar para casa, como o
     *    controlador já faz (guardTeamTab, PAYMENTS_HIDDEN_ROLES,
     *    CHARGES_HIDDEN_ROLES). Um «Acesso Negado» diria a quem trabalha aqui
     *    todos os dias que fez algo de errado, e não fez.
     *
     * Precedência escrita de propósito: para os papéis desta lista o REDIRECT
     * GANHA, e o 403 fica como retaguarda. Assim a Coordenadora Administrativa
     * vê a mesma coisa em /painel/equipa, /painel/pagamentos e
     * /painel/cobrancas — as três áreas que as decisões 3, 5 e 6 de 20/09/2026
     * ([[LF-1375]], PR #341) lhe tiraram — em vez de 403 numas e redirect
     * noutras conforme o mecanismo que calha disparar primeiro.
     *
     * Isto NÃO abre nada: o pedido continua a não chegar ao controlador e o
     * payload continua a não ser construído. Só muda a cara da recusa.
     */
    /**
     * Separadores de estrutura (Equipa, DDJ's, DE's, C's): quem está fora da
     * audiência vai para casa, SEJA QUAL FOR o papel.
     *
     * Estas quatro rotas nunca foram o furo do LF-100124 — o guardTeamTab()
     * do controlador já recusava antes deste PR, mandando para /painel. Em
     * `main` essa resposta ficou escrita como contrato (LF-100338:
     * HomepageCardRouteCoherenceTest REFUSED_AS['dashboardTeam'] = 'dashboard';
     * TeamDashboardNumbersTest e NationalCoordinatorDashboardNumbersTest
     * afirmam o redirect). O separador não existe no dashboard desses papéis:
     * é «área que não é deste papel», não fronteira de autorização.
     *
     * Continua a NÃO abrir nada: o pedido não chega ao controlador.
     */
    public const REDIRECT_HOME_EVERYONE_ELSE = [
        'dashboard.team',
        'dashboard.ddjs',
        'dashboard.des',
        'dashboard.cs',
    ];

    public const REDIRECT_HOME = [
        'dashboard.team' => ['AdministrativeCoordinator'],
        'dashboard.payments' => ['AdministrativeCoordinator'],
    ];

    /**
     * LF-1687 — a resposta do mapa para um utilizador e uma rota do grupo, sem
     * passar pelo pedido: a página inicial 2.0 só desenha um indicador quando a
     * rota para onde ele leva abre a este utilizador. A MESMA regra do handle()
     * (SELF_SCOPED passa; senão ROUTE_ROLES).
     *
     * ARMADILHA: isto é só o mapa de papéis, NÃO a decisão completa do handle().
     * O handle() ainda nega, depois do mapa, ao Coordenador Nacional nas rotas
     * com o middleware `national-coordinator.blocked` (PR #412) — aqui essa
     * rota responde `true` para ele. Quem precisar dessa resposta junta
     * NationalCoordinatorBlockedRoutes::allows($user) (como a página do CEO faz
     * para o ranking), ou espera pela cadeia das capacidades, que troca isto por
     * ROUTE_CAPABILITIES. Nunca usar como autorização: é só para decidir se um
     * link se desenha.
     */
    public static function allowsRoute(?\App\Models\User $user, string $routeName): bool
    {
        if ($user === null) {
            return false;
        }
        if (in_array($routeName, self::SELF_SCOPED, true)) {
            return true;
        }
        $allowed = self::ROUTE_ROLES[$routeName] ?? [];

        return $allowed !== [] && $user->hasAnyRole($allowed);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        $routeName = $request->route()?->getName();

        if ($routeName !== null && in_array($routeName, self::SELF_SCOPED, true)) {
            return $next($request);
        }

        // Rota do grupo que ninguém classificou. Em produção é a recusa por
        // omissão a fazer o seu trabalho (403); em local rebenta a dizer o
        // nome da chave que falta, para quem acabou de escrever a rota não
        // perder a tarde a procurar um 403 que não vem do `role:` dela.
        if ($routeName !== null
            && ! array_key_exists($routeName, self::ROUTE_ROLES)
            && app()->environment('local')) {
            throw new \RuntimeException(
                "DashboardAccess: a rota «{$routeName}» está no grupo /painel/* mas não está em "
                .'DashboardAccess::ROUTE_ROLES nem em SELF_SCOPED. Enquanto não estiver, devolve 403 a '
                .'toda a gente — e um middleware `role:` escrito na própria rota nunca chega a correr, '
                .'porque este é o primeiro middleware do grupo.'
            );
        }

        // Recusa por omissão: rota sem nome ou fora do mapa não passa.
        $allowed = ($routeName !== null && array_key_exists($routeName, self::ROUTE_ROLES))
            ? self::ROUTE_ROLES[$routeName]
            : [];

        if ($allowed !== [] && $user->hasAnyRole($allowed)) {
            return $next($request);
        }

        // Coordenador Nacional numa página que o PR #412 lhe tirou (rota com
        // o middleware `national-coordinator.blocked`): recebe a MESMA resposta
        // que esse middleware dá — ida para a página inicial. Sem isto este
        // gate, que corre primeiro, trocava-a por 403 em /painel/analisar e
        // /painel/contratos, e o NationalCoordinatorBlockedRoutesTest de main
        // ficava vermelho. Só muda a cara da recusa: o pedido não passa.
        $routeMiddleware = $request->route()?->gatherMiddleware() ?? [];

        if (in_array('national-coordinator.blocked', $routeMiddleware, true)
            && NationalCoordinatorBlockedRoutes::blocks($user)) {
            return redirect()->route('homepage');
        }

        // Área que o cliente tirou a este papel: vai para casa, não leva 403.
        $sentHome = ($routeName !== null) ? (self::REDIRECT_HOME[$routeName] ?? []) : [];

        if ($sentHome !== [] && $user->hasAnyRole($sentHome)) {
            return redirect()->route('dashboard');
        }

        // Separador de estrutura que o dashboard deste papel não tem.
        if ($routeName !== null && in_array($routeName, self::REDIRECT_HOME_EVERYONE_ELSE, true)) {
            return redirect()->route('dashboard');
        }

        abort(403, 'Não tem permissão para aceder a este painel.');
    }
}
