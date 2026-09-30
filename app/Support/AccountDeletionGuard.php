<?php

namespace App\Support;

use App\Exceptions\AccountHasRetainedRecordsException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-100432 — uma conta com registos que a L&F tem de conservar não se apaga.
 *
 * `users` é pai, com ON DELETE CASCADE, de `commissions`, `commission_receipts`,
 * `commission_policies`, `salary_payments`, `proposals` (creator_id), … Apagar
 * a linha do utilizador (hoje só o «Eliminar Conta» do perfil, DELETE /perfil)
 * levava consigo as comissões PAGAS, os recibos e os processos dos clientes.
 * Esses registos têm obrigação legal de conservação (contabilística/fiscal),
 * que se sobrepõe ao direito ao apagamento (RGPD art. 17.º, n.º 3, al. b)).
 *
 * Regra: se QUALQUER uma das colunas abaixo apontar para o utilizador, a conta
 * não é apagada — nem pelo próprio, nem por código futuro (o `deleting` do
 * modelo `User` chama `assertDeletable`). O caminho para quem sai é o arquivo
 * («Inactive», StaffController::archive), que não apaga nada. Uma anonimização
 * que conserve os registos é decisão por tomar (LF-100432).
 *
 * Limite conhecido: um DELETE em SQL cru não passa pelo modelo; as FKs em
 * cascata continuam na BD (mudá-las para RESTRICT é uma migração à parte).
 */
final class AccountDeletionGuard
{
    /**
     * [tabela, coluna que aponta para users.id, o que o utilizador lê].
     * Só entram tabelas cuja FK para `users` é ON DELETE CASCADE.
     */
    public const RETAINED = [
        ['commissions', 'user_id', 'comissões'],
        ['commission_receipts', 'user_id', 'recibos de comissões'],
        ['commission_policies', 'user_id', 'detalhe de comissões'],
        ['commission_fundings', 'user_id', 'comissões de crédito'],
        ['retention_funds', 'user_id', 'fundos de retenção'],
        ['salary_payments', 'user_id', 'pagamentos'],
        ['salary_payments', 'created_by', 'pagamentos'],
        ['commission_setting_audits', 'changed_by', 'histórico de definições de comissões'],
        ['proposals', 'creator_id', 'processos de clientes'],
    ];

    /**
     * O que impede o apagamento, sem repetições (vazio = pode apagar).
     *
     * @return list<string>
     */
    public static function retainedRecords(User $user): array
    {
        $found = [];

        foreach (self::RETAINED as [$table, $column, $label]) {
            if (DB::table($table)->where($column, $user->getKey())->exists()) {
                $found[$label] = true;
            }
        }

        return array_keys($found);
    }

    public static function canDelete(User $user): bool
    {
        return self::retainedRecords($user) === [];
    }

    /**
     * @param  array<string, mixed>  $context  quem pediu e por onde (fica no log)
     *
     * @throws AccountHasRetainedRecordsException
     */
    public static function assertDeletable(User $user, array $context = []): void
    {
        $records = self::retainedRecords($user);

        if ($records !== []) {
            Log::warning('Recusado o apagamento de uma conta com registos a conservar (LF-100432)', $context + [
                'user_id' => $user->getKey(),
                'records' => $records,
            ]);

            throw new AccountHasRetainedRecordsException($records);
        }
    }
}
