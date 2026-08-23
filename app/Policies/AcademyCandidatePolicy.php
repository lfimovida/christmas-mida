<?php

namespace App\Policies;

use App\Models\AcademyCandidate;
use App\Models\User;

/**
 * Package U — recruitment (LF-100082 / LF-100083 / LF-189).
 *
 * Replaces the ad-hoc isAdminRole()/isSupervisorRole() binary that lived in
 * AcademyCandidatesController with three explicit tiers:
 *
 *   • CEO tier      — CEO, SuperAdmin: everything, unscoped, incl. owner reassignment.
 *   • Academia      — AcademyDirector: everything, unscoped. Owns the candidate from
 *                     the formando transition onward and keeps reject/delete.
 *   • Director tier — the recruiters (Diretor de Equipa, DDJ, Coordenador,
 *                     Coordenador Nacional, Diretor de Operações, Coordenador
 *                     Administrativo). They may create candidates and do all the
 *                     PRE-formando work (interviews-as-notes, documents, advancing
 *                     the recruitment_stage) on candidates in their structure, while
 *                     the candidate is still `pending`. They can READ every candidate
 *                     (kept from PR #144 — LF-189), but they CANNOT do the final
 *                     conversion (register → formando), reject or delete.
 *
 * L&F flag: the exact per-role phasing (who owns interviews vs. document
 * organisation within the director tier) was agreed "in the WhatsApp" and is not
 * on the board. Default here = any director-tier user can do any recruitment
 * action up to formando; a stricter per-role split can be layered on top of these
 * abilities once the order arrives.
 */
class AcademyCandidatePolicy
{
    /** CEO / SuperAdmin — full, unscoped. */
    private const CEO_TIER = ['CEO', 'SuperAdmin'];

    /** Academy management — full, unscoped; owns the formando transition onward. */
    private const ACADEMY_TIER = ['AcademyDirector'];

    /** The recruiters. DDJ (JuniorDistrictDirector) is a functional ADDITION here
     *  — it had zero candidate access before Package U. */
    private const DIRECTOR_TIER = [
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        'OperationsDirector',
        'AdministrativeCoordinator',
    ];

    private function isCeo(User $user): bool
    {
        return $user->hasAnyRole(self::CEO_TIER);
    }

    private function isAcademy(User $user): bool
    {
        return $user->hasAnyRole(self::ACADEMY_TIER);
    }

    private function isDirector(User $user): bool
    {
        return $user->hasAnyRole(self::DIRECTOR_TIER);
    }

    /** Unscoped, act-at-any-status tier: CEO/SuperAdmin + AcademyDirector. */
    public function isManager(User $user): bool
    {
        return $this->isCeo($user) || $this->isAcademy($user);
    }

    private function isAnyRecruitmentRole(User $user): bool
    {
        return $this->isManager($user) || $this->isDirector($user);
    }

    /**
     * Is this candidate inside the director's own structure? Owner is the primary
     * link; referrer_id is honoured as a legacy fallback (rows created before
     * owner_id existed). Structure reuses User::getTeamMembers() — the same
     * machinery the process funnel uses (DE→consultores, DDJ→DEs+consultores, …).
     */
    private function inDirectorScope(User $user, AcademyCandidate $candidate): bool
    {
        if ($candidate->owner_id && (int) $candidate->owner_id === (int) $user->id) {
            return true;
        }
        if ($candidate->referrer_id && (int) $candidate->referrer_id === (int) $user->id) {
            return true;
        }

        $teamIds = $user->getTeamMembers()->pluck('id')->all();

        return ($candidate->owner_id && in_array((int) $candidate->owner_id, array_map('intval', $teamIds), true))
            || ($candidate->referrer_id && in_array((int) $candidate->referrer_id, array_map('intval', $teamIds), true));
    }

    /**
     * The shared write rule for the pre-formando actions (update, uploadDocument,
     * addNote, advanceStage): managers always; directors only on a candidate in
     * their scope AND still in the `pending` phase. Once the candidate leaves
     * `pending` the file belongs to Academia (LF-100083 boundary).
     */
    private function canManagePreFormando(User $user, AcademyCandidate $candidate): bool
    {
        if ($this->isManager($user)) {
            return true;
        }

        return $this->isDirector($user)
            && $candidate->status === 'pending'
            && $this->inDirectorScope($user, $candidate);
    }

    // ---- Abilities ---------------------------------------------------------

    /** Reach the candidates list at all. */
    public function viewAny(User $user): bool
    {
        return $this->isAnyRecruitmentRole($user);
    }

    /**
     * Read a single candidate. Every recruitment role sees every candidate — this
     * is the all-candidates read the director tier already had from PR #144 and
     * must NOT be regressed.
     */
    public function view(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isAnyRecruitmentRole($user);
    }

    /** Create/register a new candidate. Granted to the whole director tier. */
    public function create(User $user): bool
    {
        return $this->isAnyRecruitmentRole($user);
    }

    public function update(User $user, AcademyCandidate $candidate): bool
    {
        return $this->canManagePreFormando($user, $candidate);
    }

    public function uploadDocument(User $user, AcademyCandidate $candidate): bool
    {
        return $this->canManagePreFormando($user, $candidate);
    }

    public function addNote(User $user, AcademyCandidate $candidate): bool
    {
        return $this->canManagePreFormando($user, $candidate);
    }

    /** Move the candidate along the pre-formando recruitment funnel. */
    public function advanceStage(User $user, AcademyCandidate $candidate): bool
    {
        return $this->canManagePreFormando($user, $candidate);
    }

    /**
     * The final conversion candidato → formando. Reserved to Academia/CEO — this
     * is the LF-100083 boundary. Directors do everything up to, but not including,
     * this step.
     */
    public function register(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user);
    }

    public function reject(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user);
    }

    public function delete(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user);
    }

    public function sendEmail(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user);
    }

    /** Reassign the accountable owner. CEO/SuperAdmin + Academia. */
    public function reassignOwner(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user);
    }
}
