<?php

namespace App\Support;

use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * LF-1161 — quem abre «O Meu Contrato» (/academia/contrato).
 *
 * UMA regra para as duas pontas: AcademyConsultantContractController decide o
 * acesso à página e aos ficheiros com convertedContract(), e o cartão «O Meu
 * Contrato» da homepage (HomepageLayout, qualquer cargo) só se desenha quando
 * `routeAccess.myContract` (allows(), em HandleInertiaRequests) é true.
 *
 * - O formando abre-a sempre (é a área dele, com ou sem contrato).
 * - Quem JÁ FOI formando e foi convertido abre-a só em leitura: o registo de
 *   formando está 'completed' (só a conversão o escreve) e há um contrato com a
 *   devolução assinada. É o histórico do contrato dele e o sítio onde lê que a
 *   cópia do BI/CC foi eliminada. Sem contrato assinado não há nada dele para
 *   ler ali (nem houve BI/CC para eliminar).
 * - Mais ninguém.
 *
 * Ronda 4 (André, 11/10): o cargo ATUAL não entra. Quem foi convertido e depois
 * promovido (Coordenador, qualquer outro) continua a ler o seu contrato.
 *
 * Custo: allows() corre em cada pedido Inertia. Lê só `users.academy_contract_id`,
 * que já vem na linha do utilizador autenticado — 0 consultas para toda a gente
 * (CEO, gestão, convertidos). A coluna é uma cópia desnormalizada da regra,
 * reescrita por refresh() nos eventos de modelo de AcademyTrainee e
 * AcademyConsultantContract (todas as escritas que mudam a resposta passam por
 * eles; ver os booted() dos dois modelos). A página e os ficheiros não confiam
 * na coluna: convertedContract() consulta sempre as tabelas.
 */
final class ConsultantContractAccess
{
    public static function allows(?User $user): bool
    {
        return $user !== null
            && ($user->hasRole('Trainee') || $user->academy_contract_id !== null);
    }

    /**
     * O contrato que o convertido lê em leitura, ou null quando não há nenhum.
     * Consulta as tabelas (não a coluna): é isto que autoriza a página.
     */
    public static function convertedContract(User $user): ?AcademyConsultantContract
    {
        // O formando lê o contrato pelo caminho do formando (ownContract()).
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

    /**
     * Reescreve `users.academy_contract_id` a partir das tabelas. Chamado pelos
     * eventos de modelo de AcademyTrainee e AcademyConsultantContract; escreve
     * pelo query builder (sem eventos de User, sem mexer em updated_at).
     */
    public static function refresh(?int $userId): void
    {
        if (! $userId) {
            return;
        }

        DB::table('users')->where('id', $userId)->update([
            'academy_contract_id' => self::contractIdFor($userId),
        ]);
    }

    /** O id do contrato que o utilizador lê depois da conversão, sem olhar ao cargo. */
    public static function contractIdFor(int $userId): ?int
    {
        $id = AcademyConsultantContract::query()
            ->join('academy_trainees', 'academy_trainees.id', '=', 'academy_consultant_contracts.trainee_id')
            ->where('academy_trainees.user_id', $userId)
            ->where('academy_trainees.status', 'completed')
            ->whereNotNull('academy_consultant_contracts.signed_contract_path')
            ->orderBy('academy_consultant_contracts.id')
            ->value('academy_consultant_contracts.id');

        return $id === null ? null : (int) $id;
    }
}
