<?php

namespace App\Services\MidaDigest;

use App\Models\AcademySchedule;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Reminders\AtRiskPolicyService;
use App\Support\VisualDesignerAccess;
use Illuminate\Support\Facades\Cache;

/**
 * The "digest": the two or three things Mida would raise TODAY if she spoke
 * first. Until now she only ever answered — this is the one place that lets her
 * initiate, and it is deliberately tiny.
 *
 * Rules the whole file obeys:
 *
 *  - ROLE-SCOPED, never wider than the screen behind the link. Each item reuses
 *    the platform's own scoping (AtRiskPolicyService::scopeFor, the proposal
 *    visibility of ProcessManagementController) or narrows to the user's own
 *    records. An item is skipped entirely when the user cannot open its page,
 *    because a digest line that lands on a 403 is worse than no line.
 *  - COUNTS ONLY, never names. No client, holder or lead name appears in the
 *    text: a count cannot leak what a role was not allowed to read anyway.
 *  - AT MOST 3 items, warnings first — this is a nudge on a floating button,
 *    not a second dashboard.
 *
 * Cached per user for 15 minutes: the underlying data (an RVS snapshot, a
 * document review queue) does not move faster than that, and the widget asks on
 * every page load.
 */
class MidaDigestService
{
    /** Items shown at once. Hard cap — the bubble is a nudge, not a list. */
    public const MAX_ITEMS = 3;

    /** Per-user cache lifetime, in minutes. */
    public const CACHE_MINUTES = 15;

    /**
     * A lead assigned to someone and untouched for this many days is late.
     * Three working days is the window the lead pool itself works on (a
     * distributed lead is recovered after a few unanswered attempts).
     */
    public const LEAD_STALE_DAYS = 3;

    /** A training session this close is worth mentioning. */
    public const TRAINING_WINDOW_DAYS = 7;

    /**
     * Roles that can open /processos at all — mirrors
     * ProcessManagementController::checkAccess(). Anyone else never gets the
     * documents item.
     */
    private const PROCESS_VIEW_ROLES = [
        'CreditManager', 'CreditTeamManager', 'CEO', 'Consultant', 'TeamDirector',
        'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
        'AdministrativeCoordinator', 'OperationsDirector', 'FinancialDirector',
    ];

    /**
     * Roles that see every credit process; everyone else is narrowed below.
     * Mirrors MidaToolRegistry::visibleProposalsQuery().
     */
    private const PROCESS_ALL_ROLES = ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'];

    /** Roles whose credit processes are only their own (no team underneath). */
    private const PROCESS_SELF_ROLES = ['Consultant', 'AdministrativeCoordinator'];

    /**
     * @return list<array{key: string, text: string, url: string, severity: string}>
     */
    public function forUser(User $user): array
    {
        // LF-1437 — o 3D Designer não chega a leads, processos nem apólices:
        // não há nada para a Mida lhe levantar.
        if (VisualDesignerAccess::restricts($user)) {
            return [];
        }

        return Cache::remember(
            self::cacheKey($user),
            now()->addMinutes(self::CACHE_MINUTES),
            fn () => $this->build($user)
        );
    }

    /** Drop the memoised digest of one user (e.g. after they act on an item). */
    public static function forget(User $user): void
    {
        Cache::forget(self::cacheKey($user));
    }

    private static function cacheKey(User $user): string
    {
        return 'mida.digest.' . $user->id;
    }

    /**
     * @return list<array{key: string, text: string, url: string, severity: string}>
     */
    private function build(User $user): array
    {
        $items = array_values(array_filter([
            $this->overduePolicies($user),
            $this->processDocuments($user),
            $this->staleLeads($user),
            $this->upcomingTraining($user),
            $this->unreadNotifications($user),
        ]));

        // Warnings first, order otherwise preserved — the list above is already
        // in "how much does this cost me if I ignore it" order.
        usort($items, fn ($a, $b) => ($b['severity'] === 'warn' ? 1 : 0) <=> ($a['severity'] === 'warn' ? 1 : 0));

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    // ------------------------------------------------------------------ ITEMS --

    /**
     * Real Vida policies with a late receipt, over the same snapshot and the
     * same owner scope the "Apólices em Risco" page uses. Behind
     * users.can_access_insurance, exactly like the route it links to.
     */
    private function overduePolicies(User $user): ?array
    {
        if (! ($user->can_access_insurance ?? false)) {
            return null;
        }

        [$scope] = AtRiskPolicyService::scopeFor($user);
        $ownerIds = is_array($scope) ? $scope : null;

        $cards = app(AtRiskPolicyService::class)->counts($ownerIds, ['overdue'])['cards'] ?? [];
        $count = (int) ($cards['overdue']['policies'] ?? 0);

        if ($count < 1) {
            return null;
        }

        return [
            'key' => 'policies_overdue',
            'text' => $count === 1
                ? 'Tem 1 apólice com atraso de pagamento à sua responsabilidade.'
                : "Tem {$count} apólices com atraso de pagamento à sua responsabilidade.",
            'url' => route('reminders.at-risk', ['card' => 'overdue']),
            'severity' => 'warn',
        ];
    }

    /**
     * Documents waiting for a decision on the credit processes this user can
     * see. Same predicate as the process checklist: a slot document whose review
     * is still 'pending'.
     */
    private function processDocuments(User $user): ?array
    {
        $query = $this->visibleProposalsQuery($user);

        if (! $query) {
            return null;
        }

        $count = Document::whereIn('proposal_id', $query->select('id'))
            ->whereNotNull('funding_required_document_id')
            // LF-1460: os documentos do imóvel não se validam.
            ->outsidePropertySlots()
            ->where('review_status', 'pending')
            ->count();

        if ($count < 1) {
            return null;
        }

        return [
            'key' => 'process_documents_pending',
            'text' => $count === 1
                ? 'Há 1 documento por validar nos seus processos de crédito.'
                : "Há {$count} documentos por validar nos seus processos de crédito.",
            'url' => route('processes'),
            'severity' => 'warn',
        ];
    }

    /**
     * Leads that are the user's OWN (owner or assigned consultant) and have had
     * no contact for LEAD_STALE_DAYS. Deliberately narrower than the lead
     * visibility scope — the pool and the structure's leads are somebody else's
     * job, and a CEO does not want a count of the whole company here.
     */
    private function staleLeads(User $user): ?array
    {
        $cutoff = now()->subDays(self::LEAD_STALE_DAYS);

        $count = Lead::query()
            ->where(fn ($q) => $q->where('owner_id', $user->id)->orWhere('assigned_consultant_id', $user->id))
            ->whereNotIn('status', ['ganho', 'perdido'])
            ->where(fn ($q) => $q->whereNull('last_contacted_at')->orWhere('last_contacted_at', '<', $cutoff))
            ->where('created_at', '<', $cutoff)
            ->count();

        if ($count < 1) {
            return null;
        }

        $days = self::LEAD_STALE_DAYS;

        return [
            'key' => 'leads_no_contact',
            'text' => $count === 1
                ? "Tem 1 lead sua sem contacto há mais de {$days} dias."
                : "Tem {$count} leads suas sem contacto há mais de {$days} dias.",
            'url' => route('leads.index'),
            'severity' => 'warn',
        ];
    }

    /**
     * The user's next training session, as trainee or as trainer — the only two
     * calendars with a route they may actually open. Everybody else (the academy
     * management screens have their own role gate) gets nothing.
     */
    private function upcomingTraining(User $user): ?array
    {
        $trainee = AcademyTrainee::where('user_id', $user->id)->first();
        $trainer = $trainee ? null : AcademyTrainer::where('user_id', $user->id)->first();

        if (! $trainee && ! $trainer) {
            return null;
        }

        $query = AcademySchedule::query()
            ->where('status', '!=', 'cancelled')
            ->whereBetween('start_time', [now(), now()->addDays(self::TRAINING_WINDOW_DAYS)]);

        if ($trainee) {
            if (! $user->hasRole('Trainee')) {
                return null; // no calendar route they can open
            }
            $classIds = $trainee->activeEnrollments()->pluck('class_id')->all();
            $query->where(fn ($q) => $q->where('trainee_id', $trainee->id)->orWhereIn('class_id', $classIds));
            $url = route('academy.trainee.schedule');
        } else {
            if (! $user->hasRole('Trainer')) {
                return null;
            }
            $query->where('formador_id', $trainer->id);
            $url = route('academy.trainer.schedule.index');
        }

        $next = $query->orderBy('start_time')->first();

        if (! $next) {
            return null;
        }

        return [
            'key' => 'training_upcoming',
            'text' => 'Tem uma formação marcada para ' . $next->start_time->format('d/m') . ' às ' . $next->start_time->format('H:i') . '.',
            'url' => $url,
            'severity' => 'info',
        ];
    }

    /** Unread notifications — always the user's own, so always safe to show. */
    private function unreadNotifications(User $user): ?array
    {
        $count = $user->unreadNotifications()->count();

        if ($count < 1) {
            return null;
        }

        return [
            'key' => 'notifications_unread',
            'text' => $count === 1
                ? 'Tem 1 notificação por ler.'
                : "Tem {$count} notificações por ler.",
            'url' => route('notifications.index'),
            'severity' => 'info',
        ];
    }

    // ---------------------------------------------------------------- SCOPING --

    /**
     * The credit processes this user may see, mirroring
     * MidaToolRegistry::visibleProposalsQuery() (itself a mirror of
     * ProcessManagementController). Null when the role has no access at all.
     */
    private function visibleProposalsQuery(User $user)
    {
        $role = $user->getRoleNames()->first();

        if (! in_array($role, self::PROCESS_VIEW_ROLES, true)) {
            return null;
        }

        $base = Proposal::where('business_sector_id', 2);

        if (in_array($role, self::PROCESS_ALL_ROLES, true)) {
            return $base;
        }

        if (in_array($role, self::PROCESS_SELF_ROLES, true)) {
            return $base->where(fn ($q) => $q
                ->where('creator_id', $user->id)
                ->orWhere('assigned_id', $user->id));
        }

        // LF-100264: o resumo só lê — a equipa de ver.
        $teamIds = $user->getTeamViewScope()->pluck('id')->toArray();
        $teamIds[] = $user->id;

        return $base->where(fn ($q) => $q
            ->whereIn('creator_id', $teamIds)
            ->orWhereIn('assigned_id', $teamIds));
    }
}
