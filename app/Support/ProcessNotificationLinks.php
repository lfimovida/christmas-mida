<?php

namespace App\Support;

use App\Models\Proposal;
use Illuminate\Database\Query\Builder;

/**
 * As duas formas como uma linha de `notifications` aponta para um processo
 * (LF-100517).
 *
 * `notifications` não tem proposal_id: o sino diz a que processo pertence no
 * JSON, ou pelo modelo relacionado (BaseNotification::toArray() grava
 * `related_model_type` = Proposal e `related_model_id`), ou pelo `proposal_id`
 * que vem no payload (`data.data.proposal_id`). É o mesmo par que o
 * RgpdConsentWithdrawalService::deleteStaffNotifications() já apaga e que o
 * ProcessErasureService (#592) usa — aqui num só sítio, para o comando de
 * limpeza e para a remoção do 2.º titular, e para os outros o adotarem.
 *
 * O `related_model_type` conta: um sino de uma Lead ou de uma Simulação com o
 * mesmo id numérico NÃO é deste processo.
 */
class ProcessNotificationLinks
{
    /**
     * Restringe uma query a `notifications` às linhas ligadas a estes processos.
     *
     * @param  array<int>  $proposalIds
     */
    public static function whereLinkedTo(Builder $query, array $proposalIds): Builder
    {
        $proposalIds = array_values(array_unique(array_map('intval', $proposalIds)));

        return $query->where(function ($q) use ($proposalIds) {
            $q->where(function ($q) use ($proposalIds) {
                $q->where('data->related_model_type', Proposal::class)
                  ->whereIn('data->related_model_id', $proposalIds);
            })->orWhereIn('data->data->proposal_id', $proposalIds);
        });
    }

    /**
     * Os ids de processo a que um `data` já descodificado aponta, pelas mesmas
     * duas formas. Vazio quando o sino não é de nenhum processo.
     *
     * @return array<int>
     */
    public static function proposalIdsIn(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        $ids = [];
        if (($data['related_model_type'] ?? null) === Proposal::class) {
            $ids[] = self::positiveInt($data['related_model_id'] ?? null);
        }
        if (is_array($data['data'] ?? null)) {
            $ids[] = self::positiveInt($data['data']['proposal_id'] ?? null);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value > 0 ? (int) $value : null;
        }

        return null;
    }
}
