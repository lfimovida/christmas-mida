<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class ProcessAssignmentService
{
    /**
     * Roles that are allowed to reassign processes/proposals
     */
    private const REASSIGN_ROLES = [
        'CreditManager',
        'CEO',
        'Coordinator',
        'NationalCoordinator',
        'JuniorDistrictDirector',
        'TeamDirector',
    ];

    /**
     * Top-level roles that can assign to all eligible users
     */
    private const TOP_ROLES = [
        'CreditManager',
        'CEO',
        'Coordinator',
        'NationalCoordinator',
    ];

    /**
     * Roles that can be assigned to by top-level roles
     */
    private const ELIGIBLE_ASSIGNEE_ROLES = [
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'NorthCoordinator',
        'SouthCoordinator',
    ];

    /**
     * Check if user has permission to reassign processes/proposals
     *
     * @param User $user
     * @return bool
     */
    public static function canReassign(User $user): bool
    {
        $userRole = $user->getRoleNames()->first();
        return in_array($userRole, self::REASSIGN_ROLES);
    }

    /**
     * Get list of valid user IDs that the given user can assign to
     *
     * @param User $user
     * @return array
     */
    public static function getValidAssigneeIds(User $user): array
    {
        $userRole = $user->getRoleNames()->first();
        $validUserIds = [];

        if (in_array($userRole, self::TOP_ROLES)) {
            // Top roles can assign to all eligible roles (excluding self)
            $validUserIds = User::role(self::ELIGIBLE_ASSIGNEE_ROLES)
                ->where('id', '!=', $user->id)
                ->pluck('id')
                ->toArray();
        } elseif ($userRole === 'JuniorDistrictDirector') {
            // JuniorDistrictDirector can assign to their subordinates
            $validUserIds = $user->getAllSubordinates()->pluck('id')->toArray();
        } elseif ($userRole === 'TeamDirector') {
            // TeamDirector can assign to their direct subordinates (Consultants)
            $validUserIds = $user->getDirectSubordinates()->pluck('id')->toArray();
        }

        // Also allow assigning to self
        $validUserIds[] = $user->id;

        return array_unique($validUserIds);
    }

    /**
     * Get list of assignable users for the dropdown
     *
     * @param User $user
     * @return array
     */
    public static function getAssignableUsers(User $user): array
    {
        $userRole = $user->getRoleNames()->first();

        if (!self::canReassign($user)) {
            return [];
        }

        $users = [];
        if (in_array($userRole, self::TOP_ROLES)) {
            // Top roles can assign to all eligible roles
            $users = User::role(self::ELIGIBLE_ASSIGNEE_ROLES)
                ->where('id', '!=', $user->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->toArray();
        } elseif ($userRole === 'JuniorDistrictDirector') {
            // JuniorDistrictDirector can assign to their subordinates
            $subordinateIds = $user->getAllSubordinates()->pluck('id')->toArray();
            if (!empty($subordinateIds)) {
                $users = User::whereIn('id', $subordinateIds)
                    ->orderBy('name')
                    ->get(['id', 'name', 'email'])
                    ->toArray();
            }
        } elseif ($userRole === 'TeamDirector') {
            // TeamDirector can assign to their direct subordinates (Consultants)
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
     *
     * @param User $user The user performing the assignment
     * @param int $newCreatorId The ID of the user to assign to
     * @return bool
     */
    public static function isValidAssignee(User $user, int $newCreatorId): bool
    {
        $validUserIds = self::getValidAssigneeIds($user);
        return in_array($newCreatorId, $validUserIds);
    }

    /**
     * Check if assignment would be to the same user (no change)
     *
     * @param int $currentCreatorId Current creator ID
     * @param int $newCreatorId New creator ID
     * @return bool
     */
    public static function isSameAssignment(int $currentCreatorId, int $newCreatorId): bool
    {
        return $currentCreatorId === $newCreatorId;
    }
}
