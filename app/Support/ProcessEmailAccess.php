<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quem vê e usa os emails de um processo (LF-100372).
 *
 * É a regra dos Bancos Mutuantes de hoje — a que guarda as FINEs, a
 * comunicação com os bancos e o relatório ao cliente
 * (ProcessManagementController::checkBankManagerAccess +
 * assertBankManagerProcessScope), escrita aqui para um utilizador EXPLÍCITO:
 * o poller corre sem sessão e tem de decidir, pela dona da caixa, se um email
 * com `[LF-n]` no assunto pode entrar nesse processo.
 *
 *  - entra em «Processos de Crédito» (ProcessManagementAccess);
 *  - tem um dos cargos da gestão de crédito (CreditTeamManager, CreditManager,
 *    CEO), por hasAnyRole como o checkBankManagerAccess;
 *  - a Gestora de Crédito (CreditTeamManager) só nos processos atribuídos a
 *    ela (credit_manager_id, criadora ou atribuída) — a mesma regra do
 *    proposalAssignedToGc; CreditManager e CEO em todos.
 *
 * Um token de assunto que aponte para um processo que a dona da caixa não
 * gere NÃO entra: é assim que um assunto forjado («[LF-5001]» escrito à mão
 * por quem quer que seja) não mete um email no processo de outra gestora.
 */
final class ProcessEmailAccess
{
    public const ROLES = ['CreditTeamManager', 'CreditManager', 'CEO'];

    /** Cargos que gerem todos os processos (isenção do assertBankManagerProcessScope). */
    public const GLOBAL_ROLES = ['CreditManager', 'CEO'];

    public static function enabled(): bool
    {
        return (bool) config('process_email.enabled');
    }

    /** Pode ligar uma caixa e abrir a caixa de email da plataforma. */
    public static function canUseMailbox(?User $user): bool
    {
        return self::enabled() && self::eligible($user);
    }

    /**
     * A regra de quem, sem o interruptor geral. A limpeza diária da caixa
     * (LF-100454, MailboxRetention::sweep) usa-a: com o email desligado
     * (PROCESS_EMAIL_ENABLED=false) ninguém pode usar a caixa, mas isso não é
     * «perdeu o acesso» — não pode apagar a caixa de toda a gente.
     */
    public static function eligible(?User $user): bool
    {
        return $user !== null
            // No can_access_insurance here: /processos is not behind
            // insurance.access, and that flag is exactly what marks the
            // credit-only accounts (the Gestoras de Crédito) this is for.
            && ProcessManagementAccess::allows($user)
            && $user->hasAnyRole(self::ROLES);
    }

    /** Vê o fio de emails deste processo e pode responder nele. */
    public static function allows(?User $user, ?Proposal $proposal): bool
    {
        if (! $proposal || ! self::canUseMailbox($user) || (int) $proposal->business_sector_id !== 2) {
            return false;
        }

        if ($user->hasAnyRole(self::GLOBAL_ROLES)) {
            return true;
        }

        return (int) $proposal->credit_manager_id === (int) $user->id
            || (int) $proposal->creator_id === (int) $user->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $user->id);
    }

    /** Os processos de crédito em que allows() dá true, como query. */
    public static function scopeProposals(Builder $query, User $user): Builder
    {
        $query->where('business_sector_id', 2);

        if (! self::canUseMailbox($user)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasAnyRole(self::GLOBAL_ROLES)) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('credit_manager_id', $user->id)
                ->orWhere('creator_id', $user->id)
                ->orWhere('assigned_id', $user->id);
        });
    }
}
