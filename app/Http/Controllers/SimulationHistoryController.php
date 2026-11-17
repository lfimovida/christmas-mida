<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Support\ProductionScope;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * LF-1404 — o histórico das simulações INTERNAS (/simulacoes/historico).
 *
 * As simulações que a equipa faz não entram no Centro de Leads (esse é para o
 * site e os simuladores públicos), mas o histórico tem de existir e ser visto
 * pelo próprio e pelos superiores, «para perceber se a equipa trabalha».
 *
 * Âmbito: o próprio mais User::getTeamMembers() — a regra que já decide quem
 * um DE/DDJ/CN vê no desempenho da equipa (canViewUserPerformance). Não há
 * regra nova: um Consultor vê só as suas, um DE os consultores diretos, um
 * DDJ/Gestor(a) de Crédito toda a subárvore (supervisor_id).
 * LF-100572: the CEO, SuperAdmin and the coordinators read the whole network
 * (NETWORK_ROLES).
 *
 * O que se mostra: só o resumo (tipo, data, quem simulou, prémio/capital ou
 * montante/prazo). Nunca o email, o telefone ou o form_data do cliente — numa
 * simulação de Saúde o form_data leva respostas de saúde. Só o autor abre o
 * detalhe da sua simulação de seguros (/simulacoes/{id}/ver, que já é dele).
 *
 * Seguros entram só para quem tem acesso à área de seguros
 * (`can_access_insurance`): para um perfil só de crédito essa área é
 * invisível (CanAccessInsurance), aqui também.
 */
class SimulationHistoryController extends Controller
{
    private const KINDS = ['all', 'insurance', 'credit'];

    /**
     * LF-100572 — roles that read the whole network, whoever reports to whom.
     * Most of the network has no supervisor_id (on DEV 348 of 382 consultants),
     * so a subtree left the CEO with 19 of 414 people. The coordinators are the
     * dashboard's network-wide roles (LF-100341); the CEO joins them here
     * (decision of 29/10/2026), and so does SuperAdmin, whose homepage is the
     * CEO's (HomepageController::homepageRole). Everyone else keeps
     * getTeamMembers(), the company rule (LF-100264).
     */
    public const NETWORK_ROLES = ['CEO', 'SuperAdmin', ...ProductionScope::COORDINATOR_ROLES];

    public function index(Request $request)
    {
        $user = $request->user();
        // By the union of roles, like readsWholeNetwork() (LF-100503).
        $network = $user->hasAnyRole(self::NETWORK_ROLES);

        // LF-100572 — coordinators read the whole network except the CEO's own
        // simulations, the line LF-100341 drew for production (ProductionScope).
        $hidden = $network && ProductionScope::appliesTo($user) && ! $user->hasAnyRole(['CEO', 'SuperAdmin'])
            ? ProductionScope::excludedOwnerIds()
            : [];

        $team = ($network ? User::query()->get(['id', 'name']) : $user->getTeamMembers())
            ->reject(fn ($member) => $member->id === $user->id || in_array((int) $member->id, $hidden, true))
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
        $people = collect([['id' => $user->id, 'name' => $user->name]])
            ->concat($team->map(fn ($member) => ['id' => $member->id, 'name' => $member->name]));
        $scopeIds = $people->pluck('id')->all();

        $memberId = (int) $request->query('membro', 0);
        $ids = in_array($memberId, $scopeIds, true) ? [$memberId] : $scopeIds;

        $insurance = (bool) $user->can_access_insurance;
        $kind = in_array($request->query('tipo'), self::KINDS, true) ? $request->query('tipo') : 'all';
        if (! $insurance) {
            $kind = 'credit';
        }

        [$from, $to] = $this->period($request);

        $rows = $this->rows($ids, $kind, $from, $to);

        $simulations = (clone $rows)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $names = $people->pluck('name', 'id');
        $labels = CreditSimulatorService::financingTypeLabels();
        $simulations->getCollection()->transform(fn ($row) => [
            'key' => $row->kind.'-'.$row->id,
            'id' => (int) $row->id,
            'kind' => $row->kind,
            'type' => $row->kind === 'credit' ? ($labels[$row->type] ?? $row->type) : $row->type,
            'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
            'user_id' => (int) $row->user_id,
            'user_name' => $names[$row->user_id] ?? null,
            'amount' => $row->amount !== null ? (float) $row->amount : null,
            'capital' => $row->capital,
            'term_years' => $row->term_years !== null ? (int) $row->term_years : null,
            // O detalhe leva o form_data do cliente: só para o autor.
            'can_open' => $row->kind === 'insurance' && (int) $row->user_id === $user->id,
        ]);

        // Contagens por pessoa no período (com o filtro de tipo aplicado).
        $counts = DB::query()->fromSub($rows, 'h')
            ->select('user_id', 'kind', DB::raw('COUNT(*) as total'))
            ->groupBy('user_id', 'kind')
            ->get();
        $summary = collect($ids)->map(function ($id) use ($counts, $names) {
            $mine = $counts->where('user_id', $id);
            $ins = (int) $mine->where('kind', 'insurance')->sum('total');
            $cre = (int) $mine->where('kind', 'credit')->sum('total');

            return ['user_id' => $id, 'name' => $names[$id] ?? '', 'insurance' => $ins, 'credit' => $cre, 'total' => $ins + $cre];
        })
            // Across the whole network, hundreds of zero rows would bury the
            // few who simulated; a team keeps its zeros (who did not simulate).
            ->when($network, fn ($rows) => $rows->filter(fn ($row) => $row['total'] > 0))
            ->values();

        return Inertia::render('Simulations/History', [
            'simulations' => $simulations,
            'summary' => $summary,
            'members' => $team->count() > 0 ? $people->values() : [],
            'filters' => [
                'membro' => in_array($memberId, $scopeIds, true) ? $memberId : null,
                'tipo' => $kind,
                'de' => $from->toDateString(),
                'ate' => $to->toDateString(),
            ],
            'canSeeInsurance' => $insurance,
            'network' => $network,
        ]);
    }

    /**
     * O período pedido (?de=AAAA-MM-DD&ate=AAAA-MM-DD), por omissão o mês
     * corrente. Datas inválidas caem na omissão; um «de» depois do «até»
     * troca-se, em vez de devolver uma lista vazia sem explicação.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function period(Request $request): array
    {
        $parse = function ($value): ?Carbon {
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('!Y-m-d', $value);
            } catch (\Throwable) {
                return null;
            }
        };

        $from = $parse($request->query('de')) ?? now()->startOfMonth();
        $to = $parse($request->query('ate')) ?? now();
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->copy()->startOfDay(), $to->copy()->endOfDay()];
    }

    /**
     * As duas origens numa só lista: `simulations` (seguros, as que têm autor)
     * e `internal_credit_simulations` (crédito). Colunas iguais nas duas.
     *
     * Só as internas (`is_public = false`): uma simulação feita no simulador
     * PÚBLICO com sessão iniciada também leva user_id (7 no DEV a 25/10), mas é
     * do site e já entra no Centro de Leads.
     */
    private function rows(array $ids, string $kind, Carbon $from, Carbon $to)
    {
        $insurance = DB::table('simulations')
            ->select([
                'id', DB::raw("'insurance' as kind"), 'simulation_type as type', 'user_id', 'created_at',
                'premium_fractioned as amount', 'capital', DB::raw('NULL as term_years'),
            ])
            ->where('is_public', false)
            ->whereIn('user_id', $ids)
            ->whereBetween('created_at', [$from, $to]);

        $credit = DB::table('internal_credit_simulations')
            ->select([
                'id', DB::raw("'credit' as kind"), 'financing_type as type', 'user_id', 'created_at',
                'loan_amount as amount', DB::raw('NULL as capital'), 'term_years',
            ])
            ->whereIn('user_id', $ids)
            ->whereBetween('created_at', [$from, $to]);

        $union = match ($kind) {
            'insurance' => $insurance,
            'credit' => $credit,
            default => $insurance->unionAll($credit),
        };

        return DB::query()->fromSub($union, 'history');
    }
}
