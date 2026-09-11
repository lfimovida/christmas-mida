<?php

namespace App\Services\Mida;

use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProcessManagementController;
use App\Models\Policy;
use App\Models\ProcessNote;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\MidaKnowledgeService;
use App\Services\Mida\MidaManualService;
use Illuminate\Http\Request;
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
     * Ferramentas que leem ou escrevem UM processo => o argumento com o id.
     *
     * A resposta da Mida repete o que estas ferramentas devolvem (as notas do
     * processo são texto sobre o cliente), por isso o MidaChatService liga o
     * turno ao processo em `mida_message_proposals` e a retirada de
     * consentimento sabe que mensagens expurgar (LF-100199). `list_processes`
     * fica de fora: devolve número, etapa e nomes da equipa, nada do cliente.
     */
    public const PROCESS_ARGUMENT = [
        'get_process' => 'id',
        'add_process_note' => 'process_id',
        'update_process_priority' => 'process_id',
        'update_process_stage' => 'process_id',
        'assign_process' => 'process_id',
    ];

    private const WRITE_TOOLS = [
        'add_process_note', 'update_process_priority', 'update_process_stage',
        'assign_process', 'cancel_policy', 'reactivate_policy',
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

    // ---------------------------------------------------------------- WRITE --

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
