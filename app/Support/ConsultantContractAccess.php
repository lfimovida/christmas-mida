<?php

namespace App\Support;

use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\User;

/**
 * LF-1161 — quem abre «O Meu Contrato» (/academia/contrato).
 *
 * UMA fonte para as duas pontas: AcademyConsultantContractController decide o
 * acesso à página e aos ficheiros com isto, e o cartão «O Meu Contrato» das
 * homepages de Consultor / Diretor de Equipa / Diretor Distrital Júnior só se
 * desenha quando `routeAccess.myContract` (calculada aqui, em
 * HandleInertiaRequests) é true.
 *
 * - O formando abre-a sempre (é a área dele, com ou sem contrato).
 * - Quem JÁ FOI formando e foi convertido abre-a só em leitura: o registo de
 *   formando está 'completed' (só a conversão o escreve) e há um contrato com a
 *   devolução assinada. É o histórico do contrato dele e o sítio onde lê que a
 *   cópia do BI/CC foi eliminada. Sem contrato assinado não há nada dele para
 *   ler ali (nem houve BI/CC para eliminar).
 * - Mais ninguém.
 */
final class ConsultantContractAccess
{
    public static function allows(?User $user): bool
    {
        return $user !== null
            && ($user->hasRole('Trainee') || self::convertedContract($user) !== null);
    }

    /** O contrato que o convertido lê em leitura, ou null quando não há nenhum. */
    public static function convertedContract(User $user): ?AcademyConsultantContract
    {
        if ($user->hasRole('Trainee')) {
            return null;
        }

        $trainee = AcademyTrainee::where('user_id', $user->id)->first();
        if (! $trainee || $trainee->status !== 'completed') {
            return null;
        }

        return AcademyConsultantContract::where('trainee_id', $trainee->id)
            ->whereNotNull('signed_contract_path')
            ->first()
            ?->setRelation('trainee', $trainee);
    }
}
