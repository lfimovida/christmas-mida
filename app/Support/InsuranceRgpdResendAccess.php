<?php

namespace App\Support;

use App\Models\Proposal;
use App\Models\User;
use App\Services\Reminders\ClientContactVisibility;

/**
 * LF-1113 fase 1b / LF-101093 — who resends an insurance RGPD request: the
 * proposal's creator, its assigned user, the AdministrativeCoordinator or the
 * CEO (spec §4). One rule for the «Reenviar pedido» guard, the staff card and
 * the bell of a failed request.
 */
final class InsuranceRgpdResendAccess
{
    public const ROLES = ['CEO', 'AdministrativeCoordinator'];

    /** The role rule alone (the caller has already checked that the user sees the proposal). */
    public static function roleAllows(User $user, Proposal $proposal): bool
    {
        return in_array($user->getRoleNames()->first(), self::ROLES, true)
            || (int) $proposal->creator_id === (int) $user->id
            || (int) $proposal->assigned_id === (int) $user->id;
    }

    /**
     * The client's data are anonymised for this user (no names, emails nor
     * the relay's reason): the same list ProposalsController::anonymisesClientData uses.
     */
    public static function anonymised(User $user): bool
    {
        return in_array($user->getRoleNames()->first(), ClientContactVisibility::NEVER_ROLES, true);
    }

    /**
     * LF-101093 — this user can act on a request that did not go out: opens
     * the proposal (InsuranceProposalViewAccess), sees the client's data and
     * the reason, and may resend.
     */
    public static function canFollowUp(?User $user, Proposal $proposal): bool
    {
        return $user !== null
            && InsuranceProposalViewAccess::refusal($user, $proposal) === null
            && ! self::anonymised($user)
            && self::roleAllows($user, $proposal);
    }

    /**
     * LF-101093 — who is rung when a request stops going out: the creator if
     * they can follow it up, else the assigned user under the same test, else
     * nobody (the error tracker still hears of it).
     */
    public static function followUpRecipient(Proposal $proposal): ?User
    {
        foreach ([$proposal->creator_id, $proposal->assigned_id] as $id) {
            $user = $id ? User::find($id) : null;
            if (self::canFollowUp($user, $proposal)) {
                return $user;
            }
        }

        return null;
    }
}
