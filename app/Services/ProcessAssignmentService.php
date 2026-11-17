<?php

namespace App\Services;

use App\Models\Proposal;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\Commissions\GenericCommissionMethods;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ProcessAssignmentService
{
    public const SECTOR_INSURANCE = 1;
    public const SECTOR_CREDIT = 2;

    /**
     * Default roles allowed to reassign (insurance sector)
     */
    /**
     * LF-1374 — the coordinator roles came OUT of this list.
     *
     * A coordinator follows the production of the network but does not manage
     * a case: "só a leitura é alargada" (LF-100236). They see the proposal with
     * the client anonymised and no documents, so reassigning it is the one
     * write they were still offered — together with a company-wide list of
     * every eligible user's id, name and email, shipped in the page props to
     * fill the picker.
     *
     * This overturns test_coordinator_can_reassign / _national_ (updated in the
     * same commit): the permission predates the decision of 20/09 that the
     * coordinator's dashboard is a reading of the network. If L&F does want
     * coordinators to reassign, it comes back as its own card and this list is
     * where it goes.
     */
    private const REASSIGN_ROLES = [
        'CreditManager',
        'CEO',
        'AdministrativeCoordinator',
        'JuniorDistrictDirector',
        'TeamDirector',
    ];

    /**
     * Roles allowed to reassign credit processes (sector 2).
     * Restricted to CreditManager and above per client requirement.
     */
    private const CREDIT_REASSIGN_ROLES = [
        'CEO',
        'CreditManager',
    ];

    /**
     * Top-level roles that can assign to all eligible users (insurance sector)
     */
    /** Who may assign to ANY eligible user — see REASSIGN_ROLES for the coordinators. */
    private const TOP_ROLES = [
        'CreditManager',
        'CEO',
        'AdministrativeCoordinator',
    ];

    /**
     * Top-level roles for credit sector (same as reassign list)
     */
    private const CREDIT_TOP_ROLES = [
        'CEO',
        'CreditManager',
    ];

    /**
     * Roles that can be assigned to by top-level roles
     */
    private const ELIGIBLE_ASSIGNEE_ROLES = [
        'CEO',
        'CreditManager',
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'NorthCoordinator',
        'SouthCoordinator',
    ];

    /**
     * The Super Gestor(a) de Crédito (LF-148). She oversees the whole credit
     * pipeline and is a valid assignment target like any Gestor(a) de Crédito —
     * but processes are not implicitly hers: unassigned means unassigned.
     * Resolved by role here instead of hardcoding a user.
     *
     * Resolved by role, and only when the role is held by exactly one user —
     * with two holders we cannot tell which one owns the process, so callers
     * get null and leave the assignment empty rather than guess wrong.
     */
    public static function superCreditManager(): ?User
    {
        try {
            $managers = User::role('CreditManager')->orderBy('id')->get();
        } catch (\Spatie\Permission\Exceptions\RoleDoesNotExist $e) {
            return null;
        }

        return $managers->count() === 1 ? $managers->first() : null;
    }

    /**
     * Users that may hold a process as its Gestor(a) de Crédito: the Super
     * Gestor(a) herself, plus every Gestor(a) de Crédito.
     */
    public static function isValidCreditManagerTarget(User $user): bool
    {
        return $user->hasRole('CreditTeamManager') || $user->hasRole('CreditManager');
    }

    /**
     * Gestor(a) de Crédito a credit process starts with (LF-148).
     *
     * Only someone who *is* a credit manager keeps her own process; everyone
     * else creates it unassigned, and assigning becomes a deliberate act by the
     * CEO, the Super Gestor(a) or the DDJ of the structure. NULL therefore means
     * "waiting for a decision" and is what feeds the "Por atribuir" queue.
     *
     * Takes the resolved creator (the agent picked in "Associar Agente" when
     * there is one, otherwise whoever is logged in) so that creator, responsible
     * and credit manager stay consistent on the same process.
     */
    public static function creditManagerOnCreate(?User $creator): ?int
    {
        if (!$creator) {
            return null;
        }

        if (self::isValidCreditManagerTarget($creator)) {
            return $creator->id;
        }

        // Default Gestor(a) de Crédito set on the creator's registos internos:
        // her processes skip the "Por Atribuir" queue and start assigned. The
        // target is re-checked at use time — if she lost the GC role since the
        // default was saved, the process falls back to unassigned rather than
        // landing on someone who can no longer hold it.
        if ($creator->default_credit_manager_id) {
            $default = User::find($creator->default_credit_manager_id);
            if ($default && self::isValidCreditManagerTarget($default)) {
                return $default->id;
            }
        }

        return null;
    }

    /**
     * Audit + notify after a creation where the default-GC field (not the
     * self-keep rule) decided the assignment. Distinguishable because a
     * self-kept process has credit_manager_id == creator_id, a defaulted one
     * never does. Both creation flows call this right after the proposal is
     * saved; a no-op for unassigned or self-kept processes.
     *
     * The history row reuses the exact «de … para …» wording of
     * updateCreditManager() because the GC card's history
     * (gcAssignmentHistory) filters on that prefix.
     */
    public static function recordDefaultGcAssignment(Proposal $proposal, ?string $clientName = null): void
    {
        // creator_id may still be a string here (session-sourced), so compare loosely by value.
        if (!$proposal->credit_manager_id || (int) $proposal->credit_manager_id === (int) $proposal->creator_id) {
            return;
        }

        $gc = User::find($proposal->credit_manager_id);
        $creator = $proposal->creator_id ? User::find($proposal->creator_id) : null;
        if (!$gc) {
            return;
        }

        // Whoever actually submitted the process, not the agent it was filed
        // under — a coordinator creating via "Associar Agente" is the actor,
        // and the GC card renders this as the author of the row. The agent
        // only supplies the default, which the reason records separately.
        // Falls back to the creator for flows with no authenticated user.
        self::writeAutomaticGcHistory(
            $proposal,
            $gc,
            'predefinição de ' . ($creator?->name ?: 'agente'),
            Auth::id() ?: $proposal->creator_id
        );

        // Same emails as a manual assignment, minus the agent copy — the agent
        // is the creator here, so there is nothing to tell him. Best-effort.
        try {
            $emailData = [
                'proposal_id'      => $proposal->id,
                'proposal_number'  => $proposal->number,
                'client_name'      => $clientName,
                'gc_name'          => $gc->name,
                'previous_gc_name' => null,
                'assigned_by_name' => 'Atribuição automática (predefinição de ' . ($creator?->name ?: 'agente') . ')',
                'detail_url'       => url("/processos/detalhe/{$proposal->detailKey()}"),
            ];

            EmailNotificationService::send(
                'gc_process_assigned', $emailData, $proposal->fresh(), null, Auth::id()
            );
            EmailNotificationService::send(
                'gc_process_assigned_cm_copy', $emailData, $proposal->fresh(), null, Auth::id()
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send default-GC assignment notification: ' . $e->getMessage(), [
                'proposal_id' => $proposal->id,
            ]);
        }
    }

    /**
     * Gestor(a) de Crédito a public-website submission starts with.
     *
     * The client's rule (2026-07-29): every lead arriving through the public
     * form belongs to the Super Gestor(a), who reassigns by hand when a
     * specific process needs a different GC. This reverses the original LF-148
     * decision, where website leads stayed in the "Por Atribuir" queue awaiting
     * her triage — see the migration comment on credit_manager_id.
     *
     * Returns null when the Super Gestor(a) cannot be resolved (the
     * CreditManager role unseeded, or held by more than one user — see
     * superCreditManager()). The caller then leaves the process unassigned and
     * sends gc_process_unassigned, so a lead is never lost to a role
     * misconfiguration and never lands on a guessed desk.
     */
    public static function creditManagerForWebsiteSubmission(): ?int
    {
        return self::superCreditManager()?->id;
    }

    /**
     * Audit row for a website submission that started assigned to the Super
     * Gestor(a). No emails: she already receives new_funding_proposal for every
     * website lead, and since the assignment is unconditional a second notice
     * would repeat it without adding anything. A no-op when unassigned.
     */
    public static function recordWebsiteGcAssignment(Proposal $proposal): void
    {
        if (!$proposal->credit_manager_id) {
            return;
        }

        $gc = User::find($proposal->credit_manager_id);
        if (!$gc) {
            return;
        }

        // No actor: the public form has no authenticated user, so the row is
        // authored by nobody and the card renders it as "Automático" alone.
        self::writeAutomaticGcHistory($proposal, $gc, 'submissão do formulário público do website', null);
    }

    /**
     * LF-100248 — audit + notice when a converted website financing lead fell
     * back to the Super Gestor(a) (see LeadController::convertToProposal). Unlike
     * recordWebsiteGcAssignment() the process is new to her — it did not exist
     * when the request arrived — so she gets gc_process_assigned. The CM copy is
     * skipped: its recipients are the CreditManager role, i.e. her again.
     */
    public static function recordWebsiteLeadGcAssignment(Proposal $proposal, ?string $clientName = null): void
    {
        if (!$proposal->credit_manager_id) {
            return;
        }

        $gc = User::find($proposal->credit_manager_id);
        if (!$gc) {
            return;
        }

        self::writeAutomaticGcHistory($proposal, $gc, 'lead do formulário público do website', Auth::id());

        try {
            EmailNotificationService::send('gc_process_assigned', [
                'proposal_id'      => $proposal->id,
                'proposal_number'  => $proposal->number,
                'client_name'      => $clientName,
                'gc_name'          => $gc->name,
                'previous_gc_name' => null,
                'assigned_by_name' => 'Atribuição automática (lead do formulário público do website)',
                'detail_url'       => url("/processos/detalhe/{$proposal->detailKey()}"),
            ], $proposal->fresh(), null, Auth::id());
        } catch (\Throwable $e) {
            Log::warning('Failed to send website-lead GC assignment notification: ' . $e->getMessage(), [
                'proposal_id' => $proposal->id,
            ]);
        }
    }

    /**
     * Shared audit row for assignments nobody chose by hand.
     *
     * The «Gestor(a) de Crédito alterada de «…» para «…»» prefix is load-bearing:
     * gcAssignmentHistory() (ProcessManagementController) selects these rows with
     * a LIKE on it and parses the from/to pair back out. The trailing
     * "por atribuição automática (…)" clause is what marks the row automatic and
     * carries the reason; keep both in step with that parser.
     */
    private static function writeAutomaticGcHistory(
        Proposal $proposal,
        User $gc,
        string $reason,
        ?int $actorId
    ): void {
        try {
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actorId,
                'description'        => 'Gestor(a) de Crédito alterada de «Por atribuir» para «'
                    . $gc->name . '» por atribuição automática (' . $reason . ').',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write automatic GC assignment history', [
                'proposal_id' => $proposal->id,
                'reason'      => $reason,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Who earns the production commission on a credit process, resolved at deed
     * time and frozen into fundings.user_id.
     *
     *     Responsável   — if eligible AND not the Gestor(a) de Crédito
     *     else Criador  — if eligible (the Gestor(a) de Crédito DOES count here)
     *     else null     — nobody earns; the caller must surface this, never swallow it
     *
     * Until now this was a blind copy of creator_id, which loses the commission
     * entirely on website submissions (creator_id is NULL forever, and naming a
     * Responsável does not change it) and on processes registered in their own
     * name by roles the commission engine never runs for.
     *
     * The fallback to the Criador is deliberate: without it, moving a process to
     * the Super Gestor(a) would erase a commission the consultant had earned.
     *
     * The Gestor(a) de Crédito is excluded from the Responsável branch only. She
     * is a legitimate Responsável in credit — she is the one following the case —
     * but naming her must not move production off the consultant who sourced it,
     * which would also hand her the per-process fee and the production of the
     * same deed. Creating a process herself still pays her both, which is the
     * documented model (L&F confirmed 2026-07-29).
     */
    public static function fundingProducerId(Proposal $proposal): ?int
    {
        // Explicit queries, not lazy access: preventLazyLoading is on outside
        // production and this runs inside the financeira's bulk loop.
        $responsible = $proposal->assignee()->first();
        if ($responsible
            && !$responsible->hasRole('CreditTeamManager')
            && self::earnsProductionCommission($responsible)
        ) {
            return $responsible->id;
        }

        $creator = $proposal->creator()->first();
        if (self::earnsProductionCommission($creator)) {
            return $creator->id;
        }

        return null;
    }

    /**
     * Whether the commission engine runs at all for this user's role.
     *
     * Keyed off getCommissionClasses() rather than a list of its own: that map
     * is what CommissionGenerator actually iterates, so a role added there
     * starts earning here without a second edit — and a role missing from it
     * can never be paid, however it got onto the process.
     */
    public static function earnsProductionCommission(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        $user->loadMissing('roles');
        $role = $user->getRoleNames()->first();

        return $role !== null
            && array_key_exists($role, GenericCommissionMethods::getCommissionClasses());
    }

    /**
     * Users the financeira may pick as producer for this process, on top of the
     * resolved default. Deliberately narrow: only the two people who could have
     * produced it — whoever it is Responsável for, and whoever submitted it — so
     * a correction stays a correction and cannot become an arbitrary attribution.
     *
     * The Gestor(a) de Crédito is NOT offered here just for managing the case.
     * fundingProducerId() already refuses to hand her production through the
     * Responsável route, and listing her would reopen that door by hand: naming
     * her on a process would let the production be moved off the consultant who
     * sourced it, on top of the per-process fee she already earns. When she is
     * the one who actually originated the process she shows up anyway, through
     * the creator below.
     *
     * Returned as id => name for the confirmation dialog.
     */
    public static function eligibleProducerChoices(Proposal $proposal): array
    {
        return collect([
            $proposal->assignee()->first(),
            $proposal->creator()->first(),
        ])
            ->filter()
            ->unique('id')
            ->filter(fn (User $u) => self::earnsProductionCommission($u))
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name])
            ->all();
    }

    /**
     * Roles that can be picked as the process "Responsável". In credit the
     * Gestor(a) de Crédito is a legitimate choice — she is the person actually
     * following the case — so she joins the list there. Insurance keeps its
     * original set untouched.
     */
    private static function eligibleAssigneeRolesFor(?int $businessSectorId): array
    {
        return $businessSectorId === self::SECTOR_CREDIT
            ? array_merge(self::ELIGIBLE_ASSIGNEE_ROLES, ['CreditTeamManager'])
            : self::ELIGIBLE_ASSIGNEE_ROLES;
    }

    private static function reassignRolesFor(?int $businessSectorId): array
    {
        return $businessSectorId === self::SECTOR_CREDIT
            ? self::CREDIT_REASSIGN_ROLES
            : self::REASSIGN_ROLES;
    }

    private static function topRolesFor(?int $businessSectorId): array
    {
        return $businessSectorId === self::SECTOR_CREDIT
            ? self::CREDIT_TOP_ROLES
            : self::TOP_ROLES;
    }

    /**
     * Check if user has permission to reassign processes/proposals
     */
    public static function canReassign(User $user, ?int $businessSectorId = null): bool
    {
        $userRole = $user->getRoleNames()->first();
        return in_array($userRole, self::reassignRolesFor($businessSectorId));
    }

    /**
     * LF-100264 — may this user reassign THIS proposal?
     *
     * Reassigning is an EDIT. The top roles reassign anywhere, as before; a
     * Diretor de Equipa / DDJ only a proposal created by or assigned to
     * someone in his EDIT team (getTeamMembers(): the directs for a DE) or
     * himself — the same creator/assigned pair the review lists scope on.
     * Seeing a second-level proposal (getTeamViewScope) does not make it his
     * to move. Before this the PATCH checked the role and the assignee only,
     * so any insurance proposal id could be reassigned.
     */
    public static function canReassignProposal(User $user, Proposal $proposal, ?int $businessSectorId = null): bool
    {
        if (!self::canReassign($user, $businessSectorId)) {
            return false;
        }

        if (in_array($user->getRoleNames()->first(), self::topRolesFor($businessSectorId), true)) {
            return true;
        }

        $ids = $user->getTeamMembers()->pluck('id')->push($user->id)->map(fn ($id) => (int) $id)->all();

        return in_array((int) $proposal->creator_id, $ids, true)
            || ($proposal->assigned_id && in_array((int) $proposal->assigned_id, $ids, true));
    }

    /**
     * Get list of valid user IDs that the given user can assign to
     */
    public static function getValidAssigneeIds(User $user, ?int $businessSectorId = null): array
    {
        $userRole = $user->getRoleNames()->first();
        $validUserIds = [];

        if (!self::canReassign($user, $businessSectorId)) {
            return [$user->id];
        }

        if (in_array($userRole, self::topRolesFor($businessSectorId))) {
            $validUserIds = User::role(self::eligibleAssigneeRolesFor($businessSectorId))
                ->where('id', '!=', $user->id)
                ->pluck('id')
                ->toArray();
        } elseif ($userRole === 'JuniorDistrictDirector') {
            $validUserIds = $user->getAllSubordinates()->pluck('id')->toArray();
        } elseif ($userRole === 'TeamDirector') {
            $validUserIds = $user->getDirectSubordinates()->pluck('id')->toArray();
        }

        $validUserIds[] = $user->id;

        return array_unique($validUserIds);
    }

    /**
     * Get list of assignable users for the dropdown.
     *
     * Carries the role label as well as the name: two people can share a name
     * (there are two "Liliana Maio Meireles" and two "Mara de Sousa Fernandes"
     * in the base), and picking the wrong one silently hands the process — and
     * eventually the production commission — to somebody else.
     */
    public static function getAssignableUsers(User $user, ?int $businessSectorId = null): array
    {
        $userRole = $user->getRoleNames()->first();

        if (!self::canReassign($user, $businessSectorId)) {
            return [];
        }

        $query = null;
        if (in_array($userRole, self::topRolesFor($businessSectorId))) {
            $query = User::role(self::eligibleAssigneeRolesFor($businessSectorId));
        } elseif ($userRole === 'JuniorDistrictDirector') {
            $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
            $query = !empty($subordinateIds) ? User::whereIn('id', $subordinateIds) : null;
        } elseif ($userRole === 'TeamDirector') {
            $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
            $query = !empty($subordinateIds) ? User::whereIn('id', $subordinateIds) : null;
        }

        if (!$query) {
            return [];
        }

        return $query
            ->with('roles:id,name,display_name')
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u) => [
                'id'    => $u->id,
                'name'  => $u->name,
                'email' => $u->email,
                'role'  => $u->roles->first()?->display_name ?? $u->roles->first()?->name,
            ])
            ->all();
    }

    /**
     * Validate that the new assignee ID is valid for the given user
     */
    public static function isValidAssignee(User $user, int $newAssigneeId, ?int $businessSectorId = null): bool
    {
        $validUserIds = self::getValidAssigneeIds($user, $businessSectorId);
        return in_array($newAssigneeId, $validUserIds);
    }

    /**
     * Check if assignment would be to the same user (no change)
     *
     * @param int $currentAssignedId Current assigned user ID
     * @param int $newAssigneeId New assignee ID
     * @return bool
     */
    public static function isSameAssignment(int $currentAssignedId, int $newAssigneeId): bool
    {
        return $currentAssignedId === $newAssigneeId;
    }
}
