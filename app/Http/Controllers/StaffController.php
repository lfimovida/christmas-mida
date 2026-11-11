<?php

namespace App\Http\Controllers;

use App\Models\CommissionSetting;
use App\Models\CommissionType;
use App\Models\Policy;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Illuminate\Auth\Events\Registered;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\AcademyTrainee;
use App\Services\ProcessAssignmentService;
use App\Services\UserPasswordService;
use App\Models\RoleHistory;
use App\Models\WalletThresholdHistory;
use App\Support\SupervisionHistory;
use App\Support\VisualDesignerAccess;
use App\Support\CommissionMonthLock;
use App\Support\PayFlags;

class StaffController extends Controller
{
    /**
     * Role hierarchy rank. Lower number = higher authority.
     * A user can only assign roles strictly below their own rank.
     */
    public const ROLE_RANKS = [
        'SuperAdmin' => 0,
        'CEO' => 1,
        'FinancialDirector' => 2,
        'OperationsDirector' => 2,
        'MarketingDirector' => 2,
        'AcademyDirector' => 2,
        'CreditManager' => 2,
        'RealEstateManager' => 2,
        'NationalCoordinator' => 3,
        'AdministrativeCoordinator' => 3,
        'Trainer' => 3,
        // LF-1437 — papel de apoio fora da estrutura comercial (só os modelos 3D
        // da Mida; negado por omissão em VisualDesignerAccess). Ao nível do
        // Formador; só o CEO/SuperAdmin o atribui (allowedRoleNamesForCurrentUser).
        // Nunca chefia equipa.
        '3D Designer' => 3,
        'NorthCoordinator' => 4,
        'SouthCoordinator' => 4,
        // Gestor(a) de Crédito: below the Super Gestor (CreditManager, rank 2) who
        // assigns her, above the DDJ (rank 6)/DE (rank 7) she supervises.
        'CreditTeamManager' => 4,
        'Coordinator' => 5,
        'JuniorDistrictDirector' => 6,
        'TeamDirector' => 7,
        'Consultant' => 9,
        'RealEstateAgent' => 9,
        'Trainee' => 10,
        'Inactive' => 99,
    ];

    /**
     * Roles that are allowed to hold a team (be a hierarchical superior).
     * Mirrors getAllowedSupervisors(). Any role NOT in this set cannot be the
     * superior of a team — used by LF-336 to auto-unlink a demoted leader.
     */
    private const SUPERVISOR_CAPABLE_ROLES = [
        'SuperAdmin',
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'Coordinator',
        'CreditManager',
        'CreditTeamManager',
        'JuniorDistrictDirector',
        'TeamDirector',
    ];

    /**
     * LF-100429 — RGPD (minimização): a Designer 3D é externa e não é paga pela
     * plataforma, por isso o Registo interno não lhe exige os dados pessoais de
     * pagamento (data de nascimento, IBAN, NIF) nem o telefone. No registo nem
     * os grava, nem os da estrutura comercial e das comissões (código de
     * agente, interno, superior, Gestor(a) de Crédito predefinida): o
     * formulário esconde-os e um pedido feito à mão não os mete na ficha.
     * Os outros papéis mantêm as regras de sempre.
     */
    private const DESIGNER_OPTIONAL_FIELDS = ['birth_date', 'iban', 'taxpayer_number', 'phone_number'];

    private const DESIGNER_DISCARDED_ON_REGISTER = [
        'birth_date' => null,
        'iban' => null,
        'taxpayer_number' => null,
        'agent_code' => null,
        'is_interno' => false,
        // LF-1393 — sem salário pela plataforma, como o is_interno acima.
        'receives_salary' => false,
        'supervisor_id' => null,
        'default_credit_manager_id' => null,
    ];

    /**
     * Role names the authenticated user is allowed to assign to others.
     * CEO and SuperAdmin bypass the hierarchy check and can assign any role.
     */
    private function allowedRoleNamesForCurrentUser(): array
    {
        $currentRole = Auth::user()?->getRoleNames()?->first();

        if (in_array($currentRole, ['CEO', 'SuperAdmin'], true)) {
            return array_keys(self::ROLE_RANKS);
        }

        $currentRank = self::ROLE_RANKS[$currentRole] ?? PHP_INT_MAX;

        // LF-1506 (revisão) — «Inativo» é arquivar, e arquivar é só do CEO
        // (archive()); o Coordenador Nacional não o atribui pelo campo do cargo.
        $excluded = $currentRole === 'NationalCoordinator' ? ['Inactive'] : [];

        // LF-1437 — o 3D Designer publica a Mida que toda a gente vê: só o CEO
        // e o SuperAdmin (os únicos que gerem os assets sem a permissão) o
        // atribuem, nunca uma direção pelo nível.
        return array_keys(array_filter(
            self::ROLE_RANKS,
            fn ($rank, $name) => $rank > $currentRank && $name !== VisualDesignerAccess::ROLE && !in_array($name, $excluded, true),
            ARRAY_FILTER_USE_BOTH
        ));
    }

    /**
     * DDJ and TeamDirector can only manage role records for their own subordinates.
     * AdministrativeCoordinator can manage roles of any user ranked below them.
     * CEO and SuperAdmin are unrestricted; other roles are rejected.
     */
    private function assertCanManageRoleFor(User $target): void
    {
        $refusal = $this->roleHistoryRefusal($target);
        if ($refusal !== null) {
            abort(403, $refusal);
        }
    }

    /**
     * Why the authenticated user may NOT write the role history of $target, or
     * null when they may. Shared by the role-history routes (403) and the edit
     * page (canManageRoleHistory), so the page never offers what the route refuses.
     */
    private function roleHistoryRefusal(User $target): ?string
    {
        $authUser = Auth::user();
        if ($authUser->hasAnyRole(['CEO', 'SuperAdmin'])) {
            return null;
        }

        if ($authUser->hasRole('AdministrativeCoordinator')) {
            return $this->targetIsBelowCurrentUserRank($target)
                ? null
                : 'Não tem permissão para gerir cargos deste utilizador.';
        }

        // LF-1506 (revisão) — o Coordenador Nacional muda o cargo pelo campo
        // da ficha (applyRoleChange escreve a linha do histórico com a data de
        // hoje), mas não escreve histórico à mão: uma linha com data antiga
        // muda as comissões já calculadas (CommissionGenerator lê o cargo à
        // data de cada apólice).
        if ($this->isNationalCoordinatorRestricted($authUser)) {
            return 'Não tem permissão para gerir o histórico de cargos.';
        }

        if ($authUser->hasAnyRole(['JuniorDistrictDirector', 'TeamDirector'])) {
            return $authUser->getTeamMembers()->contains('id', $target->id)
                ? null
                : 'Só pode alterar cargos de membros da sua equipa.';
        }

        return 'Não tem permissão para gerir cargos.';
    }

    /**
     * DDJ e Diretor de Equipa só chegam a membros da sua equipa
     * (getTeamMembers). É a MESMA regra para abrir a ficha (edit) e para a
     * gravar (update): a leitura não pode ser mais larga do que a escrita.
     * CEO e SuperAdmin passam sempre, mesmo acumulando um destes papéis; os
     * restantes papéis com acesso à gestão (Diretor de Operações, Coordenação
     * Nacional/Administrativa, Diretora Financeira) não são DE/DDJ e passam.
     */
    private function assertTeamDirectorReachesTarget(User $target, string $message): void
    {
        $authUser = Auth::user();
        if ($this->isTeamRestricted($authUser)
            && !$authUser->getTeamMembers()->contains('id', $target->id)) {
            abort(403, $message);
        }
    }

    /**
     * O interruptor de cargo da ficha (fora do CEO/SuperAdmin). Mudar o cargo
     * é EDITAR: o DE/DDJ só nos da sua equipa de edição (getTeamMembers — os
     * diretos de um DE), nunca na equipa de ver (LF-100264). Extraído para o
     * teste o poder fixar: a ficha de um 2.º nível nem abre (:169), por isso
     * pela página a regra não se vê.
     */
    private function canEditRoleOf(User $authUser, User $target): bool
    {
        if ($authUser->hasRole('AdministrativeCoordinator')) {
            return $this->targetIsBelowCurrentUserRank($target);
        }
        if ($this->isNationalCoordinatorRestricted($authUser)) {
            // LF-1506 — só a sua rede (ver nationalCoordinatorCanChangeRoleOf).
            return $this->nationalCoordinatorCanChangeRoleOf($target);
        }
        if ($authUser->hasAnyRole(['JuniorDistrictDirector', 'TeamDirector'])) {
            return $authUser->getTeamMembers()->contains('id', $target->id);
        }

        return false;
    }

    /** DE/DDJ sem CEO/SuperAdmin acumulado (união de papéis, hasAnyRole). */
    public function isTeamRestricted(User $authUser): bool
    {
        return $authUser->hasAnyRole(['JuniorDistrictDirector', 'TeamDirector'])
            && !$authUser->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    /**
     * LF-1506 (revisão 2) — o nível de um utilizador é o do seu cargo MAIS
     * ALTO (o menor número em ROLE_RANKS), não o do primeiro por id: um
     * [Consultor + Diretor de Equipa] passava como Consultor, e o syncRoles do
     * applyRoleChange tirava-lhe o outro cargo. Sem cargo conhecido: o mais
     * baixo possível (PHP_INT_MAX).
     */
    public static function highestRank(User $user): int
    {
        return $user->getRoleNames()
            ->map(fn ($name) => self::ROLE_RANKS[$name] ?? PHP_INT_MAX)
            ->min() ?? PHP_INT_MAX;
    }

    /** Coordenador(a) Nacional sem CEO/SuperAdmin acumulado. */
    private function isNationalCoordinatorRestricted(User $authUser): bool
    {
        return $authUser->hasRole('NationalCoordinator')
            && !$authUser->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    /**
     * LF-1506 (ticket TK-6, André 22/10) — o Coordenador Nacional promove e
     * despromove só na SUA rede: quem está abaixo dele na árvore de
     * supervisor_id (getAllSubordinates, todos os níveis), nunca ele próprio, e
     * só quem tem um cargo abaixo do dele. O cargo novo continua limitado aos
     * cargos abaixo do dele (getAllowedRolesToRegister). É a MESMA regra para
     * desenhar o campo (edit → canEditRole), para gravar (update) e para o
     * histórico de cargos (assertCanManageRoleFor).
     */
    private function nationalCoordinatorCanChangeRoleOf(User $target, ?array $networkIds = null): bool
    {
        $authUser = Auth::user();

        // LF-1394 — a alteração em massa calcula a rede uma vez e passa-a aqui
        // ($networkIds); a ficha calcula-a na hora. A regra é a mesma.
        $inNetwork = $networkIds !== null
            ? in_array((int) $target->id, $networkIds, true)
            : $authUser->getAllSubordinates()->contains('id', $target->id);

        // Um utilizador arquivado (Inactive) só volta pelo CEO (archive()).
        // Nível pelo cargo mais alto de cada um (highestRank).
        return (int) $target->id !== (int) $authUser->id
            && !$target->hasRole('Inactive')
            && self::highestRank($target) > self::highestRank($authUser)
            && $inNetwork;
    }

    /**
     * True when the target user's current role has a strictly higher rank number
     * (i.e. lower authority) than the authenticated user.
     */
    private function targetIsBelowCurrentUserRank(User $target): bool
    {
        $currentRole = Auth::user()?->getRoleNames()?->first();
        $targetRole = $target->getRoleNames()->first();
        $currentRank = self::ROLE_RANKS[$currentRole] ?? PHP_INT_MAX;
        $targetRank = self::ROLE_RANKS[$targetRole] ?? PHP_INT_MAX;
        return $targetRank > $currentRank;
    }

    /**
     * Apply a role change to a user: syncs the role, closes the open role history
     * entry, opens a new one, handles trainee transitions, and dispatches the
     * change notification. No-ops when the role has not actually changed.
     */
    private function applyRoleChange(User $user, string $newRoleName): void
    {
        $oldRoleName = $user->getRoleNames()->first();
        if ($oldRoleName === $newRoleName) {
            return;
        }

        $this->assertNoActivePoliciesForDesigner($user, $newRoleName);
        $this->assertNoPendingConsultantContract($user, $oldRoleName, $newRoleName);

        $user->syncRoles([$newRoleName]);

        // LF-336: a DE/DDJ/Coordenador demoted to a role that cannot hold a team
        // must automatically stop being the team's hierarchical superior.
        $this->detachTeamIfDemoted($user, $oldRoleName, $newRoleName);

        if ($oldRoleName === 'Trainee' && in_array($newRoleName, AcademyTrainee::POST_TRAINEE_ROLES, true)) {
            AcademyTrainee::where('user_id', $user->id)
                ->first()
                ?->markCompletedDueToRoleChange();
        }

        if ($newRoleName === 'Trainee') {
            AcademyTrainee::ensureRecordFor($user);
        }

        $currentRoleHistory = RoleHistory::where('user_id', $user->id)
            ->whereNull('end_date')
            ->first();

        if ($currentRoleHistory) {
            $currentRoleHistory->update(['end_date' => Carbon::now()->format('Y-m-d')]);
        }

        RoleHistory::create([
            'user_id' => $user->id,
            'role_name' => $newRoleName,
            'start_date' => Carbon::now()->format('Y-m-d'),
            'end_date' => null,
            'changed_by_user_id' => Auth::id(),
        ]);

        // LF-1394 — depois do commit: numa alteração em massa (uma transação)
        // ninguém recebe o email de uma mudança que foi desfeita. Fora de uma
        // transação (a ficha, o arquivo) corre logo, como antes.
        $payload = [
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_email' => $user->email,
            'old_role' => $oldRoleName,
            'new_role' => $newRoleName,
        ];
        DB::afterCommit(function () use ($payload, $user) {
            try {
                \App\Services\EmailNotificationService::send('user_role_changed', $payload, $user);
            } catch (\Exception $e) {
                Log::warning('Failed to send user role changed notification: ' . $e->getMessage());
            }
        });
    }

    /**
     * LF-336: detach a user from their team only when the role change is an ACTUAL
     * demotion into a role that cannot hold a team.
     *
     * Gate on the rank NUMBER (higher = lower authority) using the ROLE_RANKS table:
     * a PROMOTION into a role that merely happens to be absent from
     * SUPERVISOR_CAPABLE_ROLES (e.g. TeamDirector -> FinancialDirector, which
     * outranks a Coordinator) must NEVER wipe the team. Unknown roles rank
     * PHP_INT_MAX, so an unmapped target never detaches unless the source is also
     * unmapped.
     *
     * Reached only from applyRoleChange(), i.e. from the paths where someone
     * deliberately changes a role: the staff form (update) and archive(). It is
     * deliberately NOT wired into syncUserRoleFromHistory() — see the note there
     * (LF-100429: except a move into 3D Designer, which detaches there too).
     */
    private function detachTeamIfDemoted(User $user, ?string $oldRoleName, string $newRoleName): void
    {
        if ($oldRoleName === null || $oldRoleName === $newRoleName) {
            return;
        }

        $oldRank = self::ROLE_RANKS[$oldRoleName] ?? PHP_INT_MAX;
        $newRank = self::ROLE_RANKS[$newRoleName] ?? PHP_INT_MAX;

        // LF-1437 — o 3D Designer está acima de DE/DDJ na tabela mas nunca chefia
        // equipa (e é recusado em quase toda a plataforma): passar a ele desfaz
        // a equipa como uma despromoção.
        if (($newRank > $oldRank || $newRoleName === VisualDesignerAccess::ROLE)
            && !in_array($newRoleName, self::SUPERVISOR_CAPABLE_ROLES, true)) {
            $this->detachAsSupervisor($user);
        }
    }

    /**
     * LF-100652 — dar o cargo de Consultor / DE / DDJ a um Formando converte-o
     * sem a conferência dos ficheiros do contrato. Com um contrato em curso
     * (não validado) recusa-se em TODOS os caminhos que dão o cargo: a ficha,
     * a alteração em massa, o desarquivar e o Histórico de Cargos. Vale para
     * quem ainda não tem um destes cargos (Formando, Inativo, ...), para o
     * desvio por Inativo não o contornar. Sem contrato fica o caminho de sempre.
     * Só enquanto a formação não está concluída: um formando já convertido à
     * mão (status completed) com um contrato antigo por validar não fica preso.
     */
    private function assertNoPendingConsultantContract(User $user, ?string $oldRoleName, string $newRoleName): void
    {
        if (!in_array($newRoleName, AcademyTrainee::POST_TRAINEE_ROLES, true)
            || in_array($oldRoleName, AcademyTrainee::POST_TRAINEE_ROLES, true)) {
            return;
        }

        $traineeIds = AcademyTrainee::where('user_id', $user->id)->where('status', '!=', 'completed')->pluck('id');
        $pending = $traineeIds->isNotEmpty() && \App\Models\AcademyConsultantContract::whereIn('trainee_id', $traineeIds)
            ->whereNull('contract_purged_at')
            ->where('status', '!=', \App\Models\AcademyConsultantContract::STATUS_VALIDATED)
            ->exists();

        if ($pending) {
            throw ValidationException::withMessages([
                'role_change' => 'Este formando tem um contrato de consultor em curso: conclua-o pela validação do contrato.',
            ]);
        }
    }

    /**
     * LF-100429 — ninguém passa a 3D Designer com apólices ativas em seu nome.
     *
     * A carteira (policies.user_id) é o que decide quem recebe os emails de
     * aniversários dos clientes e das apólices em risco, e a Designer 3D não
     * pode abrir nada disso na plataforma: ficaria com dados de clientes por
     * email e com uma carteira que ninguém trabalha. Não há reatribuição de
     * carteira automática na mudança de papel (nenhuma outra mudança de papel
     * mexe na carteira, nem o arquivo), por isso a mudança é recusada até as
     * apólices estarem noutro nome. Os emails também excluem este papel
     * (SendBirthdayReminders, AtRiskAlertService), para o caso de uma apólice
     * lhe chegar por outro caminho.
     *
     * Só pesa numa MUDANÇA para o papel: quem já é Designer 3D grava a ficha
     * sem esta verificação.
     */
    private function assertNoActivePoliciesForDesigner(User $user, ?string $newRoleName, string $field = 'role_change'): void
    {
        if ($newRoleName !== VisualDesignerAccess::ROLE || $user->getRoleNames()->first() === VisualDesignerAccess::ROLE) {
            return;
        }

        $active = Policy::where('user_id', $user->id)->whereNull('cancel_date')->count();

        if ($active > 0) {
            throw ValidationException::withMessages([
                $field => sprintf(
                    'Não é possível passar a Designer 3D: tem %d %s em seu nome. Reatribua a carteira a outro consultor primeiro.',
                    $active,
                    $active === 1 ? 'apólice ativa' : 'apólices ativas',
                ),
            ]);
        }
    }

    /** O cargo escolhido no formulário é o 3D Designer (antes da validação: pode ser um id inválido). */
    private function requestedRoleIsDesigner(Request $request): bool
    {
        return $request->filled('role')
            && Role::where('id', $request->role)->value('name') === VisualDesignerAccess::ROLE;
    }

    /** LF-100429 — as regras dos dados pessoais da ficha; opcionais só para a Designer 3D. */
    private function profileFieldRules(bool $isDesigner): array
    {
        $rules = [
            'birth_date' => 'required|date',
            'iban' => 'required|string',
            'taxpayer_number' => 'required|string',
            'phone_number' => 'required|string',
        ];

        if ($isDesigner) {
            foreach (self::DESIGNER_OPTIONAL_FIELDS as $field) {
                $rules[$field] = str_replace('required|', 'nullable|', $rules[$field]);
            }
        }

        return $rules;
    }

    /**
     * LF-336: remove a user as the hierarchical superior of their whole team.
     *
     * Called when a supervisory role is demoted to a role that cannot hold a team.
     * Two things happen, so nobody has to fix links by hand afterwards:
     *   1. Every direct subordinate (users.supervisor_id === $user->id) is unlinked.
     *   2. Every open internal supervision record (registos internos) where this
     *      user is the supervisor is closed with today's date.
     *
     * Uses the query builder for the mass unlink so it stays a single statement and
     * bypasses the model's save guards. No-op when the user leads no one.
     */
    private function detachAsSupervisor(User $user): void
    {
        $subordinateIds = User::where('supervisor_id', $user->id)->pluck('id');

        if ($subordinateIds->isNotEmpty()) {
            User::whereIn('id', $subordinateIds)->update(['supervisor_id' => null]);
        }

        $closedSupervisions = Supervision::where('supervisor_id', $user->id)
            ->whereNull('end_date')
            ->update(['end_date' => Carbon::now()]);

        if ($subordinateIds->isNotEmpty() || $closedSupervisions > 0) {
            // Log the actual subordinate IDs (not just the count) so the unlink is
            // reversible — there is otherwise no record of who was detached from whom.
            Log::info(sprintf(
                'LF-336: demoted user ID %d unlinked from team — %d subordinate(s) cleared [%s], %d open supervision record(s) closed.',
                $user->id,
                $subordinateIds->count(),
                $subordinateIds->implode(', '),
                $closedSupervisions
            ));
        }
    }

    /**
     * LF-100216 — o que sai de cada membro nas props de Staff/Display e dos
     * seletores de Criar/Editar. É exatamente o que o ecrã lê (MemberDisplay,
     * PersonSelectorInput): o resto da ficha (NIF, data de nascimento,
     * telemóvel, morada, email, relação `roles`, …) fica no servidor.
     * `wallet_value` e `candidate_id` são acrescentados depois, por quem pode.
     * `pdeads_course_done` (LF-1411) é o que o filtro «Curso PDEADS» lê.
     */
    private const MEMBER_LIST_FIELDS = ['id', 'name', 'photo', 'agent_code', 'role', 'wallet_value', 'candidate_id', 'pdeads_course_done'];

    private function getMembersFromRoles($roles)
    {
        $members = User::role($roles)->with('roles')->get();
        $members->each(function ($member) {
            $member->role = $member->roles->pluck('display_name')->first(); // Collect role names
            // Ensure id is available
            if (!$member->id) {
                $member->id = $member->getKey();
            }
            $member->setVisible(self::MEMBER_LIST_FIELDS);
        });
        return $members;
    }

    /**
     * Valid targets for the default-GC field (registos internos): every
     * Gestor(a) de Crédito plus the Super Gestor(a). Same target set as
     * ProcessAssignmentService::isValidCreditManagerTarget().
     */
    private function getPossibleCreditManagers()
    {
        return $this->getMembersFromRoles(['CreditTeamManager', 'CreditManager']);
    }

    /**
     * Decimal fraction (0.0025) to the percentage string the form shows ("0,25").
     * Up to 3 decimals so rates like 0,225% survive the round trip.
     */
    private function rateToPercentString(float $rate): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($rate * 100, 3, '.', ''), '0'), '.'));
    }

    /**
     * Save the Gestor(a) de Crédito per-process fee exception submitted from her
     * staff profile. Empty clears the exception (she falls back to the general
     * rate); absent leaves it untouched, so partial submits never wipe it.
     *
     * update() returns early on several role branches, so this is called from
     * each branch that is allowed to manage it.
     */
    private function applyCreditGcProcessFeeException(User $user, Request $request): void
    {
        if (!$request->has('credit_gc_process_fee')) {
            return;
        }

        if (!Auth::user()->hasAnyRole(['CEO', 'SuperAdmin', 'FinancialDirector']) || !$user->hasRole('CreditTeamManager')) {
            return;
        }

        $raw = trim((string) $request->input('credit_gc_process_fee'));
        if ($raw === '') {
            CommissionSetting::setCreditGcProcessFeeException($user, null, Auth::id(), 'Alterado na ficha do utilizador');
            return;
        }

        $percent = (float) str_replace(',', '.', $raw);
        if ($percent < 0 || $percent > 100) {
            return;
        }

        CommissionSetting::setCreditGcProcessFeeException(
            $user,
            rtrim(rtrim(number_format($percent / 100, 6, '.', ''), '0'), '.'),
            Auth::id(),
            'Alterado na ficha do utilizador'
        );
    }

    /**
     * The chosen default GC must actually be able to hold a process — guards
     * against stale dropdowns and hand-crafted requests alike.
     */
    private function defaultCreditManagerRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) {
            if (!$value) {
                return;
            }
            $target = User::find($value);
            if (!$target || !ProcessAssignmentService::isValidCreditManagerTarget($target)) {
                $fail('O utilizador selecionado não pode ser Gestor(a) de Crédito predefinida.');
            }
        };
    }

    /**
     * Close the open supervision period and open a new one — but only when the
     * supervisor actually changes. LF-1394: the rule lives in SupervisionHistory,
     * shared with the organograma and the bulk changes.
     */
    private function recordSupervisionChange(User $user, $supervisorId): void
    {
        SupervisionHistory::record($user, $supervisorId);
    }

    private function getAllowedSupervisors()
    {
        $team_directors = $this->getMembersFromRoles(['TeamDirector']);
        $junior_district_directors = $this->getMembersFromRoles(['JuniorDistrictDirector']);
        $coordinators = $this->getMembersFromRoles(['Coordinator']);
        $credit_managers = $this->getMembersFromRoles(['CreditManager']);
        $credit_team_managers = $this->getMembersFromRoles(['CreditTeamManager']);
        $internal_members = $this->getMembersFromRoles(['CEO', 'OperationsDirector', 'NationalCoordinator']);

        $supervisors = $team_directors->merge($junior_district_directors)->merge($coordinators)->merge($credit_managers)->merge($credit_team_managers)->merge($internal_members);

        return $supervisors;
    }

    private function getAllowedResponsiblePersons()
    {
        $supervisors = $this->getAllowedSupervisors();
        $consultants = $this->getMembersFromRoles(['Consultant']);
        return [...$supervisors, ...$consultants];
    }

    private const REGISTRABLE_ROLE_NAMES = [
        'JuniorDistrictDirector',
        'TeamDirector',
        'Consultant',
        'Coordinator',
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'FinancialDirector',
        'AdministrativeCoordinator',
        'MarketingDirector',
        'AcademyDirector',
        'CreditManager',
        'CreditTeamManager',
        'Inactive',
        'NorthCoordinator',
        'SouthCoordinator',
        'Trainer',
        'Trainee',
        'RealEstateManager',
        'RealEstateAgent',
        '3D Designer',
    ];

    private function getAllowedRolesToRegister()
    {
        $allowedByHierarchy = $this->allowedRoleNamesForCurrentUser();
        $filtered = array_values(array_intersect(self::REGISTRABLE_ROLE_NAMES, $allowedByHierarchy));

        return Role::whereIn('name', $filtered)->orderBy('display_name', 'asc')->get();
    }

    /**
     * Full list of registrable roles for UI selection. Each role is tagged with a
     * `disabled` flag so the frontend can display roles the user cannot assign
     * as locked instead of hiding them. Validation continues to rely on
     * getAllowedRolesToRegister().
     */
    private function getAllRegistrableRolesWithDisabled()
    {
        $allowed = array_flip($this->allowedRoleNamesForCurrentUser());

        return Role::whereIn('name', self::REGISTRABLE_ROLE_NAMES)
            ->orderBy('display_name', 'asc')
            ->get()
            ->map(function (Role $role) use ($allowed) {
                $role->disabled = !isset($allowed[$role->name]);
                return $role;
            });
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        $user_role = $user->getRoleNames()->first();

        // For DE, DDJ and CreditTeamManager, filter by team hierarchy
        $filterByTeam = in_array($user_role, ['TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager']);
        $subordinateIds = null;

        if ($filterByTeam) {
            if ($user_role === 'JuniorDistrictDirector' || $user_role === 'CreditTeamManager') {
                $subordinates = $user->getAllSubordinates();
            } else {
                // DE sees only direct subordinates
                $subordinates = $user->getDirectSubordinates();
            }
            $subordinateIds = $subordinates->pluck('id')->toArray();
        }

        if ($filterByTeam) {
            if ($user_role == 'CreditTeamManager') {
                // CreditTeamManager sees full subtree, all role types present below her
                $filterFn = fn($collection) => $collection->filter(fn($m) => in_array($m->id, $subordinateIds))->values();
                $consultants               = $filterFn($this->getMembersFromRoles(['Consultant']));
                $team_directors            = $filterFn($this->getMembersFromRoles(['TeamDirector']));
                $junior_district_directors = $filterFn($this->getMembersFromRoles(['JuniorDistrictDirector']));
                $credit_team_managers      = $filterFn($this->getMembersFromRoles(['CreditTeamManager']));
            } else {
                // DE and DDJ logic (unchanged)
                $consultants = $this->getMembersFromRoles(['Consultant']);
                $consultants = $consultants->filter(function($member) use ($subordinateIds) {
                    return in_array($member->id, $subordinateIds);
                })->values();

                if ($user_role == 'JuniorDistrictDirector') {
                    // DDJ can see Team Directors under them
                    $team_directors = $this->getMembersFromRoles(['TeamDirector']);
                    $team_directors = $team_directors->filter(function($member) use ($subordinateIds) {
                        return in_array($member->id, $subordinateIds);
                    })->values();
                } else {
                    // DE doesn't see Team Directors
                    $team_directors = collect();
                }
                $credit_team_managers = collect();
            }

            if ($user_role !== 'CreditTeamManager') {
                $junior_district_directors = collect();
            }
            $coordinators = collect();
            $north_coordinators = collect();
            $south_coordinators = collect();
            $ceos = collect();
            $operations_directors = collect();
            $national_coordinators = collect();
            $financial_directors = collect();
            $administrative_coordinators = collect();
            $marketing_directors = collect();
            $academy_directors = collect();
            $designers = collect();
            $credit_managers = collect();
            $internal_members = collect();
            $inactive_members = collect();
            $trainees = collect();
            $trainers = collect();
        } else {
            // Original logic for non-DE/DDJ roles
            $consultants = $this->getMembersFromRoles(['Consultant']);
            $team_directors = $this->getMembersFromRoles(['TeamDirector']);
            $junior_district_directors = $this->getMembersFromRoles(['JuniorDistrictDirector']);
            $coordinators = $this->getMembersFromRoles(['Coordinator']);
            $north_coordinators = $this->getMembersFromRoles(['NorthCoordinator']);
            $south_coordinators = $this->getMembersFromRoles(['SouthCoordinator']);
            $ceos = $this->getMembersFromRoles(['CEO']);
            $operations_directors = $this->getMembersFromRoles(['OperationsDirector']);
            $national_coordinators = $this->getMembersFromRoles(['NationalCoordinator']);
            $financial_directors = $this->getMembersFromRoles(['FinancialDirector']);
            $administrative_coordinators = $this->getMembersFromRoles(['AdministrativeCoordinator']);
            $marketing_directors = $this->getMembersFromRoles(['MarketingDirector']);
            $academy_directors = $this->getMembersFromRoles(['AcademyDirector']);
            // LF-1437 — sem grupo próprio, uma Designer 3D registada sem «interno»
            // não aparecia em lado nenhum da Equipa (nem para editar/arquivar).
            $designers = $this->getMembersFromRoles([VisualDesignerAccess::ROLE]);
            $credit_managers = $this->getMembersFromRoles(['CreditManager']);
            $credit_team_managers = $this->getMembersFromRoles(['CreditTeamManager']);

            // Internal members based on is_interno field instead of roles
            $internal_members = User::where('is_interno', true)->with('roles')->get();
            $internal_members->each(function ($member) {
                $member->role = $member->roles->pluck('display_name')->first();
                if (!$member->id) {
                    $member->id = $member->getKey();
                }
                $member->setVisible(self::MEMBER_LIST_FIELDS);
            });

            $inactive_members = $this->getMembersFromRoles(['Inactive']);

            // Get trainees with their candidate info
            $trainees = User::role('Trainee')->with(['roles'])->get();
            $trainees->each(function ($member) {
                $member->role = $member->roles->pluck('display_name')->first();
                if (!$member->id) {
                    $member->id = $member->getKey();
                }
                // Get associated trainee and candidate info
                $trainee = AcademyTrainee::where('user_id', $member->id)->first();
                $member->candidate_id = $trainee?->candidate_id;
                $member->setVisible(self::MEMBER_LIST_FIELDS);
            });

            // Get trainers
            $trainers = User::role('Trainer')->with(['roles'])->get();
            $trainers->each(function ($member) {
                $member->role = $member->roles->pluck('display_name')->first();
                if (!$member->id) {
                    $member->id = $member->getKey();
                }
                $member->setVisible(self::MEMBER_LIST_FIELDS);
            });
        }

        // Get active status for policies
        $activeStatus = \App\Models\PolicyStatus::where('slug', 'active')->first();

        // LF-100196 (decisão do André, 29/09) — o valor de carteira só vai a
        // quem o pode ver: CEO/SuperAdmin/Direção Financeira de toda a gente,
        // DE/DDJ só da própria estrutura, os outros papéis de /equipa de
        // ninguém. Quem não o pode ver nem o recebe calculado — esconder no
        // ecrã não chegava, a resposta levava-o a todos.
        $walletValuesFor = \App\Http\Middleware\DashboardAccess::walletValuesFor($user);

        // Calculate wallet value for each user
        $calculateWalletValue = function($users) use ($activeStatus, $walletValuesFor) {
            return $users->map(function($user) use ($activeStatus, $walletValuesFor) {
                if ($walletValuesFor !== true && ! in_array((int) $user->id, $walletValuesFor, true)) {
                    return $user;
                }

                $walletValue = \App\Models\Policy::where('user_id', $user->id)
                    ->where('policy_status_id', $activeStatus->id ?? 0)
                    ->whereNull('cancel_date')
                    ->where('current_payment_status', '!=', 'cancelled')
                    ->get()
                    ->sum(fn($policy) => $policy->getValorCarteira());

                $user->wallet_value = round($walletValue, 2);
                return $user;
            });
        };

        $consultants = $calculateWalletValue($consultants);
        $team_directors = $calculateWalletValue($team_directors);
        $junior_district_directors = $calculateWalletValue($junior_district_directors);
        $coordinators = $calculateWalletValue($coordinators);
        $north_coordinators = $calculateWalletValue($north_coordinators);
        $south_coordinators = $calculateWalletValue($south_coordinators);
        $ceos = $calculateWalletValue($ceos);
        $operations_directors = $calculateWalletValue($operations_directors);
        $national_coordinators = $calculateWalletValue($national_coordinators);
        $financial_directors = $calculateWalletValue($financial_directors);
        $administrative_coordinators = $calculateWalletValue($administrative_coordinators);
        $marketing_directors = $calculateWalletValue($marketing_directors);
        $academy_directors = $calculateWalletValue($academy_directors);
        $designers = $calculateWalletValue($designers);
        $credit_managers = $calculateWalletValue($credit_managers);
        $credit_team_managers = $calculateWalletValue($credit_team_managers ?? collect());
        $internal_members = $calculateWalletValue($internal_members);
        $inactive_members = $calculateWalletValue($inactive_members);
        $trainees = $calculateWalletValue($trainees);
        $trainers = $calculateWalletValue($trainers);

        // LF-100320 — a listagem nunca mostra o IBAN; o payload também não o
        // leva, a nenhum papel (antes ia o de cada linha, para DE/DDJ incluído).
        foreach ([$consultants, $team_directors, $junior_district_directors, $coordinators,
            $north_coordinators, $south_coordinators, $ceos, $operations_directors,
            $national_coordinators, $financial_directors, $administrative_coordinators,
            $marketing_directors, $academy_directors, $credit_managers, $credit_team_managers,
            $internal_members, $inactive_members, $trainees, $trainers, $designers] as $members) {
            $members->each(fn ($member) => $member->makeHidden(['iban']));
        }

        return Inertia::render('Staff/Display', [
            'internal_members' => $internal_members,
            'consultants' => $consultants,
            'team_directors' => $team_directors,
            'junior_district_directors' => $junior_district_directors,
            'coordinators' => $coordinators,
            'north_coordinators' => $north_coordinators,
            'south_coordinators' => $south_coordinators,
            'ceos' => $ceos,
            'operations_directors' => $operations_directors,
            'national_coordinators' => $national_coordinators,
            'financial_directors' => $financial_directors,
            'administrative_coordinators' => $administrative_coordinators,
            'marketing_directors' => $marketing_directors,
            'academy_directors' => $academy_directors,
            'credit_managers' => $credit_managers,
            'credit_team_managers' => $credit_team_managers,
            'inactive_members' => $inactive_members,
            'trainees' => $trainees,
            'trainers' => $trainers,
            'designers' => $designers,
            // LF-1399 — o botão «Comissões da equipa» (a mesma regra do `role:` da rota).
            'canSeeTeamCommissions' => \App\Support\HierarchyFinanceScope::allows($user),
            // LF-1394 — a alteração em massa (null = este papel não muda nada).
            'bulkChange' => $this->bulkChangeProps($user),
        ]);
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render("Staff/Create", ['roles' => $this->getAllRegistrableRolesWithDisabled(), 'commissionTypes' => CommissionType::all(), 'possibleSupervisors' => $this->getAllowedSupervisors(), 'possibleResponsiblePersons' => $this->getAllowedResponsiblePersons(), 'possibleCreditManagers' => $this->getPossibleCreditManagers()]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $allowed_roles_names = $this->getAllowedRolesToRegister();

        // Convert empty strings to null for optional fields; normalize email to lowercase for storage and unique check (user may type either case)
        $request->merge([
            'supervisor' => $request->supervisor === '' ? null : $request->supervisor,
            'responsible_person' => $request->responsible_person === '' ? null : $request->responsible_person,
            'default_credit_manager' => $request->default_credit_manager === '' ? null : $request->default_credit_manager,
            'agent_code' => $request->agent_code === '' ? null : $request->agent_code,
            'email' => $request->email ? Str::lower($request->email) : '',
        ]);

        $isDesigner = $this->requestedRoleIsDesigner($request);

        // LF-100429: para a Designer 3D chegam o nome e o email; sem data de
        // entrada, conta a de hoje (o histórico de cargos precisa de uma). Os
        // campos que não se gravam também não se validam: um código de agente
        // repetido, escrito antes de mudar o cargo e agora escondido, não pode
        // travar o registo.
        if ($isDesigner) {
            $request->merge([
                'register_date' => $request->filled('register_date') ? $request->register_date : Carbon::now()->format('Y-m-d'),
                'agent_code' => null,
                'supervisor' => null,
                'default_credit_manager' => null,
            ]);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:' . User::class,
            'role' => ['required', Rule::in($allowed_roles_names->pluck('id')->map(fn($id) => (string)$id)->toArray())],
            ...$this->profileFieldRules($isDesigner),
            'register_date' => 'required|date',
            'agent_code' => 'nullable|string|max:50|unique:users,agent_code',
            'supervisor' => 'nullable|string|exists:users,id',
            'responsible_person' => 'nullable|string|exists:users,id',
            'default_credit_manager' => ['nullable', 'string', 'exists:users,id', $this->defaultCreditManagerRule()],
            'is_interno' => 'nullable|boolean',
            'can_access_insurance' => 'nullable|boolean',
            'morada' => 'nullable|string|max:500',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:16384',
        ]);


        // Handle photo upload
        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('photos', 'public');
        }

        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'password' => Str::random(32), // Random password - user will set via email (hashed cast handles hashing)
            'supervisor_id' => $request->supervisor,
            'phone_number' => $request->phone_number,
            'taxpayer_number' => $request->taxpayer_number,
            'entry_responsible_id' => $request->responsible_person,
            'birth_date' => $request->birth_date,
            'iban' => $request->iban,
            'api_token' => Str::random(60),
            'register_date' => $request->register_date,
            'agent_code' => $request->agent_code,
            'is_interno' => $request->has('is_interno') ? (bool) $request->is_interno : false,
            // LF-1393 — a pessoa criada como «Interno (pagamento de salário)»
            // entra nos Pagamentos internos como hoje: o valor inicial de
            // «recebe salário» é essa caixa. Depois muda só pelo interruptor da
            // ficha (com histórico). «Recebe comissões» começa ligado (default).
            'receives_salary' => $request->has('is_interno') ? (bool) $request->is_interno : false,
            // Defaults to true so insurance access is unchanged unless the admin
            // explicitly creates a credit-only user (e.g. under a Gestor de Crédito).
            'can_access_insurance' => $request->has('can_access_insurance') ? (bool) $request->can_access_insurance : true,
            'default_credit_manager_id' => $request->default_credit_manager ?: null,
            'morada' => $request->morada,
            'photo' => $photoPath,
        ];

        if ($isDesigner) {
            $data = array_merge($data, self::DESIGNER_DISCARDED_ON_REGISTER);
        }

        $role_name = Role::where('id', $request->role)->first()->name;
        if ($role_name == 'Consultant') {
            $data['unlock_start_date'] = $request->register_date;
        } else if ($role_name == 'TeamDirector') {
            $data['unlock_start_date'] = $request->register_date;
            $data['team_unlock_start_date'] = $request->register_date;
        }


        $user = User::create($data);

        if ($data['supervisor_id']) {
            Supervision::create([
                'user_id' => $user->id,
                'supervisor_id' => $request->supervisor,
                'start_date' => Carbon::now(),
                'end_date' => null,
            ]);
        }

        $user->assignRole($role_name);

        // When staff is created directly with the Trainee role (skipping the
        // normal AcademyCandidate::register pipeline) make sure the academy
        // record is created so the user shows up in /academia/formandos.
        if ($role_name === 'Trainee') {
            AcademyTrainee::ensureRecordFor($user);
        }

        // Create initial role history entry
        RoleHistory::create([
            'user_id' => $user->id,
            'role_name' => $role_name,
            'start_date' => $request->register_date,
            'end_date' => null,
            'changed_by_user_id' => Auth::id(),
        ]);

        event(new Registered($user));

        // Send new user registered notification
        try {
            \App\Services\EmailNotificationService::send('new_user_registered', [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_email' => $user->email,
                'role' => $role_name,
            ], $user);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send new user registered notification: ' . $e->getMessage());
        }

        // Send set password email to new user
        UserPasswordService::sendSetPasswordEmail($user, false);

        return redirect()->intended(route('staff'));
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = User::findOrFail($id);

        // LF-100320 — um DE/DDJ só abre a ficha de quem é da sua equipa. Antes
        // recebia 200 para qualquer id (CEO incluído), com IBAN e NIF no payload.
        $this->assertTeamDirectorReachesTarget($user, 'Só pode consultar membros da sua equipa.');

        $user->role = $user->getRoleNames()->first();
        // LF-1493 — a ficha só precisa de saber se há cartão e se o pode gerir;
        // o ficheiro vai pela rota autenticada.
        $user->setAttribute('has_business_card', (bool) $user->business_card_path);
        $user->setAttribute('can_manage_business_card', BusinessCardController::canManage(Auth::user(), $user));

        // Get supervisors and responsible persons, excluding the current user
        // Convert $id to integer for proper comparison
        $userId = (int) $id;

        $possibleSupervisors = $this->getAllowedSupervisors()->filter(function($supervisor) use ($userId) {
            return (int) $supervisor->id !== $userId;
        })->values();

        // LF-1397 — o supervisor já atribuído tem de existir como opção do
        // seletor, qualquer que seja o cargo dele. A lista só leva os cargos que
        // podem liderar equipa; quem tem outro (consultor, Diretor Financeiro,
        // cargo mudado depois) deixava o <select> sem opção para o valor e a
        // ficha mostrava «Sem Supervisor(a)» ao lado de um histórico com essa
        // pessoa como atual.
        if ($user->supervisor_id && (int) $user->supervisor_id !== $userId && ! $possibleSupervisors->contains(fn ($p) => (int) $p->id === (int) $user->supervisor_id)) {
            $assigned = User::with('roles')->find($user->supervisor_id);
            if ($assigned) {
                $assigned->role = $assigned->roles->pluck('display_name')->first();
                $assigned->setVisible(self::MEMBER_LIST_FIELDS);
                $possibleSupervisors = $possibleSupervisors->push($assigned)->values();
            }
        }

        // getAllowedResponsiblePersons returns an array, so convert to collection first
        $possibleResponsiblePersons = collect($this->getAllowedResponsiblePersons())
            ->filter(function($person) use ($userId) {
                return (int) $person->id !== $userId;
            })
            ->values();

        // Load role history for this user
        $roleHistory = RoleHistory::where('user_id', $user->id)
            ->with('changedBy:id,name')
            ->orderBy('start_date', 'desc')
            ->get()
            ->map(fn($rh) => [
                'id' => $rh->id,
                'role_name' => $rh->role_name,
                'start_date' => $rh->start_date?->format('Y-m-d'),
                'end_date' => $rh->end_date?->format('Y-m-d'),
                'changed_by' => $rh->changedBy?->name,
                'notes' => $rh->notes,
            ]);

        // Load wallet threshold history for this user
        $thresholdHistory = WalletThresholdHistory::where('user_id', $user->id)
            ->with('changedBy:id,name')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn($th) => [
                'id' => $th->id,
                'old_value' => $th->old_value,
                'new_value' => $th->new_value,
                'changed_by' => $th->changedBy?->name,
                'created_at' => $th->created_at?->format('Y-m-d H:i:s'),
            ]);

        $authUser = Auth::user();
        $canOverrideWallet = $authUser->hasAnyRole(['CEO', 'FinancialDirector']);

        // Per-process fee exception for a Gestor(a) de Crédito. The general rate
        // stays in Definições de Comissões; this is only the exception for her.
        $canOverrideCreditGcFee = $authUser->hasAnyRole(['CEO', 'SuperAdmin', 'FinancialDirector']);
        $creditGcProcessFee = null;
        if ($user->hasRole('CreditTeamManager')) {
            $exception = CommissionSetting::getCreditGcProcessFeeException($user);
            $creditGcProcessFee = [
                'default' => $this->rateToPercentString(CommissionSetting::getCreditGcProcessFeeRate()),
                'exception' => $exception !== null ? $this->rateToPercentString($exception) : '',
            ];
        }

        $canEditAgentCode = $authUser->hasAnyRole([
            'AdministrativeCoordinator',
            'NationalCoordinator',
            'OperationsDirector',
            'SuperAdmin',
            'CEO',
        ]);

        // Only CEO and SuperAdmin get full edit access. Everyone else falls back
        // to readOnly, with narrow exceptions for wallet overrides (CEO + FinancialDirector),
        // agent_code (above list), and role changes (DDJ + TeamDirector over subordinates).
        $hasFullEdit = $authUser->hasAnyRole(['CEO', 'SuperAdmin']);
        $readOnly = !$hasFullEdit;

        // DDJ and TeamDirector do not see professional information.
        $canViewProfessional = !$authUser->hasAnyRole(['JuniorDistrictDirector', 'TeamDirector']);

        // DDJ/TD can change the role of their own subordinates; AdministrativeCoordinator
        // can change the role of anyone ranked below them. In both cases the new role
        // is further filtered by hierarchy on submit.
        $canEditRole = $hasFullEdit || $this->canEditRoleOf($authUser, $user);

        // Load supervision history
        $supervisionHistory = Supervision::where('user_id', $user->id)
            ->with('supervisor:id,name')
            ->orderBy('start_date', 'desc')
            ->get()
            ->map(fn($s) => [
                'id' => $s->id,
                'supervisor_name' => $s->supervisor?->name ?? 'N/A',
                'start_date' => $s->start_date,
                'end_date' => $s->end_date,
                'is_current' => $s->isCurrent(),
            ]);

        // LF-100320 — o DE/DDJ limitado à equipa não recebe o que só as
        // Informações Profissionais e os seletores de supervisor/responsável
        // usam: as listas globais de pessoas e o IBAN. A página nunca os mostra
        // a estes papéis; o payload também não os deve levar. Um CEO/SuperAdmin
        // que acumule DE/DDJ fica de fora do corte: tem edição total e o update
        // completo exige o IBAN, que o formulário reenvia tal como o recebeu.
        $restrictedToTeam = $this->isTeamRestricted($authUser);
        if ($restrictedToTeam) {
            $possibleSupervisors = collect();
            $possibleResponsiblePersons = collect();
            // LF-1393 — nem os interruptores de pagamento (payFlags vai a null).
            $user->makeHidden(['iban', 'receives_salary', 'receives_commissions']);
        }

        return Inertia::render("Staff/Edit", [
            'user' => $user,
            'roles' => $this->getAllRegistrableRolesWithDisabled(),
            'allowedRoleNames' => $this->allowedRoleNamesForCurrentUser(),
            'possibleSupervisors' => $possibleSupervisors,
            'possibleResponsiblePersons' => $possibleResponsiblePersons,
            'possibleCreditManagers' => $restrictedToTeam
                ? collect()
                : $this->getPossibleCreditManagers()->filter(fn($gc) => (int) $gc->id !== $userId)->values(),
            'roleHistory' => $roleHistory,
            'thresholdHistory' => $thresholdHistory,
            'supervisionHistory' => $supervisionHistory,
            'canOverrideWallet' => $canOverrideWallet,
            'canOverrideCreditGcFee' => $canOverrideCreditGcFee,
            'creditGcProcessFee' => $creditGcProcessFee,
            'canEditAgentCode' => $canEditAgentCode,
            'canViewProfessional' => $canViewProfessional,
            'canEditRole' => $canEditRole,
            // LF-1506 (revisão) — o histórico de cargos é editável só quando as
            // rotas staff.role-history.* deixam (roleHistoryRefusal).
            'canManageRoleHistory' => $this->roleHistoryRefusal($user) === null,
            'pdeadsCourse' => $this->pdeadsCoursePayload($user),
            // LF-1393 — «recebe comissões» / «recebe salário» com histórico.
            // DE/DDJ limitados à equipa não veem a parte salarial.
            'payFlags' => $restrictedToTeam ? null : PayFlags::payload($user, $authUser),
            'emailVerification' => $this->emailVerificationPayload($user, $hasFullEdit),
            'readOnly' => $readOnly,
            // LF-336: the confirmation popup only asks about this user's OWN supervisor,
            // so nothing on screen warns that saving is about to detach their whole team
            // — irreversibly, and traced only in the log. Both values are computed here
            // from the same constants the hook uses, so the rank table is never mirrored
            // in JavaScript.
            'teamSize' => User::where('supervisor_id', $user->id)->count(),
            'demotingRoleIds' => $this->demotingRoleIdsFor($user),
        ]);
    }

    /**
     * LF-1411 — quem pode marcar «já fez o curso PDEADS»: quem gere a equipa
     * e, desde o LF-1654 (André 09/11), a Diretora Financeira, que renova o
     * curso todos os anos e grava a nova data. A rota já exige o acesso a
     * /equipa; a Gestora de Crédito fica de fora (vê a ficha, não a altera), e
     * o DE e o DDJ só marcam quem é da sua equipa (a mesma regra de abrir a ficha).
     */
    private const PDEADS_COURSE_ROLES = [
        'CEO',
        'SuperAdmin',
        'OperationsDirector',
        'NationalCoordinator',
        'AdministrativeCoordinator',
        'TeamDirector',
        'JuniorDistrictDirector',
        'FinancialDirector',
    ];

    private function canMarkPdeadsCourse(User $target): bool
    {
        $authUser = Auth::user();
        if (!$authUser || !$authUser->hasAnyRole(self::PDEADS_COURSE_ROLES)) {
            return false;
        }
        if ($this->isTeamRestricted($authUser)) {
            return $authUser->getTeamMembers()->contains('id', $target->id);
        }

        return true;
    }

    private function pdeadsCoursePayload(User $user): array
    {
        return [
            'done' => (bool) $user->pdeads_course_done,
            'on' => $user->pdeads_course_on?->format('Y-m-d'),
            'marked_by_name' => $user->pdeads_course_marked_by_id
                ? User::whereKey($user->pdeads_course_marked_by_id)->value('name')
                : null,
            'marked_at' => $user->pdeads_course_marked_at?->format('d/m/Y H:i'),
            'can_edit' => $this->canMarkPdeadsCourse($user),
        ];
    }

    /**
     * LF-1411 — grava «fez o curso PDEADS» (sim/não e data opcional) e quem o
     * marcou. Rota própria: a ficha completa continua só do CEO.
     */
    public function updatePdeadsCourse(Request $request, string $id)
    {
        $user = User::findOrFail($id);

        if (!$this->canMarkPdeadsCourse($user)) {
            abort(403, 'Não tem permissão para alterar o curso PDEADS desta pessoa.');
        }

        $validated = $request->validate([
            'done' => ['required', 'boolean'],
            'on' => ['nullable', 'date', 'before_or_equal:today'],
        ], [
            'on.date' => 'Indique uma data válida.',
            'on.before_or_equal' => 'A data do curso não pode ser futura.',
        ]);

        $done = (bool) $validated['done'];
        $user->forceFill([
            'pdeads_course_done' => $done,
            // Sem curso feito não há data a guardar.
            'pdeads_course_on' => $done ? ($validated['on'] ?? null) : null,
            'pdeads_course_marked_by_id' => Auth::id(),
            'pdeads_course_marked_at' => now(),
        ])->save();

        return redirect()->back()->with('success', 'Curso PDEADS atualizado com sucesso!');
    }

    /**
     * LF-1393 — liga/desliga «recebe comissões» ou «recebe salário» a partir
     * de um mês. Fica no histórico (user_pay_flag_changes): antes, depois, mês,
     * quem e quando. Rota própria, como o curso PDEADS: a ficha completa
     * continua só do CEO, e isto é do CEO e da Diretora Financeira
     * (PayFlags::EDITOR_ROLES), as mesmas pessoas dos salários e da carteira.
     *
     * Recusas, todas antes de escrever:
     *  - outro papel: 403;
     *  - a própria pessoa: 403 (ninguém liga o seu próprio pagamento);
     *  - mês anterior ao mês passado: só se mexe no mês que se está a fechar
     *    e para a frente — os anteriores já foram gerados e pagos;
     *  - comissões num mês já pago (CommissionMonthLock): o pagamento não
     *    volta atrás, a ficha não pode dizer o contrário;
     *  - o valor já é esse nesse mês: nada a registar.
     */
    public function updatePayFlag(Request $request, string $id)
    {
        $actor = Auth::user();
        // Antes de procurar a pessoa: quem não pode, não fica a saber que ids existem.
        if (!PayFlags::canEdit($actor)) {
            abort(403, 'Apenas o CEO e a Direção Financeira podem alterar «recebe comissões» e «recebe salário».');
        }
        $target = User::findOrFail($id);
        if ((int) $actor->id === (int) $target->id) {
            abort(403, 'Não pode alterar os seus próprios interruptores de comissões e salário.');
        }

        $minFrom = Carbon::now()->startOfMonth()->subMonthNoOverflow();
        $validated = $request->validate([
            'flag' => ['required', Rule::in(PayFlags::FLAGS)],
            'value' => ['required', 'boolean'],
            'from' => ['required', 'date_format:Y-m'],
        ], [
            'from.required' => 'Indique o mês a partir do qual vale.',
            'from.date_format' => 'Indique o mês no formato AAAA-MM.',
        ]);

        $from = Carbon::createFromFormat('Y-m-d', $validated['from'] . '-01')->startOfDay();
        if ($from->lt($minFrom)) {
            throw ValidationException::withMessages([
                'from' => 'O mês não pode ser anterior a ' . $minFrom->format('m/Y') . '.',
            ]);
        }

        $flag = $validated['flag'];
        $value = (bool) $validated['value'];

        if ($flag === PayFlags::COMMISSIONS) {
            for ($m = $from->copy(); $m->lte(Carbon::now()->startOfMonth()); $m->addMonthNoOverflow()) {
                if (CommissionMonthLock::isLocked($m->year, $m->month)) {
                    throw ValidationException::withMessages([
                        'from' => 'As comissões de ' . $m->format('m/Y') . ' já foram pagas: escolha um mês seguinte.',
                    ]);
                }
            }
        }

        // Nada a registar só se já é esse o valor E não há nada agendado
        // depois que esta alteração viesse sobrepor (LOW-4 do #822).
        if (!PayFlags::wouldChange($target, $flag, $from, $value)) {
            throw ValidationException::withMessages([
                'value' => 'Já está ' . ($value ? 'ligado' : 'desligado') . ' em ' . $from->format('m/Y') . '.',
            ]);
        }

        PayFlags::set($target, $flag, $value, $from, $actor);

        Log::info('LF-1393 pay flag changed', [
            'target_user' => $target->id,
            'flag' => $flag,
            'value' => $value,
            'from' => $from->toDateString(),
            'changed_by' => $actor->id,
        ]);

        return redirect()->back()->with('success', 'Interruptor atualizado com sucesso!');
    }

    /**
     * LF-100154 — o estado da verificação do email na ficha. Só para quem tem
     * edição total (CEO/SuperAdmin): é também quem pode marcar.
     */
    private function emailVerificationPayload(User $user, bool $hasFullEdit): ?array
    {
        if (!$hasFullEdit) {
            return null;
        }

        return [
            'verified_at' => $user->email_verified_at?->format('d/m/Y H:i'),
            'pending_email' => $user->pending_email,
        ];
    }

    /**
     * LF-100154 — marca o email da conta como verificado e descarta um email
     * novo por confirmar. O caminho de volta de quem ficou por verificar
     * (link que não chega, endereço mal escrito). Só CEO e SuperAdmin.
     */
    public function markEmailVerified(string $id)
    {
        if (!Auth::user()?->hasAnyRole(['CEO', 'SuperAdmin'])) {
            abort(403, 'Só o CEO ou o SuperAdmin podem marcar um email como verificado.');
        }

        $user = User::findOrFail($id);
        $user->forceFill([
            'email_verified_at' => $user->email_verified_at ?? now(),
            'pending_email' => null,
        ])->save();

        Log::info('LF-100154: email marcado como verificado por um administrador.', [
            'user_id' => $user->id,
            'by_user_id' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Email marcado como verificado.');
    }

    /**
     * LF-336: role ids that, FOR THIS USER'S CURRENT ROLE, would make
     * detachTeamIfDemoted() dissolve their team. Used to warn in the UI before saving.
     * Mirrors that method's condition exactly — change one, change the other.
     */
    private function demotingRoleIdsFor(User $user): array
    {
        $oldRoleName = $user->getRoleNames()->first();
        if ($oldRoleName === null) {
            return [];
        }

        $oldRank = self::ROLE_RANKS[$oldRoleName] ?? PHP_INT_MAX;

        return Role::all()
            ->filter(function ($role) use ($oldRoleName, $oldRank) {
                if ($role->name === $oldRoleName) {
                    return false;
                }
                $newRank = self::ROLE_RANKS[$role->name] ?? PHP_INT_MAX;

                return ($newRank > $oldRank || $role->name === VisualDesignerAccess::ROLE)
                    && !in_array($role->name, self::SUPERVISOR_CAPABLE_ROLES, true);
            })
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        $authUser = Auth::user();

        // DDJ and TeamDirector can only change the role of their own subordinates.
        if ($this->isTeamRestricted($authUser)) {
            $this->assertTeamDirectorReachesTarget($user, 'Só pode alterar cargos de membros da sua equipa.');

            $allowedRolesForChange = $this->getAllowedRolesToRegister();
            $request->validate([
                'role' => ['required', Rule::in($allowedRolesForChange->pluck('id')->map(fn ($id) => (string) $id)->toArray())],
            ]);

            $newRoleName = Role::where('id', $request->role)->first()?->name;
            if ($newRoleName) {
                $this->applyRoleChange($user, $newRoleName);
            }

            return redirect()->back()->with('success', 'Cargo atualizado com sucesso!');
        }

        // AdministrativeCoordinator can always edit agent_code; the role field is only
        // editable when the target ranks strictly below them in the hierarchy.
        if ($authUser->hasRole('AdministrativeCoordinator') && !$authUser->hasAnyRole(['CEO', 'SuperAdmin'])) {
            $canChangeRole = $this->targetIsBelowCurrentUserRank($user);

            $rules = [
                'agent_code' => ['nullable', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($user->id)],
            ];
            if ($canChangeRole) {
                $allowedRolesForChange = $this->getAllowedRolesToRegister();
                $rules['role'] = ['required', Rule::in($allowedRolesForChange->pluck('id')->map(fn ($id) => (string) $id)->toArray())];
            }
            $request->validate($rules);

            $newAgentCode = $request->agent_code === '' ? null : $request->agent_code;
            if ($user->agent_code !== $newAgentCode) {
                $user->agent_code = $newAgentCode;
                $user->save();
            }

            if ($canChangeRole && $request->role) {
                $newRoleName = Role::where('id', $request->role)->first()?->name;
                if ($newRoleName) {
                    $this->applyRoleChange($user, $newRoleName);
                }
            }

            return redirect()->back()->with('success', 'Utilizador atualizado com sucesso!');
        }

        // LF-1506 — NationalCoordinator: agent_code for anyone (as before), and the
        // role only for people in their own network (nationalCoordinatorCanChangeRoleOf).
        // The form always sends the current role back, so only an actual change
        // is checked: outside the network it is refused with 403 and nothing is saved.
        if ($this->isNationalCoordinatorRestricted($authUser)) {
            $currentRoleId = Role::where('name', $user->getRoleNames()->first())->value('id');
            $wantsRoleChange = $request->filled('role') && (string) $request->role !== (string) $currentRoleId;

            if ($wantsRoleChange && !$this->nationalCoordinatorCanChangeRoleOf($user)) {
                abort(403, 'Só pode alterar cargos de pessoas da sua rede.');
            }

            $rules = [
                'agent_code' => ['nullable', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($user->id)],
            ];
            if ($wantsRoleChange) {
                $allowedRolesForChange = $this->getAllowedRolesToRegister();
                $rules['role'] = ['required', Rule::in($allowedRolesForChange->pluck('id')->map(fn ($id) => (string) $id)->toArray())];
            }
            $request->validate($rules);

            $newAgentCode = $request->agent_code === '' ? null : $request->agent_code;
            if ($request->has('agent_code') && $user->agent_code !== $newAgentCode) {
                $user->agent_code = $newAgentCode;
                $user->save();
            }

            if ($wantsRoleChange) {
                $newRoleName = Role::where('id', $request->role)->first()?->name;
                if ($newRoleName) {
                    $this->applyRoleChange($user, $newRoleName);
                }
            }

            return redirect()->back()->with('success', 'Utilizador atualizado com sucesso!');
        }

        // OperationsDirector can only edit the agent_code field.
        // AdministrativeCoordinator and NationalCoordinator are handled above.
        $agentCodeOnlyRoles = ['OperationsDirector'];
        if ($authUser->hasAnyRole($agentCodeOnlyRoles) && !$authUser->hasAnyRole(['CEO', 'SuperAdmin'])) {
            $request->validate([
                'agent_code' => ['nullable', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($user->id)],
            ]);

            $newAgentCode = $request->agent_code === '' ? null : $request->agent_code;
            if ($user->agent_code !== $newAgentCode) {
                $user->agent_code = $newAgentCode;
                $user->save();
            }

            return redirect()->back()->with('success', 'Código de agente atualizado!');
        }

        // FinancialDirector can only manage carteira overrides (wallet_force_unlocked
        // and wallet_personal_unlock_threshold) — bypass full validation
        if (Auth::user()->hasRole('FinancialDirector') && !Auth::user()->hasRole('CEO')) {
            if ($request->has('wallet_force_unlocked')) {
                $newForceUnlocked = (bool) $request->wallet_force_unlocked;
                if ($user->wallet_force_unlocked !== $newForceUnlocked) {
                    $note = $newForceUnlocked
                        ? 'Override manual: carteira desbloqueada pela Diretora Financeira'
                        : 'Override manual removido: desbloqueio automático restaurado';
                    WalletThresholdHistory::create([
                        'user_id' => $user->id,
                        'old_value' => $user->wallet_force_unlocked ? 1 : 0,
                        'new_value' => $newForceUnlocked ? 1 : 0,
                        'changed_by_user_id' => Auth::id(),
                        'notes' => $note,
                        'created_at' => Carbon::now(),
                    ]);
                    $user->wallet_force_unlocked = $newForceUnlocked;
                }
            }

            if ($request->has('wallet_personal_unlock_threshold')) {
                $oldThreshold = $user->wallet_personal_unlock_threshold;
                $newThreshold = $request->wallet_personal_unlock_threshold !== '' && $request->wallet_personal_unlock_threshold !== null
                    ? (int) $request->wallet_personal_unlock_threshold
                    : null;
                if ($oldThreshold != $newThreshold) {
                    WalletThresholdHistory::create([
                        'user_id' => $user->id,
                        'old_value' => $oldThreshold,
                        'new_value' => $newThreshold,
                        'changed_by_user_id' => Auth::id(),
                        'created_at' => Carbon::now(),
                    ]);
                    $user->wallet_personal_unlock_threshold = $newThreshold;
                }
            }

            $this->applyCreditGcProcessFeeException($user, $request);

            $user->save();
            return redirect()->route('staff.edit', $user->id)->with('success', 'Alterações guardadas!');
        }

        // Lightweight save from the supervisor-confirmation popup (CEO/SuperAdmin only).
        // Only the role and supervisor change here, so we deliberately skip the full
        // profile validation (IBAN, birth date, etc.) — otherwise agents with an
        // incomplete profile could never have their role/supervisor updated.
        if ($request->boolean('supervisor_confirmation') && $authUser->hasAnyRole(['CEO', 'SuperAdmin'])) {
            $allowedRolesForChange = $this->getAllowedRolesToRegister();
            $request->merge([
                'supervisor' => $request->supervisor === '' ? null : $request->supervisor,
            ]);
            $request->validate([
                'role' => ['required', Rule::in($allowedRolesForChange->pluck('id')->map(fn ($id) => (string) $id)->toArray())],
                'supervisor' => ['nullable', 'string', 'exists:users,id'],
            ]);

            $newRoleName = Role::where('id', $request->role)->first()?->name;
            if ($newRoleName) {
                $this->applyRoleChange($user, $newRoleName);
            }

            // Record the supervision change when a supervisor is set.
            $this->recordSupervisionChange($user, $request->supervisor);

            $user->supervisor_id = $request->supervisor;
            $user->save();

            return redirect()->back()->with('success', 'Cargo e supervisor atualizados com sucesso!');
        }

        $allowed_roles_names = $this->getAllowedRolesToRegister();

        // Diagnostic only: which fields the form actually submitted, and how.
        // The values are deliberately absent — this body carries the staff
        // member's date of birth, NIF, phone number and IBAN, and laravel.log
        // has its own retention, backups and readers.
        $submittedFields = array_keys($request->except(['photo', '_token', '_method']));
        sort($submittedFields);

        Log::info('Staff update request', [
            'staff_id'     => $id,
            'method'       => $request->method(),
            'content_type' => $request->header('Content-Type'),
            'has_photo'    => $request->hasFile('photo'),
            'fields'       => $submittedFields,
            'role'         => $request->input('role'),
        ]);

        $canEditAgentCodeForValidation = Auth::user()->hasAnyRole([
            'AdministrativeCoordinator',
            'OperationsDirector',
            'SuperAdmin',
            'CEO',
        ]);

        // Convert empty strings to null for optional fields
        $merge = [
            'supervisor' => $request->supervisor === '' ? null : $request->supervisor,
            'responsible_person' => $request->responsible_person === '' ? null : $request->responsible_person,
        ];
        if ($canEditAgentCodeForValidation) {
            $merge['agent_code'] = $request->agent_code === '' ? null : $request->agent_code;
        }
        // LF-278: normalizado ANTES da validação, como no store(): a regra de
        // unicidade compara o valor que vai ser gravado.
        if ($request->has('email')) {
            $merge['email'] = Str::lower(trim((string) $request->email));
        }
        $request->merge($merge);

        $validationRules = [
            // `sometimes`: um pedido sem o campo (clientes parciais, testes do
            // caminho completo) mantém o email; o formulário manda-o sempre.
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in($allowed_roles_names->pluck('id')->map(fn($id) => (string)$id)->toArray())],
            ...$this->profileFieldRules($this->requestedRoleIsDesigner($request)),
            'register_date' => 'required|date',
            'supervisor' => 'nullable|string|exists:users,id',
            'responsible_person' => 'nullable|string|exists:users,id',
            'default_credit_manager' => ['nullable', 'string', 'exists:users,id', $this->defaultCreditManagerRule()],
            'is_interno' => 'nullable|boolean',
            'can_access_insurance' => 'nullable|boolean',
            'morada' => 'nullable|string|max:500',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:16384'
        ];
        if ($canEditAgentCodeForValidation) {
            $validationRules['agent_code'] = ['nullable', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($user->id)];
        }
        $request->validate($validationRules);

        // Antes de gravar a ficha: uma recusa aqui não pode deixar metade feita.
        $this->assertNoActivePoliciesForDesigner($user, Role::where('id', $request->role)->value('name'));
        // LF-100652 — idem: a recusa do contrato antes de gravar a ficha.
        if ($request->filled('role')) {
            $this->assertNoPendingConsultantContract($user, $user->getRoleNames()->first(), (string) Role::where('id', $request->role)->value('name'));
        }

        Log::info('Validation passed successfully!');

        // Handle photo upload
        if ($request->hasFile('photo')) {
            // Delete old photo if exists
            if ($user->photo) {
                Storage::disk('public')->delete($user->photo);
            }
        }

        $data = [
            // Note: name is not editable on update; email is (LF-278). Só chega
            // aqui quem tem a edição completa (CEO): os outros cargos que abrem o
            // formulário saem mais acima pelos seus ramos e não tocam no email.
            'agent_code' => $canEditAgentCodeForValidation ? $request->agent_code : $user->agent_code,
            'supervisor_id' => $request->supervisor,
            'phone_number' => $request->phone_number,
            'taxpayer_number' => $request->taxpayer_number,
            'entry_responsible_id' => $request->responsible_person,
            'birth_date' => $request->birth_date,
            'iban' => $request->iban,
            'register_date' => $request->register_date,
            'is_interno' => $request->has('is_interno') ? (bool) $request->is_interno : false,
            'can_access_insurance' => $request->has('can_access_insurance') ? (bool) $request->can_access_insurance : true,
            'morada' => $request->morada,
        ];
        if ($request->has('email')) {
            $data['email'] = $request->email; // já normalizado acima
        }

        // Creation-time default only — never touches existing processes. Left
        // out of $data when absent so partial submits (e.g. the role+supervisor
        // confirmation flow) don't silently wipe it.
        if ($request->has('default_credit_manager')) {
            $data['default_credit_manager_id'] = $request->default_credit_manager ?: null;
        }

        // Add photo to data if uploaded
        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')->store('photos', 'public');
        } elseif ($request->boolean('remove_photo')) {
            $data['photo'] = null;
        }

        $role_name = Role::where('id', $request->role)->first()->name;
        if ($role_name == 'Consultant') {
            $data['unlock_start_date'] = $request->register_date;
        } else if ($role_name == 'TeamDirector') {
            $data['unlock_start_date'] = $request->register_date;
            $data['team_unlock_start_date'] = $request->register_date;
        }

        // Track wallet threshold changes (only CEO and FinancialDirector can override carteira threshold)
        if (Auth::user()->hasAnyRole(['CEO', 'FinancialDirector'])) {
            $oldThreshold = $user->wallet_personal_unlock_threshold;
            $newThreshold = $request->wallet_personal_unlock_threshold ?: null;

            if ($oldThreshold != $newThreshold) {
                $data['wallet_personal_unlock_threshold'] = $newThreshold;

                // Record the change in history
                WalletThresholdHistory::create([
                    'user_id' => $user->id,
                    'old_value' => $oldThreshold,
                    'new_value' => $newThreshold,
                    'changed_by_user_id' => Auth::id(),
                    'created_at' => Carbon::now(),
                ]);
            }
        }

        $this->applyCreditGcProcessFeeException($user, $request);

        // Handle wallet force unlock override (only for CEO and FinancialDirector)
        if (Auth::user()->hasAnyRole(['CEO', 'FinancialDirector']) && $request->has('wallet_force_unlocked')) {
            $newForceUnlocked = (bool) $request->wallet_force_unlocked;
            if ($user->wallet_force_unlocked !== $newForceUnlocked) {
                $data['wallet_force_unlocked'] = $newForceUnlocked;
                $note = $newForceUnlocked
                    ? 'Override manual: carteira desbloqueada pela Diretora Financeira'
                    : 'Override manual removido: desbloqueio automático restaurado';
                WalletThresholdHistory::create([
                    'user_id' => $user->id,
                    'old_value' => $user->wallet_force_unlocked ? 1 : 0,
                    'new_value' => $newForceUnlocked ? 1 : 0,
                    'changed_by_user_id' => Auth::id(),
                    'notes' => $note,
                    'created_at' => Carbon::now(),
                ]);
            }
        }

        $user->update($data);

        // Update supervision if supervisor changed
        $this->recordSupervisionChange($user, $request->supervisor);

        // Update role if changed. Route through applyRoleChange so the LF-336
        // demotion hook (detach team) runs here too — an inline syncRoles() here
        // would silently bypass it. applyRoleChange no-ops when the role is unchanged
        // and handles the Trainee transitions, role history and notification.
        $this->applyRoleChange($user, $role_name);

        return redirect()->back()->with('success', 'Utilizador atualizado com sucesso!');
    }

    /** LF-1394 — o máximo de pessoas numa alteração em massa. */
    public const BULK_MAX = 500;

    /** LF-1394 — a mesma frase para um id que não existe e um id fora do alcance (sem IDOR). */
    private const BULK_OUT_OF_REACH = 'Pessoa não encontrada ou fora do seu alcance.';

    /**
     * LF-1394 — quem muda o CARGO em massa: exatamente quem o muda na ficha
     * (update()), pela mesma ordem dos ramos: CEO/SuperAdmin; DE/DDJ na sua
     * equipa; Coordenadora Administrativa abaixo do seu nível; Coordenador
     * Nacional na sua rede. Diretor de Operações e Direção Financeira não mudam
     * cargos na ficha, e em massa também não.
     */
    private function canBulkChangeRole(User $authUser): bool
    {
        return $authUser->hasAnyRole(['CEO', 'SuperAdmin'])
            || $this->isTeamRestricted($authUser)
            || $authUser->hasRole('AdministrativeCoordinator')
            || $this->isNationalCoordinatorRestricted($authUser);
    }

    /**
     * LF-1394 — o SUPERIOR na ficha só o CEO/SuperAdmin o muda (o popup de
     * confirmação e a ficha completa); em massa é igual.
     */
    private function canBulkChangeSupervisor(User $authUser): bool
    {
        return $authUser->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    /**
     * Porque é que o utilizador autenticado NÃO pode mudar o cargo de $target,
     * ou null. Os mesmos ramos de update(); $reach é a equipa/rede calculada
     * uma vez para o lote inteiro.
     */
    private function bulkRoleRefusal(User $authUser, User $target, array $reach): ?string
    {
        if ($authUser->hasAnyRole(['CEO', 'SuperAdmin'])) {
            return null;
        }
        if ($this->isTeamRestricted($authUser)) {
            return in_array((int) $target->id, $reach, true) ? null : self::BULK_OUT_OF_REACH;
        }
        if ($authUser->hasRole('AdministrativeCoordinator')) {
            return $this->targetIsBelowCurrentUserRank($target)
                ? null
                : 'Não tem permissão para mudar o cargo desta pessoa.';
        }
        if ($this->isNationalCoordinatorRestricted($authUser)) {
            return $this->nationalCoordinatorCanChangeRoleOf($target, $reach)
                ? null
                : 'Só pode alterar cargos de pessoas da sua rede.';
        }

        return 'Não tem permissão para alterar cargos.';
    }

    /**
     * LF-1394 — o que a página dos Registos Internos precisa para a alteração
     * em massa: o que este papel pode mudar, os cargos que pode atribuir e os
     * superiores possíveis. null quando não pode mudar nada.
     */
    private function bulkChangeProps(User $authUser): ?array
    {
        if (!\App\Http\Middleware\StaffManagementAccess::canOpenRecords($authUser)) {
            return null;
        }

        $canRole = $this->canBulkChangeRole($authUser);
        $canSupervisor = $this->canBulkChangeSupervisor($authUser);
        if (!$canRole && !$canSupervisor) {
            return null;
        }

        return [
            'canRole' => $canRole,
            'canSupervisor' => $canSupervisor,
            'roles' => $canRole
                ? $this->getAllowedRolesToRegister()->map(fn (Role $r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'display_name' => $r->display_name ?? $r->name,
                ])->values()
                : [],
            'supervisors' => $canSupervisor
                ? $this->getAllowedSupervisors()->unique('id')->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'role' => $u->role,
                ])->sortBy('name')->values()
                : [],
        ];
    }

    /**
     * LF-1394 — alteração em massa do cargo e/ou do superior (Registos Internos).
     *
     * Produz o mesmo que N alterações na ficha, pessoa a pessoa: o cargo passa
     * por applyRoleChange (histórico de cargos, Formando, LF-336 desfaz a
     * equipa numa despromoção, email pelo EmailNotificationSetting) e o
     * superior por SupervisionHistory (linha em `supervisions` + supervisor_id).
     *
     * Tudo ou nada. Primeiro valida o lote inteiro sem escrever nada (o DEV
     * tem tabelas MyISAM, onde a transação não desfaz); só depois escreve,
     * dentro de uma transação. Com `dry_run` devolve o relatório sem escrever —
     * é o que o ecrã mostra para confirmar.
     *
     * Responde JSON: { message, rows: [{id, name, ok, error, changes, warnings}],
     * errors? }. 422 quando alguma linha (ou o pedido) falha; nada foi gravado.
     */
    public function bulkUpdate(Request $request)
    {
        $authUser = Auth::user();

        $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:' . self::BULK_MAX],
            'user_ids.*' => ['required', 'integer', 'distinct'],
            'role' => ['nullable', 'integer'],
            'change_supervisor' => ['sometimes', 'boolean'],
            'supervisor' => ['nullable', 'integer'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $roleId = $request->filled('role') ? (int) $request->role : null;
        $changeSupervisor = $request->boolean('change_supervisor');
        $newSupervisorId = $changeSupervisor && $request->filled('supervisor') ? (int) $request->supervisor : null;
        $ids = array_map('intval', $request->input('user_ids'));

        if ($roleId === null && !$changeSupervisor) {
            throw ValidationException::withMessages(['role' => 'Escolha o cargo novo e/ou o supervisor novo.']);
        }
        if ($roleId !== null && !$this->canBulkChangeRole($authUser)) {
            abort(403, 'Não tem permissão para alterar cargos.');
        }
        if ($changeSupervisor && !$this->canBulkChangeSupervisor($authUser)) {
            abort(403, 'Só o CEO muda o supervisor nos Registos Internos.');
        }

        // O cargo novo: só um que este papel pode atribuir (nunca acima do seu).
        $newRole = null;
        if ($roleId !== null) {
            $newRole = $this->getAllowedRolesToRegister()->firstWhere('id', $roleId);
            if (!$newRole) {
                throw ValidationException::withMessages(['role' => 'Não pode atribuir este cargo.']);
            }
        }

        // O superior novo: um dos que a ficha oferece, fora do próprio lote.
        $newSupervisor = null;
        if ($newSupervisorId !== null) {
            $newSupervisor = $this->getAllowedSupervisors()->firstWhere('id', $newSupervisorId);
            if (!$newSupervisor) {
                throw ValidationException::withMessages(['supervisor' => 'Este supervisor não pode ser escolhido.']);
            }
            if (in_array($newSupervisorId, $ids, true)) {
                throw ValidationException::withMessages(['supervisor' => 'O supervisor novo não pode estar entre as pessoas selecionadas.']);
            }
        }

        // A equipa (DE/DDJ) ou a rede (Coordenador Nacional), uma vez para o lote.
        $reach = [];
        if ($roleId !== null && $this->isTeamRestricted($authUser)) {
            $reach = $authUser->getTeamMembers()->pluck('id')->map(fn ($id) => (int) $id)->all();
        } elseif ($roleId !== null && $this->isNationalCoordinatorRestricted($authUser)) {
            $reach = $authUser->getAllSubordinates()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $users = User::with('roles', 'supervisor')->whereIn('id', $ids)->get()->keyBy('id');
        $hidesNames = $this->isTeamRestricted($authUser);

        $rows = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            $row = ['id' => $id, 'name' => null, 'ok' => true, 'error' => null, 'changes' => [], 'warnings' => []];

            if (!$user || ($hidesNames && !in_array($id, $reach, true))) {
                $rows[] = ['ok' => false, 'error' => self::BULK_OUT_OF_REACH] + $row;
                continue;
            }
            $row['name'] = $user->name;

            if ($id === (int) $authUser->id) {
                $rows[] = ['ok' => false, 'error' => 'Não pode alterar-se a si próprio(a) numa alteração em massa.'] + $row;
                continue;
            }

            $oldRoleName = $user->getRoleNames()->first();
            if ($newRole && $oldRoleName !== $newRole->name) {
                $refusal = $this->bulkRoleRefusal($authUser, $user, $reach);
                if ($refusal === null) {
                    try {
                        $this->assertNoActivePoliciesForDesigner($user, $newRole->name);
                        // LF-100652 — antes de escrever: o role_history é MyISAM
                        // e uma recusa a meio do lote deixaria as linhas gravadas.
                        $this->assertNoPendingConsultantContract($user, $oldRoleName, $newRole->name);
                    } catch (ValidationException $e) {
                        $refusal = collect($e->errors())->flatten()->first();
                    }
                }
                if ($refusal !== null) {
                    $rows[] = ['ok' => false, 'error' => $refusal] + $row;
                    continue;
                }

                $oldDisplay = $user->roles->first()?->display_name ?? $oldRoleName ?? '—';
                $row['changes'][] = sprintf('Cargo: %s → %s', $oldDisplay, $newRole->display_name ?? $newRole->name);

                // LF-336 — a despromoção desfaz a equipa (os que vão para outro
                // superior neste mesmo lote não ficam sem ninguém).
                if (in_array($newRole->id, $this->demotingRoleIdsFor($user), true)) {
                    $team = User::where('supervisor_id', $user->id)
                        ->when($changeSupervisor, fn ($q) => $q->whereNotIn('id', $ids))
                        ->count();
                    if ($team > 0) {
                        $row['warnings'][] = $team === 1
                            ? 'A despromoção desfaz a equipa: 1 pessoa deixa de ter supervisor.'
                            : sprintf('A despromoção desfaz a equipa: %d pessoas deixam de ter supervisor.', $team);
                    }
                }
            }

            if ($changeSupervisor && (int) $user->supervisor_id !== (int) $newSupervisorId) {
                // Nunca um ciclo: o superior novo não pode estar abaixo da pessoa.
                if ($newSupervisorId !== null && in_array($newSupervisorId, SupervisionHistory::descendantIds($user->id), true)) {
                    $rows[] = ['ok' => false, 'error' => 'Não é possível: o supervisor novo está abaixo desta pessoa (criaria um ciclo).', 'changes' => []] + $row;
                    continue;
                }
                $row['changes'][] = sprintf(
                    'Supervisor: %s → %s',
                    $user->supervisor?->name ?? 'Sem supervisor',
                    $newSupervisor?->name ?? 'Sem supervisor'
                );
            }

            if ($row['changes'] === []) {
                $row['warnings'][] = 'Sem alterações: já tem este cargo e este supervisor.';
            }

            $rows[] = $row;
        }

        $failed = collect($rows)->where('ok', false)->count();
        if ($failed > 0) {
            return response()->json([
                'message' => $failed === 1
                    ? '1 pessoa não pode ser alterada. Nada foi gravado.'
                    : sprintf('%d pessoas não podem ser alteradas. Nada foi gravado.', $failed),
                'rows' => $rows,
            ], 422);
        }

        $toChange = collect($rows)->filter(fn ($r) => $r['changes'] !== [])->pluck('id')->all();

        if ($request->boolean('dry_run')) {
            return response()->json([
                'message' => sprintf('%d de %d pessoas vão ser alteradas.', count($toChange), count($rows)),
                'rows' => $rows,
            ]);
        }

        DB::transaction(function () use ($toChange, $newRole, $changeSupervisor, $newSupervisorId) {
            foreach ($toChange as $id) {
                // Sempre da base de dados: uma despromoção anterior no lote
                // (LF-336) pode já ter mexido no supervisor_id desta pessoa.
                $user = User::findOrFail($id);

                if ($newRole) {
                    $this->applyRoleChange($user, $newRole->name);
                }

                if ($changeSupervisor) {
                    SupervisionHistory::assign($user->fresh(), $newSupervisorId);
                }
            }
        });

        Log::info('LF-1394: alteração em massa', [
            'by' => $authUser->id,
            'user_ids' => $toChange,
            'role' => $newRole?->name,
            'supervisor_changed' => $changeSupervisor,
            'supervisor_id' => $newSupervisorId,
        ]);

        return response()->json([
            'message' => count($toChange) === 1
                ? '1 pessoa alterada com sucesso.'
                : sprintf('%d pessoas alteradas com sucesso.', count($toChange)),
            'rows' => $rows,
        ]);
    }

    /**
     * Archive the specified user (CEO only).
     */
    public function archive(Request $request, string $id)
    {
        $user = Auth::user();

        // Only CEO can archive users
        if (!$user->hasRole('CEO')) {
            abort(403, 'Apenas o CEO pode arquivar utilizadores.');
        }

        $userToArchive = User::findOrFail($id);

        // Get the Inactive role
        $inactiveRole = Role::where('name', 'Inactive')->first();

        if (!$inactiveRole) {
            return redirect()->back()->withErrors(['error' => 'O papel "Inactive" não foi encontrado.']);
        }

        // Route through applyRoleChange so archiving a TeamDirector/Coordenador also
        // detaches their team (LF-336) — the most common real "no longer a leader"
        // event. It handles the role history close/create and the notification; an
        // inline syncRoles(['Inactive']) here used to skip the demotion hook entirely.
        $this->applyRoleChange($userToArchive, 'Inactive');

        return redirect()->route('staff')->with('success', 'Utilizador arquivado com sucesso!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    /**
     * Store a new role history entry
     */
    public function storeRoleHistory(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        $this->assertCanManageRoleFor($user);

        $request->validate([
            'role_name' => ['required', 'string', Rule::in($this->allowedRoleNamesForCurrentUser())],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'notes' => 'nullable|string|max:1000',
        ]);

        // LF-100429: uma linha aberta passa a ser o cargo atual. Recusa ANTES de
        // escrever: role_history é MyISAM em dev/prod (dump de prod) e ignora o
        // ROLLBACK, por isso a transação abaixo é só uma segunda rede (InnoDB).
        if (!$request->end_date) {
            $this->assertNoActivePoliciesForDesigner($user, $request->role_name);
            // LF-100652 — uma linha aberta dá o cargo: o mesmo bloqueio da ficha.
            $this->assertNoPendingConsultantContract($user, $user->getRoleNames()->first(), $request->role_name);
        }

        DB::transaction(function () use ($request, $user) {
            // If new entry has no end_date, close the current open entry
            if (!$request->end_date) {
                RoleHistory::where('user_id', $user->id)
                    ->whereNull('end_date')
                    ->update(['end_date' => $request->start_date]);
            }

            RoleHistory::create([
                'user_id' => $user->id,
                'role_name' => $request->role_name,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'changed_by_user_id' => Auth::id(),
                'notes' => $request->notes,
            ]);

            // Sync user's actual role to the current active role history entry
            $this->syncUserRoleFromHistory($user);
        });

        return redirect()->back()->with('success', 'Histórico de cargo adicionado com sucesso!');
    }

    /**
     * Update a role history entry
     */
    public function updateRoleHistory(Request $request, string $id, string $historyId)
    {
        $user = User::findOrFail($id);
        $this->assertCanManageRoleFor($user);
        $roleHistory = RoleHistory::where('user_id', $user->id)->findOrFail($historyId);

        $request->validate([
            'role_name' => ['required', 'string', Rule::in($this->allowedRoleNamesForCurrentUser())],
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'notes' => 'nullable|string|max:1000',
        ]);

        // LF-100429: recusa antes de escrever, como no storeRoleHistory (MyISAM).
        // Uma linha que fica aberta pode passar a ser o cargo atual; se houver
        // outra aberta mais recente a verificação é mais estrita do que o
        // necessário, o que é o lado seguro.
        if (!$request->end_date) {
            $this->assertNoActivePoliciesForDesigner($user, $request->role_name);
            $this->assertNoPendingConsultantContract($user, $user->getRoleNames()->first(), $request->role_name);
        }

        DB::transaction(function () use ($request, $user, $roleHistory) {
            $roleHistory->update([
                'role_name' => $request->role_name,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'changed_by_user_id' => Auth::id(),
                'notes' => $request->notes,
            ]);

            // Sync user's actual role to the current active role history entry
            $this->syncUserRoleFromHistory($user);
        });

        return redirect()->back()->with('success', 'Histórico de cargo atualizado com sucesso!');
    }

    /**
     * Delete a role history entry
     */
    public function destroyRoleHistory(string $id, string $historyId)
    {
        $user = User::findOrFail($id);
        $this->assertCanManageRoleFor($user);
        $roleHistory = RoleHistory::where('user_id', $user->id)->findOrFail($historyId);

        if (is_null($roleHistory->end_date)) {
            return redirect()->back()->withErrors(['error' => 'Não é possível remover o cargo atual do utilizador.']);
        }

        // LF-100429: numa transação, como no storeRoleHistory.
        DB::transaction(function () use ($user, $roleHistory) {
            $roleHistory->delete();

            // Sync user's actual role to the current active role history entry
            $this->syncUserRoleFromHistory($user);
        });

        return redirect()->back()->with('success', 'Histórico de cargo removido com sucesso!');
    }

    /**
     * Update a threshold history entry
     */
    public function updateThresholdHistory(Request $request, string $id, string $historyId)
    {
        if (!Auth::user()->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Apenas o CEO e a Diretora Financeira podem gerir o histórico de carteira.');
        }

        $user = User::findOrFail($id);
        $thresholdHistory = WalletThresholdHistory::where('user_id', $user->id)->findOrFail($historyId);

        $validated = $request->validate([
            'old_value' => 'nullable|numeric|min:0',
            'new_value' => 'nullable|numeric|min:0',
        ]);

        $thresholdHistory->update([
            'old_value' => $validated['old_value'] ?? null,
            'new_value' => $validated['new_value'] ?? null,
        ]);

        return redirect()->back()->with('success', 'Histórico de limite atualizado com sucesso!');
    }

    /**
     * Delete a threshold history entry
     */
    public function destroyThresholdHistory(string $id, string $historyId)
    {
        if (!Auth::user()->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Apenas o CEO e a Diretora Financeira podem gerir o histórico de carteira.');
        }

        $user = User::findOrFail($id);
        $thresholdHistory = WalletThresholdHistory::where('user_id', $user->id)->findOrFail($historyId);

        $thresholdHistory->delete();

        return redirect()->back()->with('success', 'Histórico de limite removido com sucesso!');
    }

    /**
     * Sync user's actual role based on the current active role history entry (no end_date).
     */
    private function syncUserRoleFromHistory(User $user): void
    {
        $currentRoleHistory = RoleHistory::where('user_id', $user->id)
            ->whereNull('end_date')
            ->orderByDesc('start_date')
            ->first();

        if ($currentRoleHistory) {
            $currentRole = $user->getRoleNames()->first();
            if ($currentRole !== $currentRoleHistory->role_name) {
                // LF-336: deliberately NOT routed through applyRoleChange (it would
                // duplicate the history this path writes itself) and deliberately WITHOUT
                // the team-detach hook. These are the role-history bookkeeping screens:
                // recording that someone "was a Consultant from 2023" is an archival edit,
                // not a decision to dissolve their team. With the hook here, that typo
                // nulled every subordinate's supervisor_id and closed their supervision
                // records — and correcting the row afterwards did NOT bring the team back,
                // because moving back up ranks as a promotion and re-links nobody.
                // The detach belongs to the paths that declare the intent: update() and
                // archive().
                //
                // LF-100429 — exceção: passar a 3D Designer. Aí não é uma correção de
                // arquivo: a pessoa fica recusada em quase toda a plataforma, e como
                // superior de uma equipa continuaria a receber os emails «superior»
                // com os dados dos clientes da equipa. Este caminho faz o mesmo que o
                // Registo interno (applyRoleChange): recusa com apólices ativas e
                // desfaz a equipa.
                $toDesigner = $currentRoleHistory->role_name === VisualDesignerAccess::ROLE;
                if ($toDesigner) {
                    $this->assertNoActivePoliciesForDesigner($user, $currentRoleHistory->role_name);
                }
                // LF-100652 — segunda rede (o apagar também chega aqui): com um
                // contrato em curso, o histórico não dá o cargo de Consultor.
                $this->assertNoPendingConsultantContract($user, $currentRole, $currentRoleHistory->role_name);

                $user->syncRoles([$currentRoleHistory->role_name]);

                if ($toDesigner) {
                    $this->detachAsSupervisor($user);
                }
            }
        }
    }
}
