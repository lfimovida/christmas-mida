<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\ProcessEmail;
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
 *
 * LF-100454 (deploy 11) — por cima disto, uma definição de negócio:
 * `process_email_access_roles` (Admin → Definições, «Quem vê a caixa de
 * email»), por omissão só o CEO. Um cargo fora da lista não vê a página Email,
 * o item do menu, o separador/as entradas de email na timeline, nem envia pela
 * caixa dele no «Enviar email» (sai pela plataforma, como antes da caixa).
 * A lista só pode ter cargos de self::ROLES: é um E com a regra de cima, nunca
 * uma porta nova.
 *
 * LF-100539 (André, 20/10) — o SuperAdmin entra na lista e, por omissão, vê a
 * caixa com o CEO. Só a CAIXA dele (/email, ligar a caixa, ler, responder):
 * não entra em /processos (ProcessManagementAccess), por isso nunca vê nem
 * mete emails num processo — allows() e scopeProposals() pedem a regra de
 * processo (processEligible), que ele não tem.
 *
 * LF-1657 (André, 08/11) — a Diretora Financeira (FinancialDirector) entra
 * do mesmo lado que o SuperAdmin: só a caixa dela, sem processos. Não está em
 * DEFAULT_ROLES: só vê a caixa quando o CEO a marcar em «Quem vê a caixa de
 * email». É da caixa dela que os anexos de faturação vão para a Contabilidade
 * (App\Services\Accounting\AccountingEmailCapture, com a flag do pacote).
 *
 * A lista NÃO conta para eligible(): tirar um cargo da lista esconde a caixa,
 * não apaga as caixas ligadas nem as credenciais (MailboxRetention::sweep);
 * voltar a pô-lo devolve tudo como estava. O poller não lê essas caixas
 * enquanto o cargo estiver fora (MailboxPoller::pollMailbox).
 */
final class ProcessEmailAccess
{
    /** Cargos que usam o email nos processos (a regra dos Bancos Mutuantes). */
    public const PROCESS_ROLES = ['CreditTeamManager', 'CreditManager', 'CEO'];

    /** Cargos que só usam a caixa, sem processos (LF-100539; a Diretora Financeira, LF-1657). */
    public const MAILBOX_ONLY_ROLES = ['SuperAdmin', 'FinancialDirector'];

    /** Todos os cargos que a definição «Quem vê a caixa de email» admite. */
    public const ROLES = [...self::PROCESS_ROLES, ...self::MAILBOX_ONLY_ROLES];

    /** Cargos que gerem todos os processos (isenção do assertBankManagerProcessScope). */
    public const GLOBAL_ROLES = ['CreditManager', 'CEO'];

    /** Definição «Quem vê a caixa de email» (GeneralSetting, lista de cargos). */
    public const SETTING_KEY = 'process_email_access_roles';

    /** Quem a vê quando a definição ainda não foi gravada. */
    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin'];

    /** Cache da lista no pedido HTTP (atributo do Request). */
    private const REQUEST_CACHE = 'process_email.visible_roles';

    public static function enabled(): bool
    {
        return (bool) config('process_email.enabled');
    }

    /** Pode ligar uma caixa e abrir a caixa de email da plataforma. */
    public static function canUseMailbox(?User $user): bool
    {
        return self::enabled() && self::eligible($user) && self::roleVisible($user);
    }

    /**
     * Os cargos que veem a caixa (a definição). Sem linha gravada, ou com um
     * valor ilegível = DEFAULT_ROLES; uma lista vazia gravada = ninguém. Só
     * cargos de self::ROLES contam: um nome a mais na linha não abre nada.
     *
     * Lida uma vez por pedido HTTP; fora de um pedido (poller, comandos,
     * filas) lê sempre da BD — um worker de longa duração não pode ficar com
     * uma lista antiga.
     *
     * @return string[]
     */
    public static function visibleRoles(): array
    {
        $request = app()->runningInConsole() || ! app()->bound('request') ? null : request();
        if ($request && $request->attributes->has(self::REQUEST_CACHE)) {
            return $request->attributes->get(self::REQUEST_CACHE);
        }

        $value = GeneralSetting::getValue(self::SETTING_KEY);
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $roles = is_array($value)
            ? array_values(array_intersect(self::ROLES, array_map('strval', $value)))
            : self::DEFAULT_ROLES;

        $request?->attributes->set(self::REQUEST_CACHE, $roles);

        return $roles;
    }

    /** O cargo deste utilizador está na lista «Quem vê a caixa de email». */
    public static function roleVisible(?User $user): bool
    {
        $roles = self::visibleRoles();

        return $user !== null && $roles !== [] && $user->hasAnyRole($roles);
    }

    /**
     * A regra de quem, sem o interruptor geral. A limpeza diária da caixa
     * (LF-100454, MailboxRetention::sweep) usa-a: com o email desligado
     * (PROCESS_EMAIL_ENABLED=false) ninguém pode usar a caixa, mas isso não é
     * «perdeu o acesso» — não pode apagar a caixa de toda a gente.
     */
    public static function eligible(?User $user): bool
    {
        return self::processEligible($user)
            || ($user !== null && $user->hasAnyRole(self::MAILBOX_ONLY_ROLES));
    }

    /** A regra de processo: entra em /processos e tem um cargo da gestão de crédito. */
    public static function processEligible(?User $user): bool
    {
        return $user !== null
            // No can_access_insurance here: /processos is not behind
            // insurance.access, and that flag is exactly what marks the
            // credit-only accounts (the Gestoras de Crédito) this is for.
            && ProcessManagementAccess::allows($user)
            && $user->hasAnyRole(self::PROCESS_ROLES);
    }

    /**
     * O lado do processo, com a definição: a regra de processo E um cargo de
     * crédito que esteja na lista. Revisão de #649: com [CreditTeamManager,
     * SuperAdmin] e a lista por omissão (CEO + SuperAdmin), roleVisible() dava
     * true pelo SuperAdmin e abria os processos à Gestora, que não está na lista.
     */
    public static function processVisible(?User $user): bool
    {
        return self::processEligible($user)
            && $user->hasAnyRole(array_values(array_intersect(self::visibleRoles(), self::PROCESS_ROLES)));
    }

    /**
     * Os emails da caixa DELE na página Email. Quem não tem o lado do processo
     * (o SuperAdmin, ou quem passou de gestor a SuperAdmin) não vê os que já
     * estão ligados a um processo — nem abre, descarrega ou reencaminha.
     */
    public static function ownEmails(User $user): Builder
    {
        $query = ProcessEmail::where('user_id', $user->id)->whereNull('purged_at');

        return self::processVisible($user) ? $query : $query->whereNull('proposal_id');
    }

    /** Vê o fio de emails deste processo e pode responder nele. */
    public static function allows(?User $user, ?Proposal $proposal): bool
    {
        if (! $proposal || ! self::canUseMailbox($user) || ! self::processVisible($user) || (int) $proposal->business_sector_id !== 2) {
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

        if (! self::canUseMailbox($user) || ! self::processVisible($user)) {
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
