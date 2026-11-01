<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\CommissionFunding;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\RegionalCoordinators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * LF-1492 — «Painel de comissões»: o que já foi pago e o que falta pagar, por
 * mês (global) e por processo de crédito.
 *
 * A FONTE são os extratos mensais (`commissions`, um por pessoa e mês), com o
 * estado de pagamento de cada um (Pago / Pendente de Pagamento / Pendente de
 * Recibo). O valor de um extrato é o líquido mais os acertos — o «Total
 * Líquido» do recibo e da página Comissões (Financeira). Por processo, o valor
 * é a linha do processo no extrato (`commission_fundings.commission`, bruto):
 * um processo está pago na parte em que o extrato que o leva está pago.
 *
 * QUEM VÊ: o CEO e a Direção Financeira, tudo; os coordenadores (Coordenador,
 * Nacional, Norte, Sul), só a sua estrutura (eles próprios e quem está abaixo,
 * RegionalCoordinators::teamViewScope) e só os meses publicados — o mesmo
 * filtro que as comissões da equipa já aplicam a quem não é CEO/DF. O consultor
 * não entra (o `role:` da rota).
 */
class CommissionsDashboardController extends Controller
{
    public const ROLES = ['CEO', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    public const GLOBAL_ROLES = ['CEO', 'FinancialDirector'];

    public static function canOpen(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ROLES);
    }

    /**
     * As pessoas cujos extratos este utilizador vê; null = todas.
     *
     * @return int[]|null
     */
    public static function scopeUserIds(User $user): ?array
    {
        if ($user->hasAnyRole(self::GLOBAL_ROLES)) {
            return null;
        }

        return array_values(array_unique(array_map(
            'intval',
            RegionalCoordinators::teamViewScope($user)->pluck('id')->push($user->id)->all()
        )));
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $global = $user->hasAnyRole(self::GLOBAL_ROLES);
        $scope = self::scopeUserIds($user);

        [$from, $to] = $this->period($request);
        $role = $this->stringFilter($request, 'role');
        $personId = $request->integer('user_id') ?: null;

        $base = fn () => $this->statements($user, $scope, $from, $to, $role, $personId);
        $paidStatusId = CommissionStatus::where('slug', 'paid')->value('id');

        // ------------------------------------------------------ por mês
        $statements = $base()
            ->withSum('adjustments', 'amount')
            ->get(['id', 'user_id', 'year', 'month', 'commission_status_id', 'net_amount']);

        $months = $statements
            ->groupBy(fn (Commission $c) => sprintf('%04d-%02d', $c->year, $c->month))
            ->map(function ($rows, $key) use ($paidStatusId) {
                [$paid, $unpaid] = $rows->partition(fn (Commission $c) => $paidStatusId !== null && $c->commission_status_id === $paidStatusId);

                return [
                    'period' => $key,
                    'paid_total' => round($paid->sum(fn ($c) => self::statementValue($c)), 2),
                    'paid_count' => $paid->count(),
                    'unpaid_total' => round($unpaid->sum(fn ($c) => self::statementValue($c)), 2),
                    'unpaid_count' => $unpaid->count(),
                ];
            })
            ->sortKeysDesc()
            ->values();

        // -------------------------------------------------- por processo
        // Os extratos já estão carregados: as linhas leem-nos daqui. (A linha
        // tem uma COLUNA `commission` — o valor — que tapa a relação com o
        // mesmo nome; por isso nada de ->commission para chegar ao extrato.)
        $statementsById = $statements->keyBy('id');
        $names = User::whereIn('id', $statements->pluck('user_id')->unique())->pluck('name', 'id');
        $lines = $statementsById->isEmpty()
            ? collect()
            : CommissionFunding::whereIn('commission_id', $statementsById->keys())
                ->get(['id', 'commission_id', 'type', 'number', 'commission', 'deed_date']);

        $proposalIdByNumber = $lines->isEmpty()
            ? collect()
            : DB::table('fundings')->whereIn('number', $lines->pluck('number')->unique())->pluck('proposal_id', 'number');

        $processes = $lines
            ->groupBy('number')
            ->map(function ($rows, $number) use ($statementsById, $names, $paidStatusId, $proposalIdByNumber) {
                $isPaid = fn ($line) => $paidStatusId !== null
                    && (int) ($statementsById[$line->commission_id]?->commission_status_id ?? 0) === (int) $paidStatusId;
                $generated = round((float) $rows->sum('commission'), 2);
                $paid = round((float) $rows->filter($isPaid)->sum('commission'), 2);
                $proposalId = $proposalIdByNumber[$number] ?? null;

                return [
                    'number' => (string) $number,
                    'proposal_id' => $proposalId,
                    'deed_date' => substr((string) $rows->first()->deed_date, 0, 10) ?: null,
                    'generated' => $generated,
                    'paid' => $paid,
                    'unpaid' => round($generated - $paid, 2),
                    'state' => $paid <= 0 ? 'unpaid' : ($paid >= $generated ? 'paid' : 'partial'),
                    'statements' => $rows->map(fn ($line) => [
                        'commission_id' => $line->commission_id,
                        'user_id' => $statementsById[$line->commission_id]->user_id,
                        'user_name' => $names[$statementsById[$line->commission_id]->user_id] ?? null,
                        'period' => sprintf('%04d-%02d', $statementsById[$line->commission_id]->year, $statementsById[$line->commission_id]->month),
                        'type' => $line->type,
                        'amount' => round((float) $line->commission, 2),
                        'paid' => $isPaid($line),
                    ])->values(),
                ];
            })
            ->sortBy([['unpaid', 'desc'], ['number', 'asc']])
            ->values();

        return Inertia::render('Comissoes/Painel', [
            'months' => $months,
            'totals' => [
                'paid' => round($months->sum('paid_total'), 2),
                'unpaid' => round($months->sum('unpaid_total'), 2),
            ],
            'processes' => $processes,
            'filters' => [
                'from' => $from->format('Y-m'),
                'to' => $to->format('Y-m'),
                'role' => $role,
                'user_id' => $personId,
            ],
            'roleOptions' => $this->roleOptions($scope),
            'people' => $this->people($scope),
            // Só o CEO e a DF abrem a página do extrato (Comissões Financeira).
            'canOpenStatements' => $global,
            'scopeLabel' => $global ? 'Toda a empresa' : 'A sua estrutura',
        ]);
    }

    /** O «Total Líquido» de um extrato: líquido + acertos (como a página Financeira e o recibo). */
    private static function statementValue(Commission $c): float
    {
        return (float) $c->net_amount + (float) ($c->adjustments_sum_amount ?? 0);
    }

    private function statements(User $user, ?array $scope, Carbon $from, Carbon $to, ?string $role, ?int $personId): Builder
    {
        $query = Commission::query()
            ->whereRaw('(year * 100 + month) between ? and ?', [
                (int) $from->format('Ym'),
                (int) $to->format('Ym'),
            ]);

        if ($scope !== null) {
            $query->whereIn('user_id', $scope);

            // Quem não é CEO/DF só vê meses publicados (como em /comissoes).
            $published = GeneralSetting::getPublishedCommissionMonths();
            if ($published === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($q) use ($published) {
                    foreach ($published as $pm) {
                        $q->orWhere(fn ($m) => $m->where('year', (int) ($pm['year'] ?? 0))->where('month', (int) ($pm['month'] ?? 0)));
                    }
                });
            }
        }

        if ($personId !== null) {
            $query->where('user_id', $personId);
        }

        if ($role !== null) {
            // whereHas e não o scope role() do Spatie: um cargo inexistente num
            // URL editado à mão dá uma lista vazia, não um 500.
            $query->whereHas('user.roles', fn ($r) => $r->where('name', $role));
        }

        return $query;
    }

    /** @return array{0: Carbon, 1: Carbon} de/até em meses (YYYY-MM); por omissão os últimos 12 meses */
    private function period(Request $request): array
    {
        $parse = function (?string $value): ?Carbon {
            if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
                return null;
            }

            return Carbon::createFromFormat('Y-m-d', $value . '-01')->startOfMonth();
        };

        $to = $parse($request->query('to')) ?? now()->startOfMonth();
        $from = $parse($request->query('from')) ?? $to->copy()->subMonths(11);

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    private function stringFilter(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Os cargos de quem tem extratos no âmbito (para o filtro). */
    private function roleOptions(?array $scope): array
    {
        $query = DB::table('roles')
            ->join('model_has_roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('model_has_roles.model_id', Commission::query()->select('user_id')->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope)))
            ->select('roles.name', 'roles.display_name')
            ->distinct()
            ->orderBy('roles.display_name');

        return $query->get()->map(fn ($r) => ['value' => $r->name, 'label' => $r->display_name ?: $r->name])->values()->all();
    }

    /** As pessoas com extratos no âmbito (para o filtro). */
    private function people(?array $scope): array
    {
        return User::query()
            ->whereIn('id', Commission::query()->select('user_id')->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope)))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values()
            ->all();
    }
}
