<?php

namespace App\Policies;

use App\Models\AcademyCandidate;
use App\Models\User;
use App\Support\VisibilityScope;
use Illuminate\Database\Eloquent\Builder;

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
 *                     the candidate is still `pending`. What they can READ depends,
 *                     for DE and DDJ, on the «âmbito de visibilidade por papel»
 *                     setting (LF-100309, VisibilityScope): by default only the
 *                     candidates of their own structure; with `rede_inteira`, every
 *                     candidate (PR #144 — LF-189). They CANNOT do the final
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
    public const CEO_TIER = ['CEO', 'SuperAdmin'];

    /** Academy management — full, unscoped; owns the formando transition onward. */
    public const ACADEMY_TIER = ['AcademyDirector'];

    /** The recruiters. DDJ (JuniorDistrictDirector) is a functional ADDITION here
     *  — it had zero candidate access before Package U. */
    public const DIRECTOR_TIER = [
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NationalCoordinator',
        // LF-100326 — os regionais recrutam como o Coordenador (decisão do André).
        'NorthCoordinator',
        'SouthCoordinator',
        'OperationsDirector',
        'AdministrativeCoordinator',
    ];

    /**
     * Cargos recrutáveis (LF-1398), do topo para a base. As chaves são os papéis
     * da plataforma; os valores são as etiquetas guardadas em
     * `academy_candidates.cargo_pretendido` (as mesmas do formulário desde
     * sempre — não há migração nem tradução de valores antigos).
     */
    public const TARGET_ROLES = [
        'JuniorDistrictDirector' => 'Diretor Distrito Júnior',
        'TeamDirector' => 'Diretor de Equipa',
        'Consultant' => 'Consultor',
    ];

    /**
     * Cargos para os quais cada papel pode recrutar — SÓ para baixo (LF-1398):
     * DE → consultores; DDJ → DE ou consultores; Coordenador / Coordenador
     * Nacional → DDJ, DE ou consultores; CEO / SuperAdmin / Diretor de Academia
     * → tudo. O Diretor de Operações e o Coordenador Administrativo não pertencem
     * à hierarquia comercial (recrutam em nome da direção), pelo que ficam com a
     * lista completa, como o CEO.
     *
     * Devolve as etiquetas de `cargo_pretendido` (ver TARGET_ROLES), na ordem
     * do topo para a base. Vazio para quem não recruta.
     *
     * Nota: é um método público numa policy, logo o Gate também o regista como
     * "ability"; não é para ser usado com Gate::allows — é um helper de domínio
     * chamado pelo controller e pelas páginas (props `allowedTargetRoles`).
     */
    public function allowedTargetRoles(User $user): array
    {
        $all = array_values(self::TARGET_ROLES);

        if ($this->isManager($user) || $user->hasAnyRole(['OperationsDirector', 'AdministrativeCoordinator'])) {
            return $all;
        }

        if ($user->hasAnyRole(['NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator'])) {
            return $all;
        }

        if ($user->hasRole('JuniorDistrictDirector')) {
            return [self::TARGET_ROLES['TeamDirector'], self::TARGET_ROLES['Consultant']];
        }

        if ($user->hasRole('TeamDirector')) {
            return [self::TARGET_ROLES['Consultant']];
        }

        return [];
    }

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

    /**
     * Unscoped, act-at-any-status tier: CEO/SuperAdmin + AcademyDirector.
     * PRIVATE on purpose — every public method on a policy is registered as a
     * Gate ability, and this is a predicate, not an ability. The controller does
     * its own manager check off the tier constants above.
     */
    private function isManager(User $user): bool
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
        // Once a candidate has an owner, scope is decided by ownership ALONE.
        // referrer_id is only the legacy fallback for rows created before
        // owner_id existed — NOT a second, parallel scope. A union of the two
        // would keep the previous director in scope forever when a manager hands
        // the candidate to another director via the referrer picker (owner stale,
        // referrer new → both TRUE).
        if ($candidate->owner_id) {
            $linkId = (int) $candidate->owner_id;
        } elseif ($candidate->referrer_id) {
            $linkId = (int) $candidate->referrer_id;
        } else {
            return false;
        }

        return in_array($linkId, $this->structureIds($user), true);
    }

    /** O próprio e a sua estrutura (User::getTeamMembers()). */
    private function structureIds(User $user): array
    {
        // LF-100326 — os regionais: a sua estrutura, como o Coordenador.
        $ids = array_map('intval', \App\Support\RegionalCoordinators::teamMembers($user)->pluck('id')->all());
        $ids[] = (int) $user->id;

        return array_values(array_unique($ids));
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
     * Read a single candidate (the whole ficha: NIF, CC, morada, notas e
     * entrevistas).
     *
     * LF-100309 / LF-1398 — o DE e o DDJ só veem os SEUS candidatos (os da
     * própria estrutura, pela mesma regra da escrita: inDirectorScope) quando a
     * definição «âmbito de visibilidade por papel» os tem em
     * `propria_estrutura`, que é o valor por omissão. Com `rede_inteira` voltam
     * a ler todos, como no PR #144. Os outros papéis recrutadores não são
     * governados pela definição e continuam a ler todos.
     */
    public function view(User $user, AcademyCandidate $candidate): bool
    {
        if ($this->isManager($user)) {
            return true;
        }

        if (! $this->isDirector($user)) {
            return false;
        }

        return ! VisibilityScope::restrictsToOwnStructure($user, self::DIRECTOR_TIER)
            || $this->inDirectorScope($user, $candidate);
    }

    /**
     * A mesma regra de view(), escrita como filtro da LISTA — para que a lista
     * nunca mostre uma linha que a ficha recusa. Espelha inDirectorScope():
     * dono (owner_id) primeiro, referrer_id só nas linhas sem dono.
     *
     * Nota: método público numa policy (o Gate regista-o como "ability"); é um
     * helper de domínio chamado pelo controller, como allowedTargetRoles().
     */
    public function restrictListing(User $user, Builder $query): void
    {
        if ($this->isManager($user) || ! $this->isDirector($user)) {
            return;
        }

        // Só um papel que lê candidatos sozinho alarga pela união (DIRECTOR_TIER;
        // o CEO e a Academia já saíram acima). Formador, Gestora de Crédito &c.
        // não leem candidatos e não podem abrir a rede a um DE (revisão #384).
        if (! VisibilityScope::restrictsToOwnStructure($user, self::DIRECTOR_TIER)) {
            return;
        }

        $ids = $this->structureIds($user);

        $query->where(function (Builder $q) use ($ids) {
            $q->whereIn('owner_id', $ids)
                ->orWhere(function (Builder $legacy) use ($ids) {
                    $legacy->whereNull('owner_id')->whereIn('referrer_id', $ids);
                });
        });
    }

    /**
     * Read this candidate's DOCUMENTS (CC, certidão de registo criminal, IBAN…).
     *
     * This is deliberately NARROWER than view(): the all-candidates list read is
     * fine for names, but a candidate's identity documents are readable only by a
     * manager or a director with an actual relationship to the candidate — never
     * by any director-tier user who can merely see the list. There is NO
     * `pending` condition here (unlike the write rule): the owning director must
     * keep sight of the file after Academia converts the candidate to formando.
     */
    public function viewDocuments(User $user, AcademyCandidate $candidate): bool
    {
        return $this->isManager($user)
            || ($this->isDirector($user) && $this->inDirectorScope($user, $candidate));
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
