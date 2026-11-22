<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Support\CsvValue;
use App\Support\HierarchyFinanceScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use App\Support\NoStore;

/**
 * LF-1399 — «Comissões da equipa»: o DE, o DDJ e o Coordenador Nacional veem
 * as comissões (valor líquido por mês), o estado de pagamento e a carteira de
 * cada pessoa da sua estrutura, com os totais por mês.
 *
 * Só leitura. O âmbito é HierarchyFinanceScope::memberIds() e mais nada: um
 * `user_id` fora dele dá 404 (não se distingue «não existe» de «não é teu»).
 *
 * Os meses seguem a mesma regra do /comissoes: quem não é CEO/Direção
 * Financeira só vê meses que a gestão publicou — a chefia não sabe de um mês
 * antes do próprio consultor.
 *
 * Fica de fora de propósito: o detalhe por apólice (NIF, número da apólice —
 * dados do cliente) e o recibo de cada pessoa. Esses continuam onde estavam
 * (web.commission-summary só do próprio; o recibo pelo canAccessCommission).
 */
class TeamCommissionsController extends Controller
{
    /** Quantos meses publicados a vista mostra (os mais recentes). */
    public const MONTHS_SHOWN = 12;

    private const PRIVILEGED_ROLES = ['CEO', 'FinancialDirector'];

    public function index(Request $request)
    {
        $data = $this->build($request);

        return Inertia::render('Comissoes/Equipa', $data);
    }

    public function export(Request $request)
    {
        $data = $this->build($request);

        $filename = 'comissoes-equipa-'.now()->format('Y-m-d').'.csv';
        $months = $data['months'];

        return NoStore::apply(response()->streamDownload(function () use ($data, $months) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");

            $header = ['Nome', 'Código', 'Cargo', 'Superior', 'Valor em carteira'];
            foreach ($months as $m) {
                $header[] = sprintf('%02d/%04d líquido', $m['month'], $m['year']);
                $header[] = sprintf('%02d/%04d estado', $m['month'], $m['year']);
            }
            $header[] = 'Total líquido';
            fputcsv($handle, CsvValue::row($header), ';');

            foreach ($data['members'] as $member) {
                $row = [
                    $member['name'],
                    $member['agent_code'],
                    $member['role'],
                    $member['supervisor_name'],
                    $this->csvNumber($member['wallet_value']),
                ];
                foreach ($months as $m) {
                    $cell = $member['months'][$m['key']] ?? null;
                    $row[] = $cell ? $this->csvNumber($cell['net_amount']) : null;
                    $row[] = $cell['status_label'] ?? null;
                }
                $row[] = $this->csvNumber($member['total_net']);
                fputcsv($handle, CsvValue::row($row), ';');
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']));
    }

    /**
     * O payload da página e da exportação — uma construção só, para as duas
     * nunca divergirem no âmbito.
     */
    private function build(Request $request): array
    {
        $viewer = Auth::user();
        $scope = HierarchyFinanceScope::memberIds($viewer);

        $selected = null;
        if ($request->filled('user_id')) {
            $selected = (int) $request->input('user_id');
            abort_unless(in_array($selected, $scope, true), 404);
            $scope = [$selected];
        }

        $months = $this->visibleMonths($viewer);

        $users = User::whereIn('id', $scope)
            ->with(['roles', 'supervisor:id,name'])
            ->orderBy('name')
            ->get(['id', 'name', 'agent_code', 'supervisor_id']);

        $wallets = HierarchyFinanceScope::walletValues($users->pluck('id')->map(fn ($id) => (int) $id)->all());

        $commissions = $months === [] || $users->isEmpty()
            ? collect()
            : Commission::whereIn('user_id', $users->pluck('id'))
                ->where(function ($q) use ($months) {
                    foreach ($months as $m) {
                        $q->orWhere(fn ($q2) => $q2->where('year', $m['year'])->where('month', $m['month']));
                    }
                })
                ->with(['commissionStatus', 'adjustments'])
                ->get()
                ->groupBy('user_id');

        $totals = [];
        foreach ($months as $m) {
            $totals[$m['key']] = ['net_amount' => 0.0, 'paid_amount' => 0.0, 'people' => 0];
        }

        $members = $users->map(function (User $user) use ($commissions, $wallets, &$totals) {
            $cells = [];
            $totalNet = 0.0;

            foreach ($commissions->get($user->id, collect()) as $commission) {
                $key = sprintf('%04d-%02d', $commission->year, $commission->month);
                // A mesma conta do /comissoes: o líquido guardado mais os ajustes.
                $net = round((float) $commission->net_amount + (float) $commission->adjustments->sum('amount'), 2);
                $slug = $commission->commissionStatus->slug ?? 'pending-receipt';
                $paid = $slug === 'paid';

                // Uma pessoa com duas linhas no mesmo mês (não devia haver) soma,
                // mas conta uma vez em «pessoas» (LF-100606).
                $firstRowThisMonth = ! isset($cells[$key]);
                $cells[$key] = [
                    'net_amount' => round(($cells[$key]['net_amount'] ?? 0) + $net, 2),
                    'status' => $slug,
                    'status_label' => $commission->commissionStatus->name ?? 'Pendente de Recibo',
                    'is_paid' => $paid,
                ];
                $totalNet += $net;

                if (isset($totals[$key])) {
                    $totals[$key]['net_amount'] += $net;
                    $totals[$key]['paid_amount'] += $paid ? $net : 0;
                    if ($firstRowThisMonth) {
                        $totals[$key]['people']++;
                    }
                }
            }

            return [
                'id' => (int) $user->id,
                'name' => $user->name,
                'agent_code' => $user->agent_code,
                'role' => $user->roles->first()?->display_name ?? $user->roles->first()?->name,
                'supervisor_name' => $user->supervisor?->name,
                'wallet_value' => $wallets[(int) $user->id] ?? 0.0,
                'months' => $cells,
                'total_net' => round($totalNet, 2),
            ];
        })->values()->all();

        foreach ($totals as &$t) {
            $t['net_amount'] = round($t['net_amount'], 2);
            $t['paid_amount'] = round($t['paid_amount'], 2);
        }
        unset($t);

        return [
            'months' => $months,
            'members' => $members,
            'totals' => [
                'by_month' => $totals,
                'wallet_value' => round(array_sum(array_column($members, 'wallet_value')), 2),
                'net_amount' => round(array_sum(array_column($members, 'total_net')), 2),
                'people' => count($members),
            ],
            'selectedUserId' => $selected,
            'scopeLabel' => HierarchyFinanceScope::readsNetwork($viewer)
                ? 'Toda a rede de produção (consultores, diretores de equipa e DDJ).'
                : 'Toda a gente abaixo de si na estrutura, a qualquer nível.',
        ];
    }

    /**
     * Os meses que este utilizador pode ver, do mais recente para o mais
     * antigo: os publicados (ou todos os que têm comissões, para o CEO/DF,
     * como no /comissoes).
     *
     * @return list<array{year:int, month:int, key:string}>
     */
    private function visibleMonths(User $viewer): array
    {
        if ($viewer->hasAnyRole(self::PRIVILEGED_ROLES)) {
            $pairs = Commission::query()->select(['year', 'month'])->distinct()->get()
                ->map(fn ($c) => ['year' => (int) $c->year, 'month' => (int) $c->month])->all();
        } else {
            $pairs = array_map(fn ($pm) => ['year' => (int) ($pm['year'] ?? 0), 'month' => (int) ($pm['month'] ?? 0)],
                GeneralSetting::getPublishedCommissionMonths());
        }

        $pairs = array_filter($pairs, fn ($p) => $p['year'] > 0 && $p['month'] >= 1 && $p['month'] <= 12);
        usort($pairs, fn ($a, $b) => [$b['year'], $b['month']] <=> [$a['year'], $a['month']]);

        $seen = [];
        $months = [];
        foreach ($pairs as $p) {
            $key = sprintf('%04d-%02d', $p['year'], $p['month']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $months[] = $p + ['key' => $key];
            if (count($months) === self::MONTHS_SHOWN) {
                break;
            }
        }

        return $months;
    }

    /** Números no CSV com vírgula decimal (convenção PT do Excel). */
    private function csvNumber($value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, ',', '');
    }
}
