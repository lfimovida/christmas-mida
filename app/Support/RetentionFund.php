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
        $funds = [];

        foreach (User::query()->whereNotNull('opening_retention_fund')->where('opening_retention_fund', '<>', 0)
            ->pluck('opening_retention_fund', 'id') as $id => $opening) {
            $funds[(int) $id] = (float) $opening;
        }

        foreach (self::retained($upToYm)->groupBy('user_id')->selectRaw('user_id, SUM(retention_fund) AS total')
            ->toBase()->get() as $row) {
            $funds[(int) $row->user_id] = ($funds[(int) $row->user_id] ?? 0.0) + (float) $row->total;
        }

        return $funds;
    }

    private static function retained(?int $upToYm): Builder
    {
        return Commission::query()
            ->when($upToYm !== null, fn (Builder $q) => $q->whereRaw('(year * 100 + month) <= ?', [$upToYm]));
    }
}
