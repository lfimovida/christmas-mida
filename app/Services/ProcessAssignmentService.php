<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class ProcessAssignmentService
{
    public const SECTOR_INSURANCE = 1;
    public const SECTOR_CREDIT = 2;

    /**
     * Default roles allowed to reassign (insurance sector)
     */
    private const REASSIGN_ROLES = [
        'CreditManager',
        'CEO',
        'AdministrativeCoordinator',
        'Coordinator',
        'NationalCoordinator',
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
    private const TOP_ROLES = [
        'CreditManager',
        'CEO',
        'AdministrativeCoordinator',
        'Coordinator',
        'NationalCoordinator',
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

        return self::isValidCreditManagerTarget($creator) ? $creator->id : null;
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
     * Get list of assignable users for the dropdown
     */
    public static function getAssignableUsers(User $user, ?int $businessSectorId = null): array
    {
        $userRole = $user->getRoleNames()->first();

        if (!self::canReassign($user, $businessSectorId)) {
            return [];
        }

        $users = [];
        if (in_array($userRole, self::topRolesFor($businessSectorId))) {
            $users = User::role(self::eligibleAssigneeRolesFor($businessSectorId))
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->toArray();
        } elseif ($userRole === 'JuniorDistrictDirector') {
            $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
            if (!empty($subordinateIds)) {
                $users = User::whereIn('id', $subordinateIds)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->toArray();
            }
        } elseif ($userRole === 'TeamDirector') {
            $subordinateIds = $user->getDirectSubordinates()->pluck('id')->toArray();
            if (!empty($subordinateIds)) {
                $users = User::whereIn('id', $subordinateIds)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->toArray();
            }
        }

        return $users;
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
