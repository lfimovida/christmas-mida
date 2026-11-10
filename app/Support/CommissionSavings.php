<?php

namespace App\Support;

use App\Http\Controllers\CommissionsDashboardController;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * LF-1651 — «Comissões a guardar»: quanto dinheiro a empresa tem de ter de
 * lado, por pessoa e no total, acumulado até um mês (AAAAMM).
 *
 * (A) COMISSÕES EM ATRASO — o que a empresa ainda deve aos consultores:
 *   - os extratos por pagar (Pendente de Recibo / Pendente de Pagamento) até
 *     ao mês, pelo «Total Líquido» do painel LF-1492 (líquido + acertos,
 *     CommissionsDashboardController::statementValue — nunca outra conta);
 *   - o saldo de antes da plataforma: as entradas `imported` NEGATIVAS do
 *     livro `cancellation_debt_balances`. A 11/06 os saldos do Excel «em
 *     atraso» foram corrigidos para CRÉDITO (valor negativo, «a empresa deve
 *     ao consultor»). latestBalanceFor() corta a zero e esconde-os; aqui lê-se
 *     o livro diretamente, sem mexer nesse método nem em quem o usa.
 *   O estado de pagamento é o de HOJE: não há data de pagamento no extrato,
 *   por isso um extrato de março pago em outubro já não conta em março.
 *
 * (B) CANCELADOS A GUARDAR — o fundo de retenção acumulado até ao mês
 *   (RetentionFund, a mesma fórmula da ficha da dívida de cancelados).
 *   A dívida de cancelados em aberto (o consultor deve à empresa) mostra-se
 *   ao lado, mas NÃO é dinheiro a guardar e não entra no total.
 *
 * Dívida em aberto até ao mês = saldo dos lançamentos que não são crédito de
 * abertura (dívida importada, gerada, descontada, abatida), contados pelo mês
 * do extrato a que pertencem (ou, sem extrato, pela data do lançamento; a
 * dívida importada é anterior à plataforma e entra sempre), por ordem de id,
 * com corte a zero após cada movimento — a mesma regra do livro.
 */
final class CommissionSavings
{
    public const OUTSTANDING_STATUS_SLUGS = ['pending-receipt', 'pending-payment'];

    /** Meses da evolução mensal mostrada na página e na exportação. */
    public const SERIES_MONTHS = 12;

    /** @var array<int, Collection<int, object>> extratos por pagar por pessoa: ym, slug, value */
    private array $unpaid;

    /** @var array<int, Collection<int, object>> lançamentos do livro por pessoa: ym (null = antes da plataforma), amount, credit */
    private array $ledger;

    /** @var array<int, array{opening: float, months: array<int, float>}> RetentionFund::timeline() */
    private array $retention;

    /** @var Collection<int, User> */
    private Collection $users;

    public function __construct()
    {
        $this->unpaid = Commission::query()
            ->join('commission_statuses', 'commission_statuses.id', '=', 'commissions.commission_status_id')
            ->whereIn('commission_statuses.slug', self::OUTSTANDING_STATUS_SLUGS)
            // select() ANTES do withSum: um get([...]) depois dele é ignorado
            // (o withSum já pôs `commissions.*`) e o slug do estado perdia-se.
            ->select(['commissions.id', 'commissions.user_id', 'commissions.year', 'commissions.month', 'commissions.net_amount', 'commission_statuses.slug as status_slug'])
            ->withSum('adjustments', 'amount')
            ->get()
            ->map(fn (Commission $c) => (object) [
                'user_id' => (int) $c->user_id,
                'ym' => (int) $c->year * 100 + (int) $c->month,
                'slug' => $c->status_slug,
                'value' => CommissionsDashboardController::statementValue($c),
            ])
            ->groupBy('user_id')
            ->all();

        $this->ledger = CancellationDebtBalance::query()
            ->leftJoin('commissions', 'commissions.id', '=', 'cancellation_debt_balances.commission_id')
            ->orderBy('cancellation_debt_balances.id')
            ->get([
                'cancellation_debt_balances.user_id',
                'cancellation_debt_balances.entry_type',
                'cancellation_debt_balances.amount',
                'cancellation_debt_balances.created_at',
                'commissions.year as c_year',
                'commissions.month as c_month',
            ])
            ->map(function ($e) {
                $imported = $e->entry_type === 'imported';
                $ym = match (true) {
                    $imported => null,
                    $e->c_year !== null => (int) $e->c_year * 100 + (int) $e->c_month,
                    default => (int) Carbon::parse($e->created_at)->format('Ym'),
                };

                return (object) [
                    'user_id' => (int) $e->user_id,
                    'ym' => $ym,
                    'amount' => (float) $e->amount,
                    'credit' => $imported && (float) $e->amount < 0,
                ];
            })
            ->groupBy('user_id')
            ->all();

        $this->retention = RetentionFund::timeline();

        // Tudo é lido aqui, uma vez: rows() e series() só fazem contas em
        // memória, por pessoa, sem consultas por mês (revisão do #947).
        $ids = array_unique(array_merge(array_keys($this->unpaid), array_keys($this->ledger), array_keys($this->retention)));
        $this->users = User::whereIn('id', $ids)->get(['id', 'name', 'agent_code'])->keyBy('id');
    }

    /** O último mês com extratos (AAAAMM), ou o mês corrente se não houver nenhum. */
    public static function defaultMonth(): int
    {
        $last = Commission::query()->selectRaw('MAX(year * 100 + month) AS ym')->value('ym');

        return $last ? (int) $last : (int) now()->format('Ym');
    }

    /**
     * Uma linha por pessoa com algum valor até ao mês.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(int $ym): array
    {
        $ids = array_unique(array_merge(array_keys($this->unpaid), array_keys($this->ledger), array_keys($this->retention)));

        $rows = [];
        foreach ($ids as $id) {
            $mine = ($this->unpaid[$id] ?? collect())->filter(fn ($s) => $s->ym <= $ym);
            $entries = $this->ledger[$id] ?? collect();
            $pendingReceipt = round((float) $mine->where('slug', 'pending-receipt')->sum('value'), 2);
            $pendingPayment = round((float) $mine->where('slug', 'pending-payment')->sum('value'), 2);
            // O crédito está gravado negativo; aqui mostra-se como valor a pagar (positivo).
            $openingCredit = round(-(float) $entries->where('credit', true)->sum('amount'), 2);
            $overdue = round($pendingReceipt + $pendingPayment + $openingCredit, 2);
            $fund = isset($this->retention[$id]) ? round(RetentionFund::accumulated($this->retention[$id], $ym), 2) : 0.0;
            $debt = 0.0;
            foreach ($entries as $entry) {
                if ($entry->credit || ($entry->ym !== null && $entry->ym > $ym)) {
                    continue;
                }

                $debt = max(0.0, $debt + $entry->amount);
            }
            $debt = round($debt, 2);

            $values = [$pendingReceipt, $pendingPayment, $openingCredit, $fund, $debt];
            if (max(array_map('abs', $values)) < 0.005) {
                continue;
            }

            $months = $mine->groupBy(fn ($s) => sprintf('%04d-%02d', intdiv($s->ym, 100), $s->ym % 100))
                ->map(fn ($g) => round((float) $g->sum('value'), 2))
                ->sortKeys()
                ->all();

            $user = $this->users[$id] ?? null;
            $rows[] = [
                'user_id' => (int) $id,
                'name' => $user?->name ?? '—',
                'agent_code' => $user?->agent_code,
                'pending_receipt' => $pendingReceipt,
                'pending_payment' => $pendingPayment,
                'opening_credit' => $openingCredit,
                'overdue_total' => $overdue,
                'retention_fund' => $fund,
                'to_keep' => round($overdue + $fund, 2),
                'cancellation_debt' => $debt,
                'months' => $months,
            ];
        }

        // A ordem do Excel da Direção Financeira: por código de mediador.
        usort($rows, fn ($a, $b) => [$a['agent_code'] === null || $a['agent_code'] === '', (int) $a['agent_code'], $a['name']]
            <=> [$b['agent_code'] === null || $b['agent_code'] === '', (int) $b['agent_code'], $b['name']]);

        return $rows;
    }

    /** @param array<int, array<string, mixed>> $rows */
    public static function totals(array $rows): array
    {
        $sum = fn (string $key) => round(array_sum(array_column($rows, $key)), 2);

        return [
            'pending_receipt' => $sum('pending_receipt'),
            'pending_payment' => $sum('pending_payment'),
            'opening_credit' => $sum('opening_credit'),
            'overdue_total' => $sum('overdue_total'),
            'retention_fund' => $sum('retention_fund'),
            'to_keep' => $sum('to_keep'),
            'cancellation_debt' => $sum('cancellation_debt'),
            'people' => count($rows),
        ];
    }

    /**
     * O total acumulado em cada um dos últimos meses até ao escolhido.
     * RECALCULADO com o estado de pagamento de hoje (e com o crédito de
     * abertura que existe hoje): o valor de um mês passado muda quando um
     * extrato é pago ou um crédito é retirado. Não é o histórico do que
     * estava guardado em cada mês — a página e o Excel dizem-no.
     *
     * @return array<int, array<string, mixed>>
     */
    public function series(int $ym): array
    {
        $month = Carbon::createFromFormat('Ymd', $ym . '01')->startOfMonth();
        $series = [];
        for ($i = self::SERIES_MONTHS - 1; $i >= 0; $i--) {
            $m = $month->copy()->subMonths($i);
            $totals = self::totals($this->rows((int) $m->format('Ym')));
            $series[] = ['period' => $m->format('Y-m')] + $totals;
        }

        return $series;
    }

    /** «2026-09» → 202609; null quando o valor não é um mês válido. */
    public static function parseMonth(mixed $value): ?int
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $value, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) $m[2];
    }

    public static function formatMonth(int $ym): string
    {
        return sprintf('%04d-%02d', intdiv($ym, 100), $ym % 100);
    }
}
