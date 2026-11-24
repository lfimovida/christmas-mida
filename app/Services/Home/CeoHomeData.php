<?php

namespace App\Services\Home;

use App\Http\Controllers\DashboardController;
use App\Http\Middleware\DashboardAccess;
use App\Models\CommissionSetting;
use App\Models\Funding;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouService;
use App\Services\NeedsYou\Support\Thresholds;
use App\Services\Reminders\AtRiskPolicyService;
use App\Support\Features;
use App\Support\HomepageNavigationAccess;
use App\Support\MidaAccess;
use App\Support\NationalCoordinatorBlockedRoutes;
use App\Support\ProductionScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * LF-1687 — os dados da página inicial 2.0 do CEO (Home2/Ceo), toda a empresa,
 * exatamente como os painéis do CEO hoje (ProductionScope é inerte para ele,
 * structureScopeIds devolve null): nada mais largo, nada mais estreito. Prémios
 * e carteira passam por ProductionScope::forViewer (um SuperAdmin + Coordenador).
 *
 * Definições reutilizadas (DashboardController):
 *  - apólice ativa = policy_status_id «active» E cancel_date IS NULL (production);
 *  - produção de seguros = SUM(base_api + complementary_api) por start_date;
 *  - crédito escriturado = SUM(fundings.deed_amount) por deed_date, janela de
 *    12 meses de fundingTargetWindowStart() (LF-1390);
 *  - carteira = contagem das apólices ativas (wallets);
 *  - «em atraso» = AtRiskPolicyService::counts(scopeFor($user))['cards']['overdue']
 *    (o recorte de reminders.at-risk / Cobranças: empresa para o CEO);
 *  - Top 3 = DashboardController::topSellersByApi do MÊS ANTERIOR (Ponto 118).
 *
 * Cada bloco é guardado pelo MESMO ajudante que o ecrã de destino usa hoje
 * (a cadeia das capacidades troca-o 1:1 pela chave: paineis.producao,
 * paineis.credito, paineis.carteiras, apolices.em_risco, ranking.ver,
 * mida.usar). Um bloco fechado não corre a consulta dele.
 *
 * Orçamento: ~15 consultas próprias + as do motor «Precisa de ti» para as 4
 * chaves do CEO; nenhuma por linha (CeoHomeTest::test_query_count_is_bounded).
 */
final class CeoHomeData
{
    /**
     * Chaves do motor «Precisa de ti» (LF-1710) que o bloco «Só tu podes decidir»
     * mostra, PELA ORDEM do Figma / C1 §3 (crédito, escrituras, leads, pessoas):
     * os grupos são reordenados por esta lista, não pela prioridade do motor.
     * Decisão 17/11 (LF-1687 ## Decisions): escrituras = deeds_to_register, o
     * stepper do fecho (commission_close_step) fica fora da v1 do CEO.
     */
    public const NEEDS_YOU_KEYS = ['credit_without_gc', 'deeds_to_register', 'leads_unowned_24h', 'users_without_supervisor'];

    /** Meses dos gráficos e das linhas de tendência (o atual = até hoje). */
    public const MONTHS = 6;

    public const TOP = 3;

    /** As 3 perguntas do cartão da Mida: abrem a conversa de hoje com este texto (sem IA aqui). */
    public const MIDA_QUESTIONS = [
        'Como fechou a semana por área?',
        'Quem precisa de apoio na rede?',
        'Prepara a reunião de direção',
    ];

    /**
     * A linha das commission_settings que dá a meta de 12 meses «por consultor»
     * (a mesma do painel Pessoal, DashboardController::index). É a chave de
     * uma definição, não uma regra de acesso.
     */
    private const FUNDING_TARGET_LINE = 'Consultant';

    public function __construct(
        private readonly NeedsYouService $needsYou,
        private readonly AtRiskPolicyService $atRisk,
    ) {
    }

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $today = Carbon::now(Thresholds::TIMEZONE)->startOfDay();
        $can = $this->capabilities($user);

        $activeStatusId = (int) (PolicyStatus::where('slug', 'active')->value('id') ?? 0);
        // ProductionScope::forViewer, como a Produção e as Carteiras para onde os
        // blocos levam: um SuperAdmin que também é Coordenador (homepageRole CEO
        // pelo primeiro papel) via aqui a empresa toda e no painel a empresa sem
        // a produção pessoal do CEO (Vitor, revisão do #1442, 20/11). Para o CEO
        // é inerte. O crédito não passa por aqui: o separador Crédito não o aplica.
        $active = fn (): Builder => ProductionScope::forViewer($user, Policy::query()
            ->where('policy_status_id', $activeStatusId)
            ->whereNull('cancel_date'));

        $needsYou = Features::needsYou()
            ? self::inSpecOrder($this->needsYou->for($user, self::NEEDS_YOU_KEYS)->toArray())
            : null;

        return [
            'today' => $today->toDateString(),
            'monthName' => Thresholds::monthName((int) $today->month),
            'can' => $can,
            'premiums' => $can['production'] ? $this->premiums($active, $today) : null,
            'credit' => $can['credit'] ? $this->credit($today) : null,
            'wallet' => $can['wallets'] ? $this->wallet($user, $active, $today, $can['atRisk']) : null,
            'needsYou' => $needsYou,
            'mida' => $can['mida'] ? $this->mida($active, $today, $needsYou) : null,
            'top' => $can['ranking'] ? $this->top($today, $activeStatusId) : null,
        ];
    }

    /** @return array<string, bool> */
    private function capabilities(User $user): array
    {
        return [
            'production' => DashboardAccess::allowsRoute($user, 'dashboard.production'),
            'credit' => DashboardAccess::allowsRoute($user, 'dashboard.credit'),
            // O número é a carteira de TODA a empresa: além da rota, só quem lê
            // o valor de carteira de toda a gente (paineis.carteiras_valor_todos,
            // DashboardAccess::walletValuesFor === true). A coordenação, que abre
            // a rota mas só vê a sua rede, não recebe o bloco.
            'wallets' => DashboardAccess::allowsRoute($user, 'dashboard.wallets')
                && DashboardAccess::walletValuesFor($user) === true,
            'atRisk' => HomepageNavigationAccess::atRiskPolicies($user),
            'ranking' => NationalCoordinatorBlockedRoutes::allows($user),
            // A MESMA resposta com que o widget monta (HandleInertiaRequests
            // midaEnabled = forUser): os botões do cartão abrem o widget, logo o
            // cartão só existe quando o widget existe. chatForUser inclui a porta
            // da Academia, que não monta o widget — daria botões mortos.
            'mida' => MidaAccess::forUser($user, request()),
        ];
    }

    /**
     * Os grupos pela ordem de NEEDS_YOU_KEYS (C1 §3 «nesta ordem»), não pela
     * prioridade do motor; um grupo fora da lista fica no fim, pela ordem em que veio.
     *
     * @param  array{total: int, groups: list<array<string, mixed>>}  $needsYou
     * @return array{total: int, groups: list<array<string, mixed>>}
     */
    public static function inSpecOrder(array $needsYou): array
    {
        $rank = array_flip(self::NEEDS_YOU_KEYS);
        $groups = $needsYou['groups'];
        $order = array_keys($groups);
        usort($order, fn (int $a, int $b) => [$rank[$groups[$a]['key']] ?? PHP_INT_MAX, $a] <=> [$rank[$groups[$b]['key']] ?? PHP_INT_MAX, $b]);
        $needsYou['groups'] = array_values(array_map(fn (int $i) => $groups[$i], $order));

        return $needsYou;
    }

    // ------------------------------------------------------------------ 2.1 / B4

    /** @param  callable(): Builder  $active */
    private function premiums(callable $active, Carbon $today): array
    {
        $api = 'base_api + complementary_api';
        $months = $this->perMonth($active(), 'start_date', "SUM({$api})", $today);
        // O MESMO filtro do separador Produção (whereYear): a página nunca
        // discorda do painel para onde o indicador leva.
        $ytd = (float) $active()->whereYear('start_date', $today->year)->sum(DB::raw($api));
        [$prevFrom, $prevTo, $prevName] = $this->previousSameDays($today);
        $previous = (float) $active()->whereBetween('start_date', [$prevFrom, $prevTo])->sum(DB::raw($api));
        $current = (float) end($months)['value'];

        return [
            'ytd' => round($ytd, 2),
            'month' => round($current, 2),
            'months' => $months,
            'previousSameDays' => round($previous, 2),
            'previousMonthName' => $prevName,
            'deltaPct' => self::deltaPct($current, $previous),
            'url' => route('dashboard.production'),
        ];
    }

    // ------------------------------------------------------------------ 2.2 / B5

    private function credit(Carbon $today): array
    {
        $months = $this->perMonth(Funding::query(), 'deed_date', 'SUM(deed_amount)', $today);
        $rolling = (float) Funding::query()
            ->where('deed_date', '>=', DashboardController::fundingTargetWindowStart()->toDateString())
            ->sum('deed_amount');
        [$prevFrom, $prevTo, $prevName] = $this->previousSameDays($today);
        $previous = (float) Funding::query()->whereBetween('deed_date', [$prevFrom, $prevTo])->sum('deed_amount');
        $current = (float) end($months)['value'];

        return [
            'rolling12' => round($rolling, 2),
            'target' => round(CommissionSetting::getFundingAnnualTarget(self::FUNDING_TARGET_LINE), 2),
            'month' => round($current, 2),
            'months' => $months,
            'previousSameDays' => round($previous, 2),
            'previousMonthName' => $prevName,
            'deltaPct' => self::deltaPct($current, $previous),
            'url' => route('dashboard.credit'),
        ];
    }

    // ------------------------------------------------------------------ 2.3

    /** @param  callable(): Builder  $active */
    private function wallet(User $user, callable $active, Carbon $today, bool $canSeeAtRisk): array
    {
        $policies = (int) $active()->count();

        // Linha de tendência (decorativa): apólices ativas de hoje iniciadas até
        // ao fim de cada um dos 6 meses — o total menos as que começaram depois.
        $starts = $this->perMonth($active(), 'start_date', 'COUNT(*)', $today);
        $trend = [];
        $after = 0;
        for ($i = count($starts) - 1; $i >= 0; $i--) {
            $trend[$i] = max(0, $policies - $after);
            $after += (int) $starts[$i]['value'];
        }
        ksort($trend);

        $overdue = null;
        if ($canSeeAtRisk) {
            // O MESMO recorte da página para onde o botão leva (reminders.at-risk
            // e Cobranças: AtRiskPolicyService::scopeFor): o CEO e a Financeira
            // veem a empresa ('all' → null); um SuperAdmin com seguros vê a sua
            // equipa, nunca um número mais largo do que a página lhe mostra. Sem
            // sincronização ainda (last_sync null) a linha não aparece (§6).
            [$scope] = AtRiskPolicyService::scopeFor($user);
            $summary = $this->atRisk->counts(is_array($scope) ? $scope : null, ['overdue']);
            if ($summary['last_sync'] !== null) {
                $overdue = [
                    'policies' => (int) ($summary['cards']['overdue']['policies'] ?? 0),
                    'url' => route('reminders.at-risk'),
                ];
            }
        }

        return [
            'policies' => $policies,
            'trend' => array_values($trend),
            'overdue' => $overdue,
            'url' => route('dashboard.wallets', ['mode' => 'god']),
        ];
    }

    // ------------------------------------------------------------------ 2.6

    /**
     * O resumo é calculado dos números (sem chamada ao modelo): «A semana fechou
     * com N apólices e M escrituras. Há K coisas que só tu podes decidir hoje.»
     * A semana = os últimos 7 dias (hoje e os 6 anteriores, spec 2.6), com
     * limite superior: uma data futura não conta. Com o motor «Precisa de ti»
     * desligado ($needsYou null) a segunda frase não existe: B3 está escondido,
     * não vazio, e a Mida não afirma o que não contou.
     *
     * @param  callable(): Builder  $active
     * @param  array{total: int, groups: list<array<string, mixed>>}|null  $needsYou
     */
    private function mida(callable $active, Carbon $today, ?array $needsYou): array
    {
        $week = [$today->copy()->subDays(6)->toDateString(), $today->toDateString()];
        $policies = (int) $active()->whereBetween('start_date', $week)->count();
        $deeds = (int) Funding::query()->whereBetween('deed_date', $week)->count();

        $summary = 'A semana fechou com ' . self::plural($policies, 'apólice', 'apólices')
            . ' e ' . self::plural($deeds, 'escritura', 'escrituras') . '.';
        if ($needsYou !== null) {
            $rows = count($needsYou['groups']);
            $summary .= ' ' . ($rows > 0
                ? 'Há ' . ($rows === 1 ? '1 coisa que só tu podes decidir hoje.' : "{$rows} coisas que só tu podes decidir hoje.")
                : 'Hoje não há nada à tua espera.');
        }

        return [
            'summary' => $summary,
            'questions' => self::MIDA_QUESTIONS,
        ];
    }

    // ------------------------------------------------------------------ 2.7

    private function top(Carbon $today, int $activeStatusId): array
    {
        $prevStart = $today->copy()->subMonthNoOverflow()->startOfMonth();
        $prevEnd = $prevStart->copy()->endOfMonth();

        $rows = DashboardController::topSellersByApi(
            DashboardController::NETWORK_MARKER_ROLES,
            $prevStart,
            $prevEnd,
            $activeStatusId,
            self::TOP
        );

        return [
            'monthName' => Thresholds::monthName((int) $prevStart->month),
            'rows' => array_map(fn (array $r) => ['name' => $r['name'], 'value' => $r['value']], $rows),
            'url' => route('ranking.index'),
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Um valor por mês para os últimos MONTHS meses (o atual até hoje), numa só
     * consulta agrupada por ano e mês — a janela atravessa o ano.
     *
     * @return list<array{key: string, label: string, value: float}>
     */
    private function perMonth(Builder $query, string $dateColumn, string $aggregate, Carbon $today): array
    {
        $from = $today->copy()->startOfMonth()->subMonthsNoOverflow(self::MONTHS - 1);

        $rows = $query
            ->whereBetween($dateColumn, [$from->toDateString(), $today->toDateString()])
            ->selectRaw("YEAR({$dateColumn}) AS y, MONTH({$dateColumn}) AS m, {$aggregate} AS total")
            ->groupBy(DB::raw("YEAR({$dateColumn})"), DB::raw("MONTH({$dateColumn})"))
            ->get()
            ->keyBy(fn ($r) => sprintf('%04d-%02d', (int) $r->y, (int) $r->m));

        $out = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $month = $from->copy()->addMonthsNoOverflow($i);
            $key = $month->format('Y-m');
            $out[] = [
                'key' => $key,
                'label' => self::shortMonth((int) $month->month),
                'value' => round((float) ($rows->get($key)?->total ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * Q2 a): o mês atual até hoje compara com os MESMOS dias do mês anterior
     * (1–14 de novembro vs 1–14 de outubro), nunca com o mês inteiro.
     *
     * @return array{0: string, 1: string, 2: string} [de, até, nome do mês anterior]
     */
    private function previousSameDays(Carbon $today): array
    {
        $prevStart = $today->copy()->subMonthNoOverflow()->startOfMonth();
        $prevTo = $prevStart->copy()->addDays((int) $today->day - 1)->min($prevStart->copy()->endOfMonth());

        return [$prevStart->toDateString(), $prevTo->toDateString(), Thresholds::monthName((int) $prevStart->month)];
    }

    /** Variação em % arredondada, ou null quando não há base de comparação. */
    public static function deltaPct(float $current, float $previous): ?int
    {
        if ($previous <= 0) {
            return null;
        }

        return (int) round(($current - $previous) / $previous * 100);
    }

    /** «Jun», «Set» — a abreviatura pt-PT de 3 letras, para os eixos. */
    public static function shortMonth(int $month): string
    {
        return mb_convert_case(mb_substr(Thresholds::monthName($month), 0, 3), MB_CASE_TITLE, 'UTF-8');
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }
}
