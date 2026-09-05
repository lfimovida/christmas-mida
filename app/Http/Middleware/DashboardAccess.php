<?php

namespace App\Http\Middleware;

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
     * A lista de cada rota foi derivada do que a aplicação já diz hoje:
     *  - os NavButtons que o dashboard de cada papel desenha
     *    (resources/js/Components/Dashboard/*Dashboard.jsx), ou seja quem
     *    recebe o link;
     *  - os ramos por papel que já existem dentro do próprio controlador
     *    (a anonimização para Coordenador em wallets()/production());
     *  - config('lf.role_reference'), o mapa de "em que separador aterra
     *    cada papel" usado por DashboardController::index().
     */
    public const ROUTE_ROLES = [
        // Análise (apólices/propostas de toda a empresa).
        'dashboard.analyse' => ['CEO', 'SuperAdmin', 'AdministrativeCoordinator'],

        // Contratos (contagens e comissões de toda a empresa).
        'dashboard.contracts' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],

        // Separadores de estrutura. As listas são as mesmas que o
        // guardTeamTab() do controlador já usava — o controlador passou a
        // lê-las daqui, para não haver duas verdades. Sem SuperAdmin: o
        // dashboard do SuperAdmin não tem estes separadores para desenhar.
        'dashboard.team' => ['CEO', 'TeamDirector', 'JuniorDistrictDirector', 'AdministrativeCoordinator'],
        'dashboard.ddjs' => ['CEO', 'Coordinator', 'NationalCoordinator'],
        'dashboard.des' => ['CEO', 'Coordinator', 'NationalCoordinator'],
        'dashboard.cs' => ['CEO', 'Coordinator', 'NationalCoordinator'],

        // Fecho financeiro da empresa (comissões, salários, entradas).
        'dashboard.payments' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.expenses' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'dashboard.total' => ['CEO', 'SuperAdmin', 'FinancialDirector'],

        // Crédito: números de financiamento de toda a empresa. O
        // CreditManager (Super Gestor(a) de Crédito) é o papel que aterra
        // aqui — o CreditTeamManager (Gestor(a) de Crédito) é de equipa e
        // este painel não tem variante por equipa.
        'dashboard.credit' => ['CEO', 'SuperAdmin', 'CreditManager'],

        // Carteiras e Produção: valores de toda a empresa, com nomes
        // anonimizados para a família de Coordenador — esse ramo existe no
        // controlador, portanto esses papéis são audiência intencional.
        // production() só anonimiza para 'Coordinator'; wallets() para os
        // quatro. As listas seguem o que cada método sabe anonimizar.
        'dashboard.wallets' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'dashboard.production' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator'],
    ];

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
     *                       CEO/FinancialDirector/AdministrativeCoordinator
     *                       (CHARGES_COMPANY_WIDE_ROLES) veem tudo. Mantém
     *                       ainda o 404 de can_access_insurance.
     */
    public const SELF_SCOPED = [
        'dashboard',
        'dashboard.leads',
        'dashboard.charges',
    ];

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

        // Recusa por omissão: rota sem nome ou fora do mapa não passa.
        $allowed = ($routeName !== null && array_key_exists($routeName, self::ROUTE_ROLES))
            ? self::ROUTE_ROLES[$routeName]
            : [];

        if ($allowed === [] || ! $user->hasAnyRole($allowed)) {
            abort(403, 'Não tem permissão para aceder a este painel.');
        }

        return $next($request);
    }
}
