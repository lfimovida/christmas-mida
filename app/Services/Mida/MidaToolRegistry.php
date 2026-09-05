<?php

namespace App\Services\Mida;

use App\Http\Controllers\LeadController;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProcessManagementController;
use App\Models\AcademyModule;
use App\Models\AcademySchedule;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyVideoProgress;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\Document;
use App\Models\FineExtraction;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\ProcessNote;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\MidaKnowledgeService;
use App\Services\Mida\MidaManualService;
use App\Services\Reminders\AtRiskPolicyService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Defines the tools Mida may call, filters them by the caller's role, and
 * dispatches execution. Write tools call the SAME controller methods the UI
 * uses, so authorization, validation and side effects (notifications, RGPD
 * gating, pending_side sync) can never diverge from the rest of the app.
 *
 * Every write tool follows a dry-run protocol: the model must preview with
 * dry_run=true, get user confirmation, then persist with dry_run=false.
 */
class MidaToolRegistry
{
    public function __construct(private readonly MidaKnowledgeService $knowledge)
    {
    }

    /** Roles allowed to view credit processes (mirrors ProcessManagementController::checkAccess). */
    private const PROCESS_VIEW_ROLES = [
        'CreditManager', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector',
        'Coordinator', 'NationalCoordinator', 'AdministrativeCoordinator',
        'OperationsDirector', 'FinancialDirector',
    ];

    /** Roles that can move a process stage / priority / assignment. */
    private const PROCESS_EDIT_ROLES = [
        'CreditManager', 'CEO', 'TeamDirector', 'JuniorDistrictDirector',
        'Coordinator', 'NationalCoordinator', 'OperationsDirector',
    ];

    /** Roles that see every policy; everyone else only sees their own. */
    private const POLICY_PRIVILEGED_ROLES = [
        'CEO', 'AdministrativeCoordinator', 'FinancialDirector', 'CreditManager', 'OperationsDirector',
    ];

    /** Roles that can cancel / reactivate a policy (mirrors PolicyController). */
    private const POLICY_ADMIN_ROLES = ['AdministrativeCoordinator', 'CEO'];

    /**
     * Roles that may read ANOTHER agent's commission data. Mirrors
     * ComissoesController / CommissionController, where privilege both lifts the
     * self-scope and bypasses the month publication gate.
     */
    private const COMMISSION_PRIVILEGED_ROLES = ['CEO', 'FinancialDirector'];

    /**
     * Roles whose User::getTeamMembers() actually returns somebody. Used to gate
     * the team-shaped tools so a Consultant never gets an empty tool offered.
     */
    private const TEAM_ROLES = [
        'TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager', 'Coordinator',
        'NationalCoordinator', 'CEO', 'OperationsDirector', 'FinancialDirector',
    ];

    /** Leads seen company-wide (mirrors LeadController::COMPANY_WIDE_ROLES). */
    private const LEAD_COMPANY_WIDE_ROLES = [
        'CEO', 'AdministrativeCoordinator', 'Coordinator', 'NationalCoordinator',
        'OperationsDirector', 'FinancialDirector', 'MarketingDirector', 'CreditManager',
    ];

    /** Leads scoped to the caller alone (mirrors LeadController::scopeIds). */
    private const LEAD_SELF_ONLY_ROLES = ['Consultant', 'Trainee', 'RealEstateAgent'];

    /**
     * Roles allowed to read a FINE extraction through Mida. Deliberately NARROWER
     * than the UI: the bank-manager screens scope CreditTeamManager per assigned
     * process (ProcessManagementController::assertBankManagerProcessScope) and
     * that check is not reproducible from a tool, so she is left out here.
     */
    private const FINE_VIEW_ROLES = ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'];

    private const WRITE_TOOLS = [
        'add_process_note', 'update_process_priority', 'update_process_stage',
        'assign_process', 'cancel_policy', 'reactivate_policy',
        'add_lead_note', 'mark_notification_read',
    ];

    /**
     * OpenAI tool definitions available to this user, filtered by role.
     */
    public function definitionsForUser(User $user): array
    {
        $role = $user->getRoleNames()->first();
        $defs = [];

        foreach ($this->catalog() as $name => $tool) {
            if ($tool['roles'] === '*' || in_array($role, $tool['roles'], true)) {
                $defs[] = ['type' => 'function', 'function' => $tool['def']];
            }
        }

        return $defs;
    }

    /** Names of the write tools currently available to this user. */
    public function availableWriteTools(User $user): array
    {
        $role = $user->getRoleNames()->first();
        $names = [];
        foreach ($this->catalog() as $name => $tool) {
            if (! in_array($name, self::WRITE_TOOLS, true)) {
                continue;
            }
            if ($tool['roles'] === '*' || in_array($role, $tool['roles'], true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Execute a tool call. Returns ['ok' => bool, 'content' => string-json].
     */
    public function execute(string $name, array $args, User $user): array
    {
        $catalog = $this->catalog();
        if (! isset($catalog[$name])) {
            return $this->fail("Ferramenta desconhecida: {$name}");
        }

        // Defense in depth: re-check role gating at execution time.
        $role = $user->getRoleNames()->first();
        $tool = $catalog[$name];
        if ($tool['roles'] !== '*' && ! in_array($role, $tool['roles'], true)) {
            return $this->fail("Não tem permissão para usar a ferramenta '{$name}'.");
        }

        try {
            return match ($name) {
                'get_current_user' => $this->getCurrentUser($user),
                'list_processes' => $this->listProcesses($args, $user),
                'get_process' => $this->getProcess($args, $user),
                'list_policies' => $this->listPolicies($args, $user),
                'get_policy' => $this->getPolicy($args, $user),
                'list_notifications' => $this->listNotifications($args, $user),
                'search_product_docs' => $this->searchProductDocs($args),
                'search_user_manual' => $this->searchUserManual($args, $user),
                'get_commission_summary' => $this->getCommissionSummary($args, $user),
                'list_commission_months' => $this->listCommissionMonths($args, $user),
                'list_commission_policies' => $this->listCommissionPolicies($args, $user),
                'get_wallet_status' => $this->getWalletStatus($args, $user),
                'get_debt_and_retention' => $this->getDebtAndRetention($args, $user),
                'get_policy_risk_counts' => $this->getPolicyRiskCounts($args, $user),
                'list_at_risk_policies' => $this->listAtRiskPolicies($args, $user),
                'search_policy_holder' => $this->searchPolicyHolder($args, $user),
                'get_process_pipeline_counts' => $this->getProcessPipelineCounts($args, $user),
                'get_process_documents_status' => $this->getProcessDocumentsStatus($args, $user),
                'get_fine_summary' => $this->getFineSummary($args, $user),
                'list_leads' => $this->listLeads($args, $user),
                'get_leads_pipeline_counts' => $this->getLeadsPipelineCounts($args, $user),
                'list_team_members' => $this->listTeamMembers($args, $user),
                'get_production_summary' => $this->getProductionSummary($args, $user),
                'get_academy_progress' => $this->getAcademyProgress($args, $user),
                'list_upcoming_trainings' => $this->listUpcomingTrainings($args, $user),
                'add_lead_note' => $this->addLeadNote($args, $user),
                'mark_notification_read' => $this->markNotificationRead($args, $user),
                'add_process_note' => $this->addProcessNote($args, $user),
                'update_process_priority' => $this->updateProcessPriority($args, $user),
                'update_process_stage' => $this->updateProcessStage($args, $user),
                'assign_process' => $this->assignProcess($args, $user),
                'cancel_policy' => $this->cancelPolicy($args, $user),
                'reactivate_policy' => $this->reactivatePolicy($args, $user),
                default => $this->fail("Ferramenta não implementada: {$name}"),
            };
        } catch (Throwable $e) {
            return $this->fail('Erro ao executar a ferramenta: ' . $e->getMessage());
        }
    }

    // ----------------------------------------------------------------- READ --

    private function getCurrentUser(User $user): array
    {
        return $this->ok([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->getRoleNames()->first(),
            'agent_code' => $user->agent_code ?? null,
            'is_interno' => (bool) ($user->is_interno ?? false),
        ]);
    }

    private function listProcesses(array $args, User $user): array
    {
        $query = $this->visibleProposalsQuery($user);

        if (! empty($args['stage'])) {
            $query->where('stage', $args['stage']);
        }
        if (! empty($args['priority'])) {
            $query->where('priority', $args['priority']);
        }
        if (! empty($args['search'])) {
            $term = '%' . $args['search'] . '%';
            $query->where(fn ($q) => $q->where('number', 'like', $term));
        }

        $total = (clone $query)->count();
        $limit = min(max((int) ($args['limit'] ?? 20), 1), 50);
        $rows = $query->orderByDesc('updated_at')->limit($limit)->get();

        $userNames = $this->userNameMap($rows);

        $data = $rows->map(fn ($p) => [
            'id' => $p->id,
            'number' => $p->number,
            'stage' => $p->stage,
            'priority' => $p->priority,
            // Derived (not the raw column) so Mida and the lateral card always
            // report the same side even after a raw-SQL stage advance. See
            // Proposal::effectivePendingSide().
            'pending_side' => $p->effectivePendingSide(),
            'creator' => $userNames[$p->creator_id] ?? null,
            'assigned_to' => $userNames[$p->assigned_id] ?? null,
            'updated_at' => optional($p->updated_at)->toDateString(),
        ])->values();

        return $this->ok(['returned' => $data->count(), 'total_matching' => $total, 'processes' => $data]);
    }

    private function getProcess(array $args, User $user): array
    {
        $id = (int) ($args['id'] ?? 0);
        $proposal = $this->visibleProposalsQuery($user)->find($id);
        if (! $proposal) {
            return $this->fail("Processo {$id} não encontrado ou sem acesso.");
        }

        $notes = ProcessNote::where('proposal_id', $proposal->id)
            ->latest()->limit(10)->get()
            ->map(fn ($n) => [
                'note' => $n->note,
                'created_at' => optional($n->created_at)->toDateTimeString(),
            ]);

        $names = $this->userNameMap(collect([$proposal]));

        return $this->ok([
            'id' => $proposal->id,
            'number' => $proposal->number,
            'stage' => $proposal->stage,
            'priority' => $proposal->priority,
            // Derived (not the raw column) so Mida and the lateral card always
            // report the same side even after a raw-SQL stage advance. See
            // Proposal::effectivePendingSide().
            'pending_side' => $proposal->effectivePendingSide(),
            'creator' => $names[$proposal->creator_id] ?? null,
            'assigned_to' => $names[$proposal->assigned_id] ?? null,
            'created_at' => optional($proposal->created_at)->toDateTimeString(),
            'recent_notes' => $notes,
        ]);
    }

    private function listPolicies(array $args, User $user): array
    {
        $query = Policy::query()->with(['insuranceType', 'policyStatus', 'user']);

        if (! in_array($user->getRoleNames()->first(), self::POLICY_PRIVILEGED_ROLES, true)) {
            $query->where('user_id', $user->id);
        }
        if (! empty($args['search'])) {
            $query->where('number', 'like', '%' . $args['search'] . '%');
        }

        $total = (clone $query)->count();
        $limit = min(max((int) ($args['limit'] ?? 20), 1), 50);
        $rows = $query->orderByDesc('updated_at')->limit($limit)->get();

        $data = $rows->map(fn ($p) => $this->policySummary($p))->values();

        return $this->ok(['returned' => $data->count(), 'total_matching' => $total, 'policies' => $data]);
    }

    private function getPolicy(array $args, User $user): array
    {
        $policy = $this->visiblePolicy((int) ($args['id'] ?? 0), $user);
        if (! $policy) {
            return $this->fail('Apólice não encontrada ou sem acesso.');
        }

        return $this->ok($this->policySummary($policy));
    }

    private function listNotifications(array $args, User $user): array
    {
        $limit = min(max((int) ($args['limit'] ?? 10), 1), 30);
        $onlyUnread = (bool) ($args['only_unread'] ?? false);

        $q = $user->notifications();
        if ($onlyUnread) {
            $q = $user->unreadNotifications();
        }

        $rows = $q->latest()->limit($limit)->get()->map(fn ($n) => [
            'id' => $n->id,
            'type' => class_basename($n->type),
            'data' => $n->data,
            'read' => $n->read_at !== null,
            'created_at' => optional($n->created_at)->toDateTimeString(),
        ]);

        // Return the TRUE totals (not just the page size) so the model reports
        // accurate counts even when more notifications exist than the limit.
        return $this->ok([
            'returned' => $rows->count(),
            'total_unread' => $user->unreadNotifications()->count(),
            'total' => $user->notifications()->count(),
            'notifications' => $rows,
        ]);
    }

    /**
     * Semantic search over the RVS product documents (IPC / Condições Gerais).
     * Read-only and user-independent — the documents are the same for everyone.
     */
    private function searchProductDocs(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            return $this->fail('A pergunta (query) é obrigatória.');
        }

        if (! $this->knowledge->hasDocuments()) {
            return $this->fail('A base de conhecimento de produtos ainda não foi carregada.');
        }

        $limit = min(max((int) ($args['limit'] ?? 5), 1), 8);
        $results = $this->knowledge->search($query, $limit);

        if ($results === []) {
            return $this->ok([
                'returned' => 0,
                'passages' => [],
                'note' => 'Nada encontrado nos documentos para esta pergunta. Não invente — diga que não encontrou.',
            ]);
        }

        $passages = array_map(fn ($r) => [
            'source' => $r['citation'],
            'product' => $r['product'],
            'doc_type' => $r['doc_type'],
            'heading' => $r['heading'],
            'relevance' => round($r['score'], 3),
            'text' => $r['content'],
        ], $results);

        return $this->ok([
            'returned' => count($passages),
            'passages' => $passages,
            'note' => 'Responda apenas com base nestes excertos e cite a fonte (produto + documento). Se não bastarem, diga-o.',
        ]);
    }

    /**
     * Semantic search over the user manual (how to use the application).
     * Role-filtered: only articles the user may see are considered.
     */
    private function searchUserManual(array $args, User $user): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            return $this->fail('A pergunta (query) é obrigatória.');
        }

        $results = app(MidaManualService::class)->search($query, $user->getRoleNames()->all());

        if ($results === []) {
            return $this->ok([
                'returned' => 0,
                'passages' => [],
                'note' => 'Nada encontrado no manual do utilizador para esta pergunta. Não invente — diga que não encontrou e sugira contactar o suporte.',
            ]);
        }

        $passages = array_map(fn ($r) => [
            'source' => $r['citation'],
            'title' => $r['title'],
            'slug' => $r['slug'],
            'relevance' => round($r['score'], 3),
            'text' => $r['content'],
        ], $results);

        return $this->ok([
            'returned' => count($passages),
            'passages' => $passages,
            'note' => 'Responda apenas com base nestes excertos e cite o artigo do manual (título). Se não bastarem, diga-o.',
        ]);
    }

    // ------------------------------------------------------ READ: COMISSÕES --

    /**
     * One month of the caller's commission, or of another agent's when the caller
     * is CEO / FinancialDirector. Non-privileged callers only ever see months the
     * company has published (GeneralSetting::isCommissionMonthPublished), exactly
     * like /comissoes.
     *
     * The headline figures follow the UI, not the raw columns: gross is the
     * ACTIVE-ONLY gross (Commission::getActiveOnlyGrossCommission) and net is
     * net_amount plus adjustments — the same arithmetic the PDF and the
     * cancellation-debt page do.
     */
    private function getCommissionSummary(array $args, User $user): array
    {
        [$target, $error] = $this->resolveCommissionTarget($args, $user);
        if ($error !== null) {
            return $this->fail($error);
        }

        $query = Commission::where('user_id', $target->id)
            ->with(['commissionStatus', 'adjustments', 'policies', 'commissionFundings',
                'commissionFundingTotals', 'commissionInsuranceTotals', 'commissionTeamOverrides']);

        $year = (int) ($args['year'] ?? 0);
        $month = (int) ($args['month'] ?? 0);

        if ($year > 0 && $month > 0) {
            if (! $this->commissionMonthVisible($user, $year, $month)) {
                return $this->fail("A comissão de {$month}/{$year} ainda não foi publicada.");
            }
            $commission = $query->where('year', $year)->where('month', $month)->first();
        } else {
            // Latest month the caller may actually see.
            $commission = $query->orderByDesc('year')->orderByDesc('month')->get()
                ->first(fn (Commission $c) => $this->commissionMonthVisible($user, (int) $c->year, (int) $c->month));
        }

        if (! $commission) {
            return $this->fail('Não existe comissão publicada para esse período.');
        }

        $policies = $commission->policies;

        return $this->ok([
            'user' => $target->name,
            'year' => (int) $commission->year,
            'month' => (int) $commission->month,
            'status' => optional($commission->commissionStatus)->name,
            'status_slug' => optional($commission->commissionStatus)->slug,
            'total_api' => round((float) $commission->total_api, 2),
            'gross_commission' => $commission->getActiveOnlyGrossCommission(),
            'adjustments' => round((float) $commission->adjustments->sum('amount'), 2),
            'net_amount' => round((float) $commission->net_amount + (float) $commission->adjustments->sum('amount'), 2),
            'retention_fund' => round((float) $commission->retention_fund, 2),
            'cancellation_debt_created' => round((float) $commission->cancellation_debt_created, 2),
            'cancellation_debt_deducted' => round((float) $commission->cancellation_debt_deducted, 2),
            'policies_active' => $policies->where('status', '!=', 'C')->count(),
            'policies_cancelled' => $policies->where('status', 'C')->count(),
            'fundings' => $commission->commissionFundings->count(),
            'has_receipt' => $commission->hasReceipt(),
            'is_paid' => $commission->isPaid(),
        ]);
    }

    /** The months the caller may see, newest first, with the net actually paid. */
    private function listCommissionMonths(array $args, User $user): array
    {
        [$target, $error] = $this->resolveCommissionTarget($args, $user);
        if ($error !== null) {
            return $this->fail($error);
        }

        $limit = min(max((int) ($args['limit'] ?? 12), 1), 24);

        $rows = Commission::where('user_id', $target->id)
            ->with(['commissionStatus', 'adjustments'])
            ->orderByDesc('year')->orderByDesc('month')
            ->get()
            ->filter(fn (Commission $c) => $this->commissionMonthVisible($user, (int) $c->year, (int) $c->month));

        $total = $rows->count();

        $data = $rows->take($limit)->map(fn (Commission $c) => [
            'year' => (int) $c->year,
            'month' => (int) $c->month,
            'status' => optional($c->commissionStatus)->name,
            'net_amount' => round((float) $c->net_amount + (float) $c->adjustments->sum('amount'), 2),
        ])->values();

        return $this->ok([
            'user' => $target->name,
            'returned' => $data->count(),
            'total_matching' => $total,
            'months' => $data,
        ]);
    }

    /** The individual policy lines behind one commission month. */
    private function listCommissionPolicies(array $args, User $user): array
    {
        [$target, $error] = $this->resolveCommissionTarget($args, $user);
        if ($error !== null) {
            return $this->fail($error);
        }

        $year = (int) ($args['year'] ?? 0);
        $month = (int) ($args['month'] ?? 0);
        if ($year <= 0 || $month <= 0) {
            return $this->fail('Indique o ano (year) e o mês (month) da comissão.');
        }
        if (! $this->commissionMonthVisible($user, $year, $month)) {
            return $this->fail("A comissão de {$month}/{$year} ainda não foi publicada.");
        }

        $commission = Commission::where('user_id', $target->id)
            ->where('year', $year)->where('month', $month)->first();
        if (! $commission) {
            return $this->fail("Não existe comissão de {$month}/{$year} para {$target->name}.");
        }

        $query = CommissionPolicy::where('commission_id', $commission->id);
        if (! empty($args['status'])) {
            $query->where('status', (string) $args['status']);
        }
        if (! empty($args['type'])) {
            $query->where('type', (string) $args['type']);
        }
        if (! empty($args['policy_number'])) {
            $query->where('policy_number', 'like', '%' . $args['policy_number'] . '%');
        }

        $total = (clone $query)->count();
        $limit = min(max((int) ($args['limit'] ?? 20), 1), 50);

        $rows = $query->orderByDesc('total_commission')->limit($limit)->get()->map(fn (CommissionPolicy $p) => [
            'policy_number' => $p->policy_number,
            'insurance_type' => $p->insurance_type,
            'status' => $p->status,
            'type' => $p->policyType(),
            'start_date' => $p->start_date ? (string) $p->start_date : null,
            'cancel_date' => $p->cancel_date ? (string) $p->cancel_date : null,
            'total_api' => round((float) $p->total_api, 2),
            'total_commission' => round((float) $p->total_commission, 2),
            'months_paid' => (int) $p->months_paid,
        ])->values();

        return $this->ok([
            'user' => $target->name,
            'year' => $year,
            'month' => $month,
            'returned' => $rows->count(),
            'total_matching' => $total,
            'sum_total_commission' => round((float) (clone $query)->sum('total_commission'), 2),
            'note' => 'status: A = ativa, C = anulada, R = estorno.',
            'lines' => $rows,
        ]);
    }

    /**
     * Wallet (carteira) position: API of the live book against the unlock
     * threshold. Mirrors CommissionController::getUserWalletValue() and
     * CommissionSetting::getWalletUnlockThreshold(); the personal bar always uses
     * the Consultant threshold, exactly like the dashboard.
     */
    private function getWalletStatus(array $args, User $user): array
    {
        [$target, $error] = $this->resolveCommissionTarget($args, $user);
        if ($error !== null) {
            return $this->fail($error);
        }

        $personal = $this->walletValueFor([$target->id]);
        $threshold = (int) CommissionSetting::getWalletUnlockThreshold('Consultant', null, $target);
        $unlocked = (bool) ($target->wallet_force_unlocked ?? false) || (bool) ($target->wallet_unlocked ?? false);

        $payload = [
            'user' => $target->name,
            'personal' => [
                'wallet_value' => $personal,
                'threshold' => $threshold,
                'missing' => max(0.0, round($threshold - $personal, 2)),
                'unlocked' => $unlocked,
                'unlock_start_date' => $target->unlock_start_date ? (string) $target->unlock_start_date : null,
                'register_date' => $target->register_date ? (string) $target->register_date : null,
            ],
        ];

        // Only Consultant and TeamDirector have a wallet unlock at all
        // (WalletUnlockVerifier::supportsRole); the team bar is the TeamDirector's.
        if ($target->getRoleNames()->first() === 'TeamDirector') {
            $teamIds = $target->subordinates()->pluck('id')->all();
            $teamThreshold = (int) CommissionSetting::getWalletUnlockThreshold('TeamDirector');
            $teamValue = $teamIds === [] ? 0.0 : $this->walletValueFor($teamIds);

            $payload['team'] = [
                'members' => count($teamIds),
                'wallet_value' => $teamValue,
                'threshold' => $teamThreshold,
                'missing' => max(0.0, round($teamThreshold - $teamValue, 2)),
                'unlocked' => (bool) ($target->team_wallet_unlocked ?? false),
                'unlock_start_date' => $target->team_unlock_start_date ? (string) $target->team_unlock_start_date : null,
            ];
        }

        return $this->ok($payload);
    }

    /** Cancellation debt balance + accumulated retention fund. */
    private function getDebtAndRetention(array $args, User $user): array
    {
        [$target, $error] = $this->resolveCommissionTarget($args, $user);
        if ($error !== null) {
            return $this->fail($error);
        }

        $retention = (float) ($target->opening_retention_fund ?? 0)
            + (float) Commission::where('user_id', $target->id)->sum('retention_fund');

        $ledger = CancellationDebtBalance::where('user_id', $target->id)
            ->orderByDesc('id')->limit(5)->get()
            ->map(fn (CancellationDebtBalance $e) => [
                'entry_type' => $e->entry_type,
                'amount' => round((float) $e->amount, 2),
                'balance_after' => round((float) $e->balance_after, 2),
                'description' => $e->description,
                'created_at' => optional($e->created_at)->toDateString(),
            ])->values();

        return $this->ok([
            'user' => $target->name,
            'cancellation_debt_balance' => round(CancellationDebtBalance::latestBalanceFor($target->id), 2),
            'retention_fund_total' => round($retention, 2),
            'recent_entries' => $ledger,
        ]);
    }

    // ------------------------------------------------- READ: CARTEIRA / RVS --

    /**
     * The five Real Vida cards (em cobrança / em atraso / em anulação / recibos
     * cobrados / recibos anulados) over the snapshot the platform mirrors, scoped
     * by AtRiskPolicyService::scopeFor — CEO and FinancialDirector see the whole
     * book, everyone else their own plus their team's.
     */
    private function getPolicyRiskCounts(array $args, User $user): array
    {
        if ($guard = $this->requireInsuranceAccess($user)) {
            return $guard;
        }

        [$ownerIds] = $this->rvsScope($user);
        $service = app(AtRiskPolicyService::class);
        $counts = $service->counts($ownerIds);

        return $this->ok([
            'scope' => $ownerIds === null ? 'toda a empresa' : 'próprio + equipa',
            'cards' => $counts['cards'] ?? [],
            'last_sync' => $counts['last_sync'] ?? null,
            'overdue_priorities' => $service->overduePriorities($ownerIds),
            'note' => 'Números do último snapshot importado da Real Vida — não recalculados em tempo real.',
        ]);
    }

    /** The policies behind one Real Vida card, worst first. */
    private function listAtRiskPolicies(array $args, User $user): array
    {
        if ($guard = $this->requireInsuranceAccess($user)) {
            return $guard;
        }

        $card = (string) ($args['card'] ?? AtRiskPolicyService::DEFAULT_CARD);
        if (! array_key_exists($card, AtRiskPolicyService::CARDS)) {
            return $this->fail('Categoria inválida. Use: ' . implode(', ', array_keys(AtRiskPolicyService::CARDS)) . '.');
        }

        $priority = in_array($args['priority'] ?? null, AtRiskPolicyService::PRIORITY_LEVELS, true)
            ? (string) $args['priority']
            : null;

        [$ownerIds, $showOwner] = $this->rvsScope($user);
        $rows = app(AtRiskPolicyService::class)->list($ownerIds, $card, null, $priority);

        $limit = min(max((int) ($args['limit'] ?? 15), 1), 40);

        return $this->ok([
            'card' => $card,
            'card_label' => AtRiskPolicyService::CARDS[$card],
            'returned' => min($rows->count(), $limit),
            'total_matching' => $rows->count(),
            'policies' => $rows->take($limit)->map(fn (array $r) => $this->atRiskRow($r, $showOwner))->values(),
        ]);
    }

    /** Search a client / policy across every Real Vida card the caller may see. */
    private function searchPolicyHolder(array $args, User $user): array
    {
        if ($guard = $this->requireInsuranceAccess($user)) {
            return $guard;
        }

        $term = trim((string) ($args['query'] ?? ''));
        if ($term === '') {
            return $this->fail('O termo de pesquisa (query) é obrigatório.');
        }

        [$ownerIds, $showOwner] = $this->rvsScope($user);
        $rows = app(AtRiskPolicyService::class)->search($ownerIds, $term, null, null, $showOwner);

        $limit = min(max((int) ($args['limit'] ?? 15), 1), 40);

        return $this->ok([
            'returned' => min($rows->count(), $limit),
            'total_matching' => $rows->count(),
            'results' => $rows->take($limit)->map(fn (array $r) => $this->atRiskRow($r, $showOwner))->values(),
            'note' => 'Pesquisa sobre o snapshot da Real Vida (nome do titular, NIF ou número de apólice).',
        ]);
    }

    // -------------------------------------------------- READ: PROCESSOS/DOCS --

    /** How the visible credit pipeline is distributed by stage and priority. */
    private function getProcessPipelineCounts(array $args, User $user): array
    {
        $base = $this->visibleProposalsQuery($user);

        $byStage = (clone $base)->selectRaw('stage, COUNT(*) as total')
            ->groupBy('stage')->pluck('total', 'stage');

        $byPriority = (clone $base)->selectRaw('priority, COUNT(*) as total')
            ->groupBy('priority')->pluck('total', 'priority');

        $terminal = ['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'];

        return $this->ok([
            'total' => (int) $byStage->sum(),
            'open' => (int) $byStage->reject(fn ($n, $stage) => in_array($stage, $terminal, true))->sum(),
            'by_stage' => $byStage->map(fn ($n) => (int) $n),
            'by_priority' => $byPriority->map(fn ($n) => (int) $n),
        ]);
    }

    /** Documental checklist of a credit process: what is still missing. */
    private function getProcessDocumentsStatus(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }

        $proposal->loadProposalDetails();
        $summary = $proposal->fundingDocumentSlotSummary(true);
        $missing = collect($proposal->fundingMissingDocumentSlots(true))
            ->map(fn (array $slot) => $slot['label'] ?? $slot['title'])
            ->take(20)->values();

        $pendingReview = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->where('review_status', 'pending')->count();

        return $this->ok([
            'process' => $proposal->number ?? $proposal->id,
            'stage' => $proposal->stage,
            'slots_filled' => (int) ($summary['filled'] ?? 0),
            'slots_total' => (int) ($summary['total'] ?? 0),
            'missing_documents' => $missing,
            'documents_pending_review' => $pendingReview,
            'docs_request_sent_at' => optional($proposal->docs_request_sent_at)->toDateString(),
            'docs_submitted_at' => optional($proposal->docs_submitted_at)->toDateString(),
        ]);
    }

    /** Summary of the FINE (Ficha de Informação Normalizada) read from a process. */
    private function getFineSummary(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }

        $extractions = FineExtraction::where('proposal_id', $proposal->id)
            ->orderBy('scenario_index')->orderByDesc('id')
            ->limit(6)->get();

        if ($extractions->isEmpty()) {
            return $this->ok([
                'process' => $proposal->number ?? $proposal->id,
                'returned' => 0,
                'extractions' => [],
                'note' => 'Este processo ainda não tem FINE extraída.',
            ]);
        }

        $fields = ['tipo_cenario', 'montante_credito', 'prazo_meses', 'tipo_taxa', 'spread', 'tan', 'prestacao'];

        $data = $extractions->map(function (FineExtraction $e) use ($fields) {
            $scenarios = collect(is_array($e->scenarios) ? $e->scenarios : [])
                ->take(4)
                ->map(fn ($s) => collect(is_array($s) ? $s : [])->only($fields)->all())
                ->values();

            return [
                'id' => $e->id,
                'bank' => $e->bank_name,
                'scenario_index' => (int) $e->scenario_index,
                'status' => $e->status,
                'file' => $e->original_filename,
                'valor_imovel' => is_array($e->extracted) ? ($e->extracted['valor_imovel'] ?? null) : null,
                'scenarios' => $scenarios,
            ];
        })->values();

        return $this->ok([
            'process' => $proposal->number ?? $proposal->id,
            'returned' => $data->count(),
            'extractions' => $data,
            'note' => 'Valores extraídos automaticamente da FINE — são uma sugestão, confirmados pelo gestor de crédito antes de irem para o mapa.',
        ]);
    }

    // ------------------------------------------------------------ READ: LEADS --

    /** Leads visible to the caller (own / structure / pool), newest first. */
    private function listLeads(array $args, User $user): array
    {
        $query = $this->visibleLeadsQuery($user);

        if (! empty($args['status'])) {
            $query->where('status', (string) $args['status']);
        }
        if (! empty($args['interest'])) {
            $query->where('interest', (string) $args['interest']);
        }
        if (! empty($args['search'])) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $args['search']) . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term)
                ->orWhere('phone_normalized', 'like', $term));
        }

        $total = (clone $query)->count();
        $limit = min(max((int) ($args['limit'] ?? 15), 1), 40);

        $rows = $query->with(['assignedConsultant:id,name', 'owner:id,name'])
            ->orderByDesc('updated_at')->limit($limit)->get()
            ->map(fn (Lead $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'phone' => $l->phone,
                'email' => $l->email,
                'status' => $l->status,
                'interest' => $l->interest,
                'source' => Lead::normaliseSource($l->source),
                'assigned_to' => optional($l->assignedConsultant)->name,
                'owner' => optional($l->owner)->name,
                'last_contacted_at' => optional($l->last_contacted_at)->toDateString(),
                'created_at' => optional($l->created_at)->toDateString(),
            ])->values();

        return $this->ok(['returned' => $rows->count(), 'total_matching' => $total, 'leads' => $rows]);
    }

    /** Lead counts per pipeline stage, within the caller's scope. */
    private function getLeadsPipelineCounts(array $args, User $user): array
    {
        $counts = $this->visibleLeadsQuery($user)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status');

        $byStatus = [];
        foreach (Lead::STATUSES as $status) {
            $byStatus[$status] = (int) ($counts[$status] ?? 0);
        }

        return $this->ok([
            'total' => array_sum($byStatus),
            'by_status' => $byStatus,
        ]);
    }

    // ------------------------------------------------- READ: EQUIPA/PRODUÇÃO --

    /** The caller's downline, exactly as User::getTeamMembers() defines it. */
    private function listTeamMembers(array $args, User $user): array
    {
        $members = $user->getTeamMembers();
        $limit = min(max((int) ($args['limit'] ?? 25), 1), 60);

        $rows = $members->take($limit)->map(fn (User $m) => [
            'id' => $m->id,
            'name' => $m->name,
            'role' => $m->getRoleNames()->first(),
            'agent_code' => $m->agent_code ?? null,
            'wallet_unlocked' => (bool) ($m->wallet_force_unlocked ?? false) || (bool) ($m->wallet_unlocked ?? false),
        ])->values();

        return $this->ok([
            'returned' => $rows->count(),
            'total_matching' => $members->count(),
            'members' => $rows,
        ]);
    }

    /**
     * Production in a period: API of policies started and deed amount of
     * fundings, for the caller alone or for the caller plus his downline.
     * Same sources as RankingController (insuranceProduction / fundingProduction).
     */
    private function getProductionSummary(array $args, User $user): array
    {
        $year = (int) ($args['year'] ?? 0) ?: (int) now()->year;
        $month = (int) ($args['month'] ?? 0);

        if ($month < 0 || $month > 12) {
            return $this->fail('Mês inválido (1-12), ou omita para o ano inteiro.');
        }

        $from = $month > 0 ? Carbon::create($year, $month, 1)->startOfMonth() : Carbon::create($year, 1, 1)->startOfYear();
        $to = $month > 0 ? (clone $from)->endOfMonth() : (clone $from)->endOfYear();

        $wantsTeam = ($args['scope'] ?? 'me') === 'team';
        if ($wantsTeam && ! in_array($user->getRoleNames()->first(), self::TEAM_ROLES, true)) {
            return $this->fail('A sua função não tem equipa associada — só consigo mostrar a sua produção pessoal.');
        }

        $ids = [$user->id];
        if ($wantsTeam) {
            $ids = array_values(array_unique(array_merge($ids, $user->getTeamMembers()->pluck('id')->all())));
        }

        $activeStatusId = PolicyStatus::where('slug', 'active')->value('id');

        $policies = Policy::whereIn('user_id', $ids)
            ->whereNull('cancel_date')
            ->when($activeStatusId, fn ($q) => $q->where('policy_status_id', $activeStatusId))
            ->whereBetween('start_date', [$from, $to]);

        $fundings = Funding::whereIn('user_id', $ids)->whereBetween('deed_date', [$from, $to]);

        return $this->ok([
            'scope' => $wantsTeam ? 'próprio + equipa' : 'próprio',
            'people' => count($ids),
            'year' => $year,
            'month' => $month > 0 ? $month : null,
            'insurance' => [
                'policies' => (clone $policies)->count(),
                'api' => round((float) (clone $policies)->sum(DB::raw('base_api + complementary_api')), 2),
            ],
            'funding' => [
                'deeds' => (clone $fundings)->count(),
                'amount' => round((float) (clone $fundings)->sum('deed_amount'), 2),
            ],
        ]);
    }

    // ---------------------------------------------------------- READ: ACADEMIA --

    /**
     * The caller's OWN academy progress. Mirrors
     * AcademyTraineesController::myProgress(): curriculum filtered by the
     * candidate's cargo, video completion from academy_video_progress and the
     * best graded attempt per quiz.
     */
    private function getAcademyProgress(array $args, User $user): array
    {
        $trainee = AcademyTrainee::where('user_id', $user->id)
            ->with(['candidate', 'quizAttempts.quiz'])->first();

        if (! $trainee) {
            return $this->ok([
                'has_trainee_record' => false,
                'note' => 'Este utilizador não tem percurso de formação associado.',
            ]);
        }

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        $modules = AcademyModule::where('is_active', true)
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->with('videos')->orderBy('ordem')->get();

        $progress = AcademyVideoProgress::where('user_id', $user->id)->get()->keyBy('video_id');

        $rows = [];
        $pcts = [];

        foreach ($modules as $module) {
            $videos = $module->videos;
            $done = $videos->filter(fn ($v) => $progress->get($v->id)?->completed_at !== null)->count();
            $pct = $videos->count() > 0 ? (int) round($done / $videos->count() * 100) : null;

            if ($pct !== null) {
                $pcts[] = $pct;
            }

            $rows[] = [
                'module' => $module->nome,
                'videos_done' => $done,
                'videos_total' => $videos->count(),
                'videos_pct' => $pct,
            ];
        }

        $attempts = $trainee->quizAttempts
            ->where('status', 'graded')
            ->filter(fn ($a) => $a->score !== null)
            ->sortByDesc('started_at')
            ->take(10)
            ->map(fn ($a) => [
                'quiz' => optional($a->quiz)->titulo,
                'score' => round((float) $a->score, 2),
                'completed_at' => optional($a->completed_at)->toDateString(),
            ])->values();

        return $this->ok([
            'has_trainee_record' => true,
            'status' => $trainee->status,
            'overall_videos_pct' => $pcts === [] ? null : (int) round(array_sum($pcts) / count($pcts)),
            'modules' => $rows,
            'graded_quizzes' => $attempts,
        ]);
    }

    /**
     * The caller's next training sessions — as trainee (own + enrolled class) or
     * as trainer (sessions he leads). Nothing for anyone else: the academy
     * management calendars have their own role gate we do not reproduce here.
     */
    private function listUpcomingTrainings(array $args, User $user): array
    {
        $limit = min(max((int) ($args['limit'] ?? 10), 1), 20);
        $query = AcademySchedule::query()->where('status', '!=', 'cancelled');

        $trainee = AcademyTrainee::where('user_id', $user->id)->first();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if ($trainee) {
            $classIds = $trainee->enrollments()->pluck('class_id')->all();
            $query->where(fn ($q) => $q->where('trainee_id', $trainee->id)->orWhereIn('class_id', $classIds));
        } elseif ($trainer) {
            $query->where('formador_id', $trainer->id);
        } else {
            return $this->ok([
                'returned' => 0,
                'trainings' => [],
                'note' => 'Este utilizador não tem formações associadas (não é formando nem formador).',
            ]);
        }

        $rows = $query->with(['academyClass:id,nome', 'module:id,nome'])
            ->where('start_time', '>=', now())
            ->orderBy('start_time')->limit($limit)->get()
            ->map(fn (AcademySchedule $s) => [
                'title' => $s->title,
                'class' => optional($s->academyClass)->nome,
                'module' => optional($s->module)->nome,
                'start_time' => optional($s->start_time)->toDateTimeString(),
                'end_time' => optional($s->end_time)->toDateTimeString(),
                'location' => $s->location,
                'status' => $s->status,
            ])->values();

        return $this->ok(['returned' => $rows->count(), 'trainings' => $rows]);
    }

    // ---------------------------------------------------------------- WRITE --

    private function addLeadNote(array $args, User $user): array
    {
        $lead = Lead::find((int) ($args['lead_id'] ?? 0));
        if (! $lead || ! $this->ownsLead($lead, $user)) {
            return $this->fail('Lead não encontrada ou fora da sua estrutura.');
        }

        $note = trim((string) ($args['note'] ?? ''));
        if ($note === '') {
            return $this->fail('O texto da nota é obrigatório.');
        }

        $contacted = (bool) ($args['contacted'] ?? false);

        if ($this->isDryRun($args)) {
            return $this->preview('add_lead_note', [
                'lead' => $lead->name,
                'note' => $note,
                'marca_como_contactada' => $contacted,
            ]);
        }

        return $this->invokeController(
            fn () => app(LeadController::class)
                ->addNote($this->makeRequest(['note' => $note, 'contacted' => $contacted], $user), $lead->id),
            $user
        );
    }

    private function markNotificationRead(array $args, User $user): array
    {
        $all = (bool) ($args['all'] ?? false);
        $id = trim((string) ($args['notification_id'] ?? ''));

        if (! $all && $id === '') {
            return $this->fail('Indique notification_id ou all=true.');
        }

        if ($all) {
            if ($this->isDryRun($args)) {
                return $this->preview('mark_notification_read', [
                    'ação' => 'marcar TODAS as notificações como lidas',
                    'por_ler' => $user->unreadNotifications()->count(),
                ]);
            }

            return $this->invokeController(fn () => app(NotificationsController::class)->markAllAsRead(), $user);
        }

        $notification = $user->notifications()->find($id);
        if (! $notification) {
            return $this->fail('Notificação não encontrada.');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('mark_notification_read', [
                'notificação' => class_basename($notification->type),
                'data' => optional($notification->created_at)->toDateTimeString(),
            ]);
        }

        return $this->invokeController(fn () => app(NotificationsController::class)->markAsRead($id), $user);
    }

    private function addProcessNote(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }
        $note = trim((string) ($args['note'] ?? ''));
        if ($note === '') {
            return $this->fail('O texto da nota é obrigatório.');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('add_process_note', [
                'process' => $proposal->number ?? $proposal->id,
                'note' => $note,
            ]);
        }

        return $this->invokeController(
            fn () => app(ProcessManagementController::class)
                ->addProcessNote($this->makeRequest(['note' => $note], $user), $proposal->id),
            $user
        );
    }

    private function updateProcessPriority(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }
        $priority = (string) ($args['priority'] ?? '');
        if (! in_array($priority, ['alta', 'media', 'baixa'], true)) {
            return $this->fail("Prioridade inválida. Use 'alta', 'media' ou 'baixa'.");
        }

        if ($this->isDryRun($args)) {
            return $this->preview('update_process_priority', [
                'process' => $proposal->number ?? $proposal->id,
                'from' => $proposal->priority,
                'to' => $priority,
            ]);
        }

        return $this->invokeController(
            fn () => app(ProcessManagementController::class)
                ->updatePriority($this->makeRequest(['priority' => $priority], $user), $proposal->id),
            $user
        );
    }

    private function updateProcessStage(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }
        $stage = (string) ($args['stage'] ?? '');
        if ($stage === '') {
            return $this->fail('A etapa (stage) é obrigatória.');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('update_process_stage', [
                'process' => $proposal->number ?? $proposal->id,
                'from' => $proposal->stage,
                'to' => $stage,
            ]);
        }

        return $this->invokeController(
            fn () => app(ProcessManagementController::class)
                ->updateStage($this->makeRequest(['stage' => $stage], $user), $proposal->id),
            $user
        );
    }

    private function assignProcess(array $args, User $user): array
    {
        $proposal = $this->visibleProposalsQuery($user)->find((int) ($args['process_id'] ?? 0));
        if (! $proposal) {
            return $this->fail('Processo não encontrado ou sem acesso.');
        }
        $assignedId = (int) ($args['assigned_id'] ?? 0);
        if ($assignedId <= 0) {
            return $this->fail('assigned_id é obrigatório (ID do utilizador).');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('assign_process', [
                'process' => $proposal->number ?? $proposal->id,
                'assign_to' => optional(User::find($assignedId))->name ?? "utilizador #{$assignedId}",
            ]);
        }

        return $this->invokeController(
            fn () => app(ProcessManagementController::class)
                ->updateAssignment($this->makeRequest(['assigned_id' => $assignedId], $user), $proposal->id),
            $user
        );
    }

    private function cancelPolicy(array $args, User $user): array
    {
        $policy = $this->visiblePolicy((int) ($args['policy_id'] ?? 0), $user);
        if (! $policy) {
            return $this->fail('Apólice não encontrada ou sem acesso.');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('cancel_policy', [
                'policy' => $policy->number ?? $policy->id,
            ]);
        }

        return $this->invokeController(
            fn () => app(PolicyController::class)->cancel($policy->id),
            $user
        );
    }

    private function reactivatePolicy(array $args, User $user): array
    {
        $policy = $this->visiblePolicy((int) ($args['policy_id'] ?? 0), $user);
        if (! $policy) {
            return $this->fail('Apólice não encontrada ou sem acesso.');
        }

        if ($this->isDryRun($args)) {
            return $this->preview('reactivate_policy', [
                'policy' => $policy->number ?? $policy->id,
            ]);
        }

        return $this->invokeController(
            fn () => app(PolicyController::class)->reactivate($policy->id),
            $user
        );
    }

    // --------------------------------------------------------------- HELPERS --

    /**
     * Funding-process visibility, mirroring
     * ProcessManagementController::getFilteredProposalsQuery().
     */
    private function visibleProposalsQuery(User $user)
    {
        $role = $user->getRoleNames()->first();
        $base = Proposal::where('business_sector_id', 2);

        if (in_array($role, ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'], true)) {
            return $base;
        }

        if (in_array($role, ['Consultant', 'AdministrativeCoordinator'], true)) {
            return $base->where(fn ($q) => $q
                ->where('creator_id', $user->id)
                ->orWhere('assigned_id', $user->id));
        }

        // Team roles: own + team's processes.
        $teamIds = $user->getTeamMembers()->pluck('id')->toArray();
        $teamIds[] = $user->id;

        return $base->where(fn ($q) => $q
            ->whereIn('creator_id', $teamIds)
            ->orWhereIn('assigned_id', $teamIds));
    }

    /**
     * Whose commission data a tool call is about. Defaults to the caller; only
     * CEO / FinancialDirector may name someone else, mirroring
     * CommissionController::getCommissionSummary().
     *
     * @return array{0: ?User, 1: ?string}  [target, error]
     */
    private function resolveCommissionTarget(array $args, User $user): array
    {
        $requested = (int) ($args['user_id'] ?? 0);

        if ($requested <= 0 || $requested === $user->id) {
            return [$user, null];
        }

        if (! in_array($user->getRoleNames()->first(), self::COMMISSION_PRIVILEGED_ROLES, true)) {
            return [null, 'Só posso consultar as suas próprias comissões — não tenho acesso às de outros colaboradores.'];
        }

        $target = User::find($requested);

        return [$target, $target ? null : "Utilizador {$requested} não encontrado."];
    }

    /**
     * Commission months are hidden from the team until the company publishes
     * them. CEO / FinancialDirector see every month, published or not.
     */
    private function commissionMonthVisible(User $user, int $year, int $month): bool
    {
        if (in_array($user->getRoleNames()->first(), self::COMMISSION_PRIVILEGED_ROLES, true)) {
            return true;
        }

        return GeneralSetting::isCommissionMonthPublished($year, $month);
    }

    /** API of the live book of these users (CommissionController::getUserWalletValue). */
    private function walletValueFor(array $userIds): float
    {
        $total = Policy::whereIn('user_id', $userIds)
            ->whereNull('cancel_date')
            ->where('current_payment_status', '!=', 'cancelled')
            ->sum(DB::raw('base_api + complementary_api'));

        return round((float) $total, 2);
    }

    /**
     * The insurance area is behind users.can_access_insurance in every
     * controller that touches the Real Vida book; the tools honour it too.
     */
    private function requireInsuranceAccess(User $user): ?array
    {
        if (! ($user->can_access_insurance ?? false)) {
            return $this->fail('Não tem acesso à área de seguros, por isso não consigo consultar a carteira Real Vida.');
        }

        return null;
    }

    /**
     * @return array{0: ?array<int,int>, 1: bool}  [ownerUserIds (null = whole company), showOwner]
     */
    private function rvsScope(User $user): array
    {
        [$scope, , $showOwner] = AtRiskPolicyService::scopeFor($user);

        return [$scope === 'all' ? null : $scope, (bool) $showOwner];
    }

    /** Trim an AtRiskPolicyService row down to what the model needs. */
    private function atRiskRow(array $row, bool $showOwner): array
    {
        $out = [
            'policy_number' => $row['policy_number'] ?? null,
            'holder' => $row['holder_name'] ?? null,
            'product' => $row['product'] ?? null,
            'report' => $row['report_label'] ?? ($row['report'] ?? null),
            'receipts' => $row['receipts'] ?? 0,
            'amount' => $row['amount'] ?? 0,
            'days_overdue' => $row['days_overdue'] ?? 0,
            'due_date' => $row['due_date'] ? (string) $row['due_date'] : null,
        ];

        if ($showOwner) {
            $out['consultant'] = $row['owner_name'] ?? null;
        }

        return $out;
    }

    /**
     * Lead visibility, mirroring LeadController::scopeIds() + applyScope():
     * own / structure leads, plus the central pool and leads that belong to
     * nobody — which everyone may see and claim.
     */
    private function visibleLeadsQuery(User $user)
    {
        $role = $user->getRoleNames()->first();

        if (in_array($role, self::LEAD_COMPANY_WIDE_ROLES, true)) {
            return Lead::query();
        }

        $scopeIds = in_array($role, self::LEAD_SELF_ONLY_ROLES, true)
            ? [$user->id]
            : $user->getAllSubordinates()->pluck('id')->push($user->id)->unique()->values()->all();

        return Lead::query()->where(function ($q) use ($scopeIds) {
            $q->whereIn('owner_id', $scopeIds)
                ->orWhereIn('assigned_consultant_id', $scopeIds)
                ->orWhere(fn ($p) => $p->availableInPool())
                ->orWhere(fn ($p) => $p->unowned());
        });
    }

    /**
     * Ownership check for lead MUTATIONS, mirroring
     * LeadController::findOwnedLead(): pool availability does NOT grant write
     * access, only actual ownership (or a company-wide role) does.
     */
    private function ownsLead(Lead $lead, User $user): bool
    {
        $role = $user->getRoleNames()->first();

        if (in_array($role, self::LEAD_COMPANY_WIDE_ROLES, true)) {
            return true;
        }

        $scopeIds = in_array($role, self::LEAD_SELF_ONLY_ROLES, true)
            ? [$user->id]
            : $user->getAllSubordinates()->pluck('id')->push($user->id)->unique()->values()->all();

        return in_array($lead->owner_id, $scopeIds, true)
            || in_array($lead->assigned_consultant_id, $scopeIds, true);
    }

    private function visiblePolicy(int $id, User $user): ?Policy
    {
        $query = Policy::with(['insuranceType', 'policyStatus', 'user']);
        if (! in_array($user->getRoleNames()->first(), self::POLICY_PRIVILEGED_ROLES, true)) {
            $query->where('user_id', $user->id);
        }

        return $query->find($id);
    }

    private function policySummary(Policy $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->number,
            'insurance_type' => optional($p->insuranceType)->name,
            'status' => optional($p->policyStatus)->name,
            'cancel_date' => $p->cancel_date ? (string) $p->cancel_date : null,
            'is_reactivated' => (bool) ($p->is_reactivated ?? false),
            'holder' => optional($p->user)->name,
        ];
    }

    private function userNameMap($proposals): array
    {
        $ids = collect($proposals)
            ->flatMap(fn ($p) => [$p->creator_id, $p->assigned_id])
            ->filter()->unique()->values();

        return User::whereIn('id', $ids)->pluck('name', 'id')->toArray();
    }

    /**
     * Build a synthetic Request carrying the tool args, bound to the real user.
     * The controller reads inputs from it; Auth::user() still resolves the
     * logged-in user, so all permission checks behave exactly as in the UI.
     */
    private function makeRequest(array $params, User $user): Request
    {
        $request = Request::create('/mida/internal', 'POST', $params);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /**
     * Run a controller call and normalise its JSON/redirect/exception result
     * into a tool result.
     */
    private function invokeController(callable $call, User $user): array
    {
        try {
            $response = $call();

            $content = method_exists($response, 'getContent') ? $response->getContent() : '';
            $decoded = json_decode((string) $content, true);

            if (is_array($decoded) && array_key_exists('success', $decoded)) {
                return ($decoded['success'] ?? false)
                    ? $this->ok($decoded)
                    : $this->fail($decoded['message'] ?? 'A operação não foi concluída.');
            }

            // Redirect / non-JSON success path.
            return $this->ok(['success' => true]);
        } catch (ValidationException $e) {
            return $this->fail('Validação falhou: ' . implode(' ', collect($e->errors())->flatten()->all()));
        } catch (HttpExceptionInterface $e) {
            return $this->fail($e->getMessage() ?: ('Pedido rejeitado (HTTP ' . $e->getStatusCode() . ').'));
        }
    }

    private function isDryRun(array $args): bool
    {
        // Fail safe: anything other than an explicit false is treated as a preview.
        return ($args['dry_run'] ?? true) !== false;
    }

    private function preview(string $tool, array $payload): array
    {
        return $this->ok([
            'dry_run' => true,
            'tool' => $tool,
            'preview' => $payload,
            'note' => 'Pré-visualização — nada foi alterado. Confirme com o utilizador e volte a chamar com dry_run=false.',
        ]);
    }

    private function ok(array $data): array
    {
        return ['ok' => true, 'content' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    private function fail(string $message): array
    {
        return ['ok' => false, 'content' => json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)];
    }

    /**
     * Tool catalog: name => [def (OpenAI function schema), roles, ...].
     */
    private function catalog(): array
    {
        return [
            'get_current_user' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_current_user',
                    'description' => 'Obtém o perfil do utilizador atual (nome, email, função/role, código de agente). Use para saber quem está a falar e o que pode fazer.',
                    'parameters' => ['type' => 'object', 'properties' => (object) []],
                ],
            ],
            'list_processes' => [
                'roles' => self::PROCESS_VIEW_ROLES,
                'def' => [
                    'name' => 'list_processes',
                    'description' => 'Lista processos de crédito (gestão de crédito) visíveis para o utilizador, com filtros opcionais. Devolve apenas os processos a que o utilizador tem acesso.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'stage' => ['type' => 'string', 'description' => 'Filtrar por etapa exata (ex.: "Documentos em validação").'],
                            'priority' => ['type' => 'string', 'enum' => ['alta', 'media', 'baixa'], 'description' => 'Filtrar por prioridade.'],
                            'search' => ['type' => 'string', 'description' => 'Procurar pelo número do processo.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de resultados (1-50, por omissão 20).'],
                        ],
                    ],
                ],
            ],
            'get_process' => [
                'roles' => self::PROCESS_VIEW_ROLES,
                'def' => [
                    'name' => 'get_process',
                    'description' => 'Obtém o detalhe de um processo de crédito (etapa, prioridade, responsável, notas recentes) pelo seu ID.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer', 'description' => 'ID do processo.']],
                    ],
                ],
            ],
            'list_policies' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_policies',
                    'description' => 'Lista apólices. Funções privilegiadas veem todas; restantes veem apenas as suas. Filtro opcional por número.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'search' => ['type' => 'string', 'description' => 'Procurar pelo número da apólice.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de resultados (1-50, por omissão 20).'],
                        ],
                    ],
                ],
            ],
            'get_policy' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_policy',
                    'description' => 'Obtém o detalhe de uma apólice pelo seu ID (número, tipo, estado, datas).',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['id'],
                        'properties' => ['id' => ['type' => 'integer', 'description' => 'ID da apólice.']],
                    ],
                ],
            ],
            'list_notifications' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_notifications',
                    'description' => 'Lista as notificações do próprio utilizador (mais recentes primeiro).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'only_unread' => ['type' => 'boolean', 'description' => 'Apenas não lidas.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de resultados (1-30, por omissão 10).'],
                        ],
                    ],
                ],
            ],
            'search_product_docs' => [
                'roles' => '*',
                'def' => [
                    'name' => 'search_product_docs',
                    'description' => 'Pesquisa nos documentos oficiais dos seguros da Real Vida — Informações Pré-Contratuais (IPC) e Condições Gerais (CG) — para responder a questões sobre coberturas, exclusões, períodos de carência, capitais, garantias, definições e condições dos produtos (Saúde, Saúde Único, Acidentes Pessoais Global, Vida Pleno, Vida Habitação). Use SEMPRE esta ferramenta para perguntas sobre o que um seguro cobre/exclui ou as suas condições, e responda apenas com base nos excertos devolvidos, citando a fonte. Não invente cláusulas.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['query'],
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'A pergunta ou termos a procurar, em linguagem natural (ex.: "o seguro de saúde cobre fisioterapia?", "período de carência", "exclusões da morte por acidente").'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de excertos a devolver (1-8, por omissão 5).'],
                        ],
                    ],
                ],
            ],
            'search_user_manual' => [
                'roles' => '*',
                'def' => [
                    'name' => 'search_user_manual',
                    'description' => 'Pesquisa no manual do utilizador da plataforma LF Seguros para responder a perguntas sobre COMO USAR A APLICAÇÃO — "como faço X", "onde encontro Y", "como funciona a funcionalidade Z", passos de um ecrã ou fluxo. NÃO usar para condições, coberturas ou exclusões dos produtos de seguro (para isso use search_product_docs). Responda apenas com base nos excertos devolvidos, citando o artigo do manual (título).',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['query'],
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'A pergunta em linguagem natural (ex.: "como crio uma proposta?", "onde vejo as minhas comissões?", "como funciona a gestão de crédito?").'],
                        ],
                    ],
                ],
            ],

            'get_commission_summary' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_commission_summary',
                    'description' => 'Resumo da comissão de um mês do próprio utilizador: total API, comissão bruta (só apólices ativas), acertos, líquido a receber, fundo de retenção, dívida de cancelados e estado (pendente de recibo / pendente de pagamento / pago). Omita year/month para obter o mês mais recente já publicado. Só CEO e Diretor Financeiro podem indicar user_id de outro colaborador; os restantes vêem apenas os seus meses publicados.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'year' => ['type' => 'integer', 'description' => 'Ano (ex.: 2026).'],
                            'month' => ['type' => 'integer', 'description' => 'Mês 1-12.'],
                            'user_id' => ['type' => 'integer', 'description' => 'Apenas CEO/Diretor Financeiro: ID de outro colaborador.'],
                        ],
                    ],
                ],
            ],
            'list_commission_months' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_commission_months',
                    'description' => 'Lista os meses de comissão visíveis (mais recentes primeiro) com o valor líquido de cada um. Use para responder a "quanto ganhei nos últimos meses" ou para descobrir que meses existem antes de pedir o detalhe.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de meses (1-24, por omissão 12).'],
                            'user_id' => ['type' => 'integer', 'description' => 'Apenas CEO/Diretor Financeiro.'],
                        ],
                    ],
                ],
            ],
            'list_commission_policies' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_commission_policies',
                    'description' => 'Detalhe linha a linha de uma comissão: apólices que a compõem, com API, comissão, meses pagos e se estão ativas (A), anuladas (C) ou em estorno (R). Requer ano e mês.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['year', 'month'],
                        'properties' => [
                            'year' => ['type' => 'integer'],
                            'month' => ['type' => 'integer', 'description' => 'Mês 1-12.'],
                            'status' => ['type' => 'string', 'enum' => ['A', 'C', 'R'], 'description' => 'A = ativa, C = anulada, R = estorno.'],
                            'type' => ['type' => 'string', 'enum' => ['P', 'T', 'WP', 'WT'], 'description' => 'P = pessoal, T = equipa, WP/WT = carteira pessoal/equipa.'],
                            'policy_number' => ['type' => 'string', 'description' => 'Filtrar por número de apólice.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de linhas (1-50, por omissão 20).'],
                            'user_id' => ['type' => 'integer', 'description' => 'Apenas CEO/Diretor Financeiro.'],
                        ],
                    ],
                ],
            ],
            'get_wallet_status' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_wallet_status',
                    'description' => 'Situação da carteira (wallet): API da carteira viva, limiar de desbloqueio, quanto falta e se já está desbloqueada, mais a data de início do período de avaliação. Para Diretores de Equipa devolve também a carteira de equipa.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'Apenas CEO/Diretor Financeiro.'],
                        ],
                    ],
                ],
            ],
            'get_debt_and_retention' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_debt_and_retention',
                    'description' => 'Saldo da dívida de cancelados e total acumulado do fundo de retenção, com os últimos movimentos do razão.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'Apenas CEO/Diretor Financeiro.'],
                        ],
                    ],
                ],
            ],
            'get_policy_risk_counts' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_policy_risk_counts',
                    'description' => 'Quadro da carteira Real Vida: quantas apólices/recibos estão em cobrança, com atraso de pagamento, em processo de anulação, cobrados e anulados, com valores e a data do último sincronismo. Use para "quantas apólices tenho em atraso/em cobrança/em anulação". CEO e Diretor Financeiro veem a empresa toda; os restantes veem a sua carteira e a da sua equipa.',
                    'parameters' => ['type' => 'object', 'properties' => (object) []],
                ],
            ],
            'list_at_risk_policies' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_at_risk_policies',
                    'description' => 'Lista as apólices de uma das categorias da carteira Real Vida (em cobrança, atraso, anulação, cobrados, anulados), das mais críticas para as menos. No cartão "overdue" pode filtrar por prioridade (dias de atraso).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'card' => ['type' => 'string', 'enum' => ['in_collection', 'overdue', 'pending_cancellation', 'paid', 'cancelled'], 'description' => 'Categoria; por omissão "overdue" (atraso de pagamento).'],
                            'priority' => ['type' => 'string', 'enum' => ['very_high', 'high', 'medium', 'low'], 'description' => 'Só no cartão overdue: >90, >60, >30 ou até 30 dias.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de apólices (1-40, por omissão 15).'],
                        ],
                    ],
                ],
            ],
            'search_policy_holder' => [
                'roles' => '*',
                'def' => [
                    'name' => 'search_policy_holder',
                    'description' => 'Procura um cliente ou apólice no quadro da Real Vida por nome do titular, NIF ou número de apólice, em todas as categorias ao mesmo tempo. Use para "o cliente X tem alguma apólice com problemas?".',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['query'],
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Nome, NIF ou número de apólice.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de resultados (1-40, por omissão 15).'],
                        ],
                    ],
                ],
            ],
            'get_process_pipeline_counts' => [
                'roles' => self::PROCESS_VIEW_ROLES,
                'def' => [
                    'name' => 'get_process_pipeline_counts',
                    'description' => 'Distribuição dos processos de crédito visíveis por etapa e por prioridade, com o total e quantos ainda estão em curso. Use para "como está o meu pipeline" antes de listar processos.',
                    'parameters' => ['type' => 'object', 'properties' => (object) []],
                ],
            ],
            'get_process_documents_status' => [
                'roles' => self::PROCESS_VIEW_ROLES,
                'def' => [
                    'name' => 'get_process_documents_status',
                    'description' => 'Estado documental de um processo de crédito: quantos campos do checklist estão preenchidos, que documentos faltam, quantos aguardam validação e as datas de pedido/submissão.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id'],
                        'properties' => ['process_id' => ['type' => 'integer', 'description' => 'ID do processo.']],
                    ],
                ],
            ],
            'get_fine_summary' => [
                'roles' => self::FINE_VIEW_ROLES,
                'def' => [
                    'name' => 'get_fine_summary',
                    'description' => 'Resumo das FINE (Fichas de Informação Normalizada) extraídas de um processo de crédito: banco, cenários com montante, prazo, tipo de taxa, spread, TAN e prestação. Os valores são extraídos automaticamente e carecem de confirmação do gestor de crédito.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id'],
                        'properties' => ['process_id' => ['type' => 'integer', 'description' => 'ID do processo.']],
                    ],
                ],
            ],
            'list_leads' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_leads',
                    'description' => 'Lista leads visíveis para o utilizador (as suas / da sua estrutura, mais as que estão no Centro de Leads por atribuir), com estado, interesse, origem e último contacto.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido']],
                            'interest' => ['type' => 'string', 'enum' => ['seguro', 'financiamento', 'imobiliario']],
                            'search' => ['type' => 'string', 'description' => 'Nome, email ou telefone.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de leads (1-40, por omissão 15).'],
                        ],
                    ],
                ],
            ],
            'get_leads_pipeline_counts' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_leads_pipeline_counts',
                    'description' => 'Contagem das leads visíveis por estado do funil (novo, contactado, qualificado, proposta, ganho, perdido).',
                    'parameters' => ['type' => 'object', 'properties' => (object) []],
                ],
            ],
            'list_team_members' => [
                'roles' => self::TEAM_ROLES,
                'def' => [
                    'name' => 'list_team_members',
                    'description' => 'Lista os colaboradores da estrutura do utilizador (a sua equipa directa ou toda a sua árvore, consoante a função), com função, código de agente e se têm a carteira desbloqueada.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de pessoas (1-60, por omissão 25).'],
                        ],
                    ],
                ],
            ],
            'get_production_summary' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_production_summary',
                    'description' => 'Produção num período: API de apólices iniciadas e montante de escrituras de financiamento. scope="me" (por omissão) para a produção pessoal, scope="team" para o próprio mais a estrutura (só para funções com equipa). Omita month para o ano inteiro.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'year' => ['type' => 'integer', 'description' => 'Ano; por omissão o ano corrente.'],
                            'month' => ['type' => 'integer', 'description' => 'Mês 1-12; omita para o ano inteiro.'],
                            'scope' => ['type' => 'string', 'enum' => ['me', 'team']],
                        ],
                    ],
                ],
            ],
            'get_academy_progress' => [
                'roles' => '*',
                'def' => [
                    'name' => 'get_academy_progress',
                    'description' => 'Progresso do próprio utilizador na Academia: percentagem de vídeos concluídos por módulo, média global e notas dos questionários já corrigidos. Só devolve dados do próprio.',
                    'parameters' => ['type' => 'object', 'properties' => (object) []],
                ],
            ],
            'list_upcoming_trainings' => [
                'roles' => '*',
                'def' => [
                    'name' => 'list_upcoming_trainings',
                    'description' => 'Próximas formações do utilizador — como formando (as suas e as da turma em que está inscrito) ou como formador (as que dá). Devolve data/hora, título, módulo, turma e local.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'limit' => ['type' => 'integer', 'description' => 'Máx. de sessões (1-20, por omissão 10).'],
                        ],
                    ],
                ],
            ],

            'add_lead_note' => [
                'roles' => '*',
                'def' => [
                    'name' => 'add_lead_note',
                    'description' => 'Regista uma nota no histórico de uma lead, opcionalmente marcando-a como contactada (actualiza a data do último contacto). Só funciona em leads do utilizador ou da sua estrutura — uma lead que ainda esteja no Centro de Leads por apanhar não pode ser anotada. ESCRITA: chame primeiro com dry_run=true; só após confirmação do utilizador chame com dry_run=false.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['lead_id', 'note', 'dry_run'],
                        'properties' => [
                            'lead_id' => ['type' => 'integer', 'description' => 'ID da lead.'],
                            'note' => ['type' => 'string', 'description' => 'Texto da nota (máx. 5000 caracteres).'],
                            'contacted' => ['type' => 'boolean', 'description' => 'true se a nota corresponde a um contacto efectuado.'],
                            'dry_run' => ['type' => 'boolean', 'description' => 'true = pré-visualizar (obrigatório na 1ª chamada); false = gravar.'],
                        ],
                    ],
                ],
            ],
            'mark_notification_read' => [
                'roles' => '*',
                'def' => [
                    'name' => 'mark_notification_read',
                    'description' => 'Marca uma notificação do próprio utilizador como lida, ou todas de uma vez com all=true. ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['dry_run'],
                        'properties' => [
                            'notification_id' => ['type' => 'string', 'description' => 'ID (UUID) da notificação, obtido com list_notifications.'],
                            'all' => ['type' => 'boolean', 'description' => 'true para marcar todas as não lidas.'],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],

            'add_process_note' => [
                'roles' => self::PROCESS_VIEW_ROLES,
                'def' => [
                    'name' => 'add_process_note',
                    'description' => 'Adiciona uma nota a um processo de crédito. ESCRITA: chame primeiro com dry_run=true para pré-visualizar; só após confirmação do utilizador chame com dry_run=false.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id', 'note', 'dry_run'],
                        'properties' => [
                            'process_id' => ['type' => 'integer', 'description' => 'ID do processo.'],
                            'note' => ['type' => 'string', 'description' => 'Texto da nota.'],
                            'dry_run' => ['type' => 'boolean', 'description' => 'true = pré-visualizar (obrigatório na 1ª chamada); false = gravar.'],
                        ],
                    ],
                ],
            ],
            'update_process_priority' => [
                'roles' => self::PROCESS_EDIT_ROLES,
                'def' => [
                    'name' => 'update_process_priority',
                    'description' => 'Altera a prioridade de um processo de crédito. ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id', 'priority', 'dry_run'],
                        'properties' => [
                            'process_id' => ['type' => 'integer', 'description' => 'ID do processo.'],
                            'priority' => ['type' => 'string', 'enum' => ['alta', 'media', 'baixa']],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'update_process_stage' => [
                'roles' => self::PROCESS_EDIT_ROLES,
                'def' => [
                    'name' => 'update_process_stage',
                    'description' => 'Avança/altera a etapa (stage) de um processo de crédito. As mesmas regras da aplicação aplicam-se (RGPD, etapas finais, etc.). ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id', 'stage', 'dry_run'],
                        'properties' => [
                            'process_id' => ['type' => 'integer', 'description' => 'ID do processo.'],
                            'stage' => ['type' => 'string', 'description' => 'Etapa de destino (ex.: "Documentos em validação", "Cancelado").'],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'assign_process' => [
                'roles' => self::PROCESS_EDIT_ROLES,
                'def' => [
                    'name' => 'assign_process',
                    'description' => 'Reatribui um processo de crédito a outro utilizador. ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['process_id', 'assigned_id', 'dry_run'],
                        'properties' => [
                            'process_id' => ['type' => 'integer', 'description' => 'ID do processo.'],
                            'assigned_id' => ['type' => 'integer', 'description' => 'ID do utilizador a quem atribuir.'],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'cancel_policy' => [
                'roles' => self::POLICY_ADMIN_ROLES,
                'def' => [
                    'name' => 'cancel_policy',
                    'description' => 'Cancela uma apólice. ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['policy_id', 'dry_run'],
                        'properties' => [
                            'policy_id' => ['type' => 'integer', 'description' => 'ID da apólice.'],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'reactivate_policy' => [
                'roles' => self::POLICY_ADMIN_ROLES,
                'def' => [
                    'name' => 'reactivate_policy',
                    'description' => 'Reativa uma apólice previamente cancelada. ESCRITA: dry_run=true primeiro, depois dry_run=false após confirmação.',
                    'parameters' => [
                        'type' => 'object',
                        'required' => ['policy_id', 'dry_run'],
                        'properties' => [
                            'policy_id' => ['type' => 'integer', 'description' => 'ID da apólice.'],
                            'dry_run' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
