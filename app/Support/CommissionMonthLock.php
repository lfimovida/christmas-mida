<?php

namespace App\Support;

use App\Exceptions\CommissionMonthPaidException;
use App\Models\Commission;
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
