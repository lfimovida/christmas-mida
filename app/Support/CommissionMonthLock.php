<?php

namespace App\Support;

use App\Exceptions\CommissionMonthPaidException;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use Illuminate\Support\Facades\Log;

/**
 * LF-100421 — um mês de comissões que já foi pago NUNCA é regenerado
 * (decisão do André, 29/09; levantamento do estrago em LF-100098).
 *
 * Regenerar apaga as linhas `commissions` do mês e cria-as de novo em
 * «Pendente de Recibo»; `commission_receipts.commission_id` tem ON DELETE
 * CASCADE, portanto os recibos que os agentes carregaram desaparecem com elas.
 *
 * Um mês está fechado quando tem pelo menos uma comissão em «Pago» ou
 * «Pendente de Pagamento» (só se chega lá depois de carregar o recibo), ou
 * com recibo anexado. Não há bypass: ao contrário do «mês publicado», que se
 * despublica, isto não tem volta dentro da plataforma.
 *
 * Todas as entradas de geração chamam `assertUnlocked` antes de tocar em
 * dados (importações incluídas), e `CommissionToDBConverter::saveToDatabase`
 * chama-o outra vez antes de apagar, para apanhar entradas futuras e o caso
 * de um recibo carregado a meio de uma geração em curso.
 */
final class CommissionMonthLock
{
    /** Estados que só existem depois de o recibo ter sido carregado. */
    public const LOCKING_STATUS_SLUGS = ['paid', 'pending-payment'];

    public static function isLocked(int $year, int $month): bool
    {
        return Commission::where('year', $year)
            ->where('month', $month)
            ->where(self::closing(...))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $context  quem pediu e por onde (fica no log)
     *
     * @throws CommissionMonthPaidException
     */
    public static function assertUnlocked(int $year, int $month, array $context = []): void
    {
        if (self::isLocked($year, $month)) {
            Log::warning('Recusada a geração de comissões de um mês pago (LF-100421)', $context + [
                'year' => $year,
                'month' => $month,
            ]);

            throw new CommissionMonthPaidException($year, $month);
        }
    }

    /**
     * LF-100434 — apagar uma apólice (PolicyController::delete) ou uma proposta
     * de seguro (ProposalsController::deleteInsuranceProposal) apagava as
     * linhas `commission_policies` dessa apólice em TODOS os meses: a comissão
     * paga ficava com totais que já não batiam com o detalhe, e o PDF e a
     * lista mudavam depois de pagos. As linhas de um mês fechado ficam (são o
     * histórico do que foi pago); só as dos meses por pagar se apagam.
     *
     * @param  array<string, mixed>  $context  quem pediu e por onde (fica no log)
     * @return array{deleted: int, kept: int}
     */
    public static function deleteOpenCommissionPolicies(string $policyNumber, array $context = []): array
    {
        [$open, $closed] = self::partitionCommissionPolicies($policyNumber);

        if ($open !== []) {
            CommissionPolicy::whereIn('id', $open)->delete();
        }

        if ($closed !== []) {
            Log::info('Linhas de comissão de meses fechados mantidas ao apagar a apólice (LF-100434)', $context + [
                'policy_number' => $policyNumber,
                'kept_ids' => $closed,
            ]);
        }

        return ['deleted' => count($open), 'kept' => count($closed)];
    }

    /**
     * LF-100434 — renumerar uma apólice (PolicyController::update) reescrevia
     * o `policy_number` do detalhe de TODOS os meses, pagos incluídos: o PDF
     * e a lista de um mês pago mostravam depois um número que não era o do
     * pagamento. Só as linhas dos meses por pagar acompanham o novo número;
     * as dos meses fechados ficam com o número com que foram pagas.
     *
     * @param  array<string, mixed>  $context  quem pediu e por onde (fica no log)
     * @return array{renamed: int, kept: int}
     */
    public static function renameOpenCommissionPolicies(string $oldNumber, string $newNumber, array $context = []): array
    {
        [$open, $closed] = self::partitionCommissionPolicies($oldNumber);

        if ($open !== []) {
            CommissionPolicy::whereIn('id', $open)->update(['policy_number' => $newNumber]);
        }

        if ($closed !== []) {
            Log::info('Linhas de comissão de meses fechados mantêm o número antigo ao renumerar a apólice (LF-100434)', $context + [
                'old_number' => $oldNumber,
                'new_number' => $newNumber,
                'kept_ids' => $closed,
            ]);
        }

        return ['renamed' => count($open), 'kept' => count($closed)];
    }

    /** Uma linha de detalhe pertence a um mês fechado? (mês da comissão dela) */
    public static function isCommissionPolicyLocked(CommissionPolicy $row): bool
    {
        $commission = $row->commission;

        return $commission !== null && self::isLocked((int) $commission->year, (int) $commission->month);
    }

    /**
     * As linhas de uma apólice, separadas pelo mês da comissão de cada uma.
     *
     * @return array{0: list<int>, 1: list<int>}  [ids em meses abertos, ids em meses fechados]
     */
    private static function partitionCommissionPolicies(string $policyNumber): array
    {
        $rows = CommissionPolicy::where('policy_number', $policyNumber)
            ->with('commission:id,year,month')
            ->get(['id', 'commission_id']);

        $closedMonths = [];
        $open = [];
        $closed = [];
        foreach ($rows as $row) {
            $commission = $row->commission;
            $key = $commission ? "{$commission->year}-{$commission->month}" : null;
            $isClosed = $commission
                && ($closedMonths[$key] ??= self::isLocked((int) $commission->year, (int) $commission->month));

            if ($isClosed) {
                $closed[] = $row->id;
            } else {
                $open[] = $row->id;
            }
        }

        return [$open, $closed];
    }

    /** Comissões que fecham o mês: estado pago/por pagar, ou recibo anexado. */
    private static function closing($q): void
    {
        $q->whereHas('commissionStatus', fn ($s) => $s->whereIn('slug', self::LOCKING_STATUS_SLUGS))
            ->orWhereHas('receipt');
    }

    /**
     * Meses fechados, para a página «Gerar comissões» desactivar o botão.
     *
     * @return array<int, array{year: int, month: int}>
     */
    public static function lockedMonths(): array
    {
        return Commission::query()
            ->where(self::closing(...))
            ->select('year', 'month')
            ->distinct()
            ->orderBy('year')
            ->orderBy('month')
            ->get()
            ->map(fn ($c) => ['year' => (int) $c->year, 'month' => (int) $c->month])
            ->values()
            ->all();
    }
}
