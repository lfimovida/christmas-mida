<?php

namespace App\Support;

use App\Models\Commission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * O fundo de retenção acumulado de uma pessoa: o saldo de antes da plataforma
 * (`users.opening_retention_fund`, importado do «Saldos dos Canselados») mais
 * o que cada extrato reteve (`commissions.retention_fund`).
 *
 * Uma fórmula só, para a ficha da dívida de cancelados, a página Comissões e
 * a página «Comissões a guardar» (LF-1651) darem sempre o mesmo número. Com
 * `$upToYm` (AAAAMM) conta só os extratos até esse mês, inclusive; o saldo de
 * abertura é anterior à plataforma e entra sempre.
 */
final class RetentionFund
{
    public static function forUser(User $user, ?int $upToYm = null): float
    {
        return (float) ($user->opening_retention_fund ?? 0)
            + (float) self::retained($upToYm)->where('user_id', $user->id)->sum('retention_fund');
    }

    /**
     * O fundo de cada pessoa que tem saldo de abertura ou retenções.
     *
     * @return array<int, float> user_id => fundo
     */
    public static function byUser(?int $upToYm = null): array
    {
        return array_map(fn (array $t) => self::accumulated($t, $upToYm), self::timeline());
    }

    /**
     * Os dados do fundo de todas as pessoas, lidos uma vez (duas consultas):
     * o saldo de abertura e o retido em cada mês. A página «Comissões a
     * guardar» acumula daqui os 12 meses sem voltar à base de dados.
     *
     * @return array<int, array{opening: float, months: array<int, float>}> user_id => dados
     */
    public static function timeline(): array
    {
        $timeline = [];

        foreach (User::query()->whereNotNull('opening_retention_fund')->where('opening_retention_fund', '<>', 0)
            ->pluck('opening_retention_fund', 'id') as $id => $opening) {
            $timeline[(int) $id] = ['opening' => (float) $opening, 'months' => []];
        }

        foreach (Commission::query()->groupBy('user_id', 'year', 'month')
            ->selectRaw('user_id, year * 100 + month AS ym, SUM(retention_fund) AS total')
            ->toBase()->get() as $row) {
            $id = (int) $row->user_id;
            $timeline[$id] ??= ['opening' => 0.0, 'months' => []];
            $timeline[$id]['months'][(int) $row->ym] = (float) $row->total;
        }

        return $timeline;
    }

    /** O fundo de uma entrada da timeline até ao mês (AAAAMM), inclusive; null = tudo. */
    public static function accumulated(array $entry, ?int $upToYm = null): float
    {
        $sum = $entry['opening'];
        foreach ($entry['months'] as $ym => $total) {
            if ($upToYm === null || $ym <= $upToYm) {
                $sum += $total;
            }
        }

        return $sum;
    }

    private static function retained(?int $upToYm): Builder
    {
        return Commission::query()
            ->when($upToYm !== null, fn (Builder $q) => $q->whereRaw('(year * 100 + month) <= ?', [$upToYm]));
    }
}
