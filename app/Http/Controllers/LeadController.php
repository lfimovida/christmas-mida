<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;

class LeadController extends Controller
{
    /**
     * Roles that see every lead in the company, regardless of ownership.
     * Mirrors DashboardController::leadsScopeIds so the two stay consistent.
     */
    private const COMPANY_WIDE_ROLES = [
        'CEO',
        'AdministrativeCoordinator',
        'Coordinator',
        'NationalCoordinator',
        'OperationsDirector',
        'FinancialDirector',
        'MarketingDirector',
        'CreditManager',
    ];

    /**
     * The user ids whose leads the viewer may see. Null means "no scoping"
     * (company-wide). A consultant sees only leads they own or are assigned;
     * a manager sees their whole structure plus themselves.
     */
    private function scopeIds(User $user, string $role): ?array
    {
        if (in_array($role, self::COMPANY_WIDE_ROLES, true)) {
            return null;
        }

        if ($role === 'Consultant' || $role === 'Trainee' || $role === 'RealEstateAgent') {
            return [$user->id];
        }

        return $user->getAllSubordinates()
            ->pluck('id')
            ->push($user->id)
            ->unique()
            ->values()
            ->all();
    }

    /** Apply the visibility scope to a Lead query. */
    private function applyScope($query, ?array $scopeIds)
    {
        if ($scopeIds === null) {
            return $query;
        }

        return $query->where(function ($q) use ($scopeIds) {
            $q->whereIn('owner_id', $scopeIds)
                ->orWhereIn('assigned_consultant_id', $scopeIds);
        });
    }

    /** Users the viewer may assign leads to (self + structure). */
    private function assignableUsers(User $user, ?array $scopeIds)
    {
        if ($scopeIds === null) {
            return User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager', 'RealEstateAgent'])
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        return User::whereIn('id', $scopeIds)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function currentRole(User $user): string
    {
        return $user->getRoleNames()->first() ?? '';
    }

    /** Load a lead and 403 if it is outside the viewer's scope. */
    private function findScopedLead(int $id, User $user, string $role): Lead
    {
        $lead = Lead::findOrFail($id);
        $scopeIds = $this->scopeIds($user, $role);

        if ($scopeIds !== null
            && ! in_array($lead->owner_id, $scopeIds, true)
            && ! in_array($lead->assigned_consultant_id, $scopeIds, true)) {
            abort(403, 'Esta lead não pertence à sua estrutura.');
        }

        return $lead;
    }

    // Index: Kanban board + list ------------------------------------------

    public function index(Request $request)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $scopeIds = $this->scopeIds($user, $role);

        $filters = [
            'interest' => $request->get('interest'),
            'source' => $request->get('source'),
            'search' => $request->get('search'),
            'view' => in_array($request->get('view'), ['board', 'list'], true) ? $request->get('view') : 'board',
        ];

        $query = Lead::query()
            ->with(['assignedConsultant:id,name', 'owner:id,name'])
            ->latest('updated_at');

        $query = $this->applyScope($query, $scopeIds);

        if ($filters['interest']) {
            $query->where('interest', $filters['interest']);
        }
        if ($filters['source']) {
            $query->where('source', $filters['source']);
        }
        if ($filters['search']) {
            $term = trim($filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%")
                    ->orWhere('phone_normalized', 'like', '%' . Lead::normalisePhone($term) . '%');
            });
        }

        $leads = $query->get()->map(fn (Lead $lead) => $this->transform($lead));

        // Group into pipeline columns for the board.
        $columns = collect(Lead::STATUSES)->map(fn ($status) => [
            'status' => $status,
            'label' => Lead::statusLabel($status),
            'leads' => $leads->where('status', $status)->values(),
        ])->values();

        return Inertia::render('Leads/Index', [
            'columns' => $columns,
            'leads' => $leads->values(),
            'statuses' => $this->statusOptions(),
            'sources' => $this->sourceOptions(),
            'interests' => $this->interestOptions(),
            'assignableUsers' => $this->assignableUsers($user, $scopeIds),
            'filters' => $filters,
            'can' => [
                'seeAll' => $scopeIds === null,
                'assign' => true,
            ],
        ]);
    }

    // Show: detail + timeline ---------------------------------------------

    public function show($id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        $lead->load([
            'assignedConsultant:id,name',
            'owner:id,name',
            'createdBy:id,name',
            'activities.author:id,name',
            'proposal:id,number',
        ]);

        $scopeIds = $this->scopeIds($user, $role);

        return Inertia::render('Leads/Show', [
            'lead' => array_merge($this->transform($lead), [
                'created_by' => $lead->createdBy?->only(['id', 'name']),
                'proposal' => $lead->proposal ? $lead->proposal->only(['id', 'number']) : null,
                'timeline' => $lead->activities->map(fn ($a) => [
                    'id' => $a->id,
                    'event' => $a->event,
                    'note' => $a->note,
                    'meta' => $a->meta,
                    'author' => $a->author?->name,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->values(),
            ]),
            'statuses' => $this->statusOptions(),
            'sources' => $this->sourceOptions(),
            'interests' => $this->interestOptions(),
            'assignableUsers' => $this->assignableUsers($user, $scopeIds),
        ]);
    }

    // Store: manual creation ----------------------------------------------

    public function store(Request $request)
    {
        $user = Auth::user();

        $request->merge(['email' => $request->email ? Str::lower($request->email) : null]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:32',
            'source' => 'required|in:' . implode(',', Lead::SOURCES),
            'interest' => 'required|in:' . implode(',', Lead::INTERESTS),
            'status' => 'nullable|in:' . implode(',', Lead::STATUSES),
            'assigned_consultant_id' => 'nullable|exists:users,id',
            'notes' => 'nullable|string',
        ], [], [
            'name' => 'nome',
            'email' => 'email',
            'phone' => 'telefone',
        ]);

        if (empty($validated['email']) && empty($validated['phone'])) {
            return back()->withErrors(['phone' => 'Indique pelo menos um contacto (telefone ou email).']);
        }

        $lead = new Lead($validated);
        $lead->status = $validated['status'] ?? 'novo';
        $lead->owner_id = $user->id;
        $lead->created_by_id = $user->id;
        // A consultant creating their own lead is implicitly assigned to it.
        if (empty($lead->assigned_consultant_id) && $this->currentRole($user) === 'Consultant') {
            $lead->assigned_consultant_id = $user->id;
        }
        $lead->save();

        $lead->logActivity('created', $user->id, 'Lead criada manualmente.');
        if ($lead->assigned_consultant_id) {
            $lead->logActivity('assigned', $user->id, null, [
                'to_id' => $lead->assigned_consultant_id,
                'to' => $lead->assignedConsultant?->name,
            ]);
        }

        return redirect()->route('leads.show', $lead->id)->with('success', 'Lead criada com sucesso.');
    }

    // Update: edit fields + move stage ------------------------------------

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        $request->merge(['email' => $request->email ? Str::lower($request->email) : null]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:32',
            'source' => 'required|in:' . implode(',', Lead::SOURCES),
            'interest' => 'required|in:' . implode(',', Lead::INTERESTS),
            'status' => 'required|in:' . implode(',', Lead::STATUSES),
            'notes' => 'nullable|string',
        ]);

        $previousStatus = $lead->status;
        $lead->fill($validated);

        // Reaching "contactado" (or beyond from novo) stamps the contact time.
        if ($previousStatus === 'novo' && $validated['status'] !== 'novo' && ! $lead->last_contacted_at) {
            $lead->last_contacted_at = now();
        }

        $lead->save();

        if ($previousStatus !== $lead->status) {
            $lead->logActivity('status_changed', $user->id, null, [
                'from' => $previousStatus,
                'to' => $lead->status,
                'from_label' => Lead::statusLabel($previousStatus),
                'to_label' => Lead::statusLabel($lead->status),
            ]);
        }

        return back()->with('success', 'Lead atualizada.');
    }

    /**
     * Move a lead to a new pipeline stage. Dedicated endpoint for the Kanban
     * drag/select so the board can PATCH just the status without re-sending the
     * whole record.
     */
    public function move(Request $request, $id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', Lead::STATUSES),
        ]);

        $previousStatus = $lead->status;
        if ($previousStatus === $validated['status']) {
            return back();
        }

        $lead->status = $validated['status'];
        if ($previousStatus === 'novo' && ! $lead->last_contacted_at) {
            $lead->last_contacted_at = now();
        }
        $lead->save();

        $lead->logActivity('status_changed', $user->id, null, [
            'from' => $previousStatus,
            'to' => $lead->status,
            'from_label' => Lead::statusLabel($previousStatus),
            'to_label' => Lead::statusLabel($lead->status),
        ]);

        return back()->with('success', 'Lead movida para ' . Lead::statusLabel($lead->status) . '.');
    }

    // Assign ---------------------------------------------------------------

    public function assign(Request $request, $id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        $validated = $request->validate([
            'assigned_consultant_id' => 'nullable|exists:users,id',
        ]);

        $previous = $lead->assigned_consultant_id;
        $lead->assigned_consultant_id = $validated['assigned_consultant_id'] ?: null;
        $lead->save();

        if ($previous !== $lead->assigned_consultant_id) {
            $lead->load('assignedConsultant:id,name');
            $lead->logActivity('assigned', $user->id, null, [
                'from_id' => $previous,
                'to_id' => $lead->assigned_consultant_id,
                'to' => $lead->assignedConsultant?->name,
            ]);
        }

        return back()->with('success', 'Atribuição atualizada.');
    }

    // Add a free-text note to the timeline --------------------------------

    public function addNote(Request $request, $id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
            'contacted' => 'nullable|boolean',
        ]);

        $lead->logActivity(
            $request->boolean('contacted') ? 'contacted' : 'note',
            $user->id,
            $validated['note']
        );

        if ($request->boolean('contacted')) {
            $lead->last_contacted_at = now();
            $lead->save();
        }

        return back()->with('success', 'Nota adicionada.');
    }

    /**
     * "Converter em proposta" — Phase 1 STUB.
     *
     * Moves the lead to the "proposta" stage, records a converted activity, and
     * stashes a prefill payload in the session that the simulation/proposal flow
     * can later read. It does NOT yet create the Proposal record end to end —
     * that wiring (mapping interest → business sector, creating the Person and
     * the proposal draft) is deferred to Phase 2. For now it hands the user off
     * to the simulator with the lead's contact data pre-filled via flash.
     */
    public function convertToProposal(Request $request, $id)
    {
        $user = Auth::user();
        $role = $this->currentRole($user);
        $lead = $this->findScopedLead((int) $id, $user, $role);

        if ($lead->status !== 'proposta' && $lead->status !== 'ganho') {
            $previous = $lead->status;
            $lead->status = 'proposta';
            $lead->save();
            $lead->logActivity('status_changed', $user->id, null, [
                'from' => $previous,
                'to' => 'proposta',
                'from_label' => Lead::statusLabel($previous),
                'to_label' => Lead::statusLabel('proposta'),
            ]);
        }

        $lead->logActivity('converted', $user->id, 'Iniciada conversão em proposta.');

        // Prefill payload for the simulator/proposal flow (Phase 2 consumes it).
        session()->flash('lead_prefill', [
            'lead_id' => $lead->id,
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'interest' => $lead->interest,
        ]);

        return redirect()->route('simulate')
            ->with('success', 'Lead pronta para conversão. Complete a simulação para gerar a proposta.');
    }

    // Transform / option helpers ------------------------------------------

    private function transform(Lead $lead): array
    {
        return [
            'id' => $lead->id,
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'source' => $lead->source,
            'source_label' => $this->sourceLabel($lead->source),
            'interest' => $lead->interest,
            'interest_label' => $this->interestLabel($lead->interest),
            'status' => $lead->status,
            'status_label' => Lead::statusLabel($lead->status),
            'notes' => $lead->notes,
            'assigned_consultant_id' => $lead->assigned_consultant_id,
            'assigned_consultant' => $lead->assignedConsultant?->only(['id', 'name']),
            'owner' => $lead->owner?->only(['id', 'name']),
            'last_contacted_at' => $lead->last_contacted_at?->toIso8601String(),
            'created_at' => $lead->created_at?->toIso8601String(),
            'updated_at' => $lead->updated_at?->toIso8601String(),
        ];
    }

    private function statusOptions(): array
    {
        return array_map(fn ($s) => ['id' => $s, 'name' => Lead::statusLabel($s)], Lead::STATUSES);
    }

    private function sourceOptions(): array
    {
        return array_map(fn ($s) => ['id' => $s, 'name' => $this->sourceLabel($s)], Lead::SOURCES);
    }

    private function interestOptions(): array
    {
        return array_map(fn ($s) => ['id' => $s, 'name' => $this->interestLabel($s)], Lead::INTERESTS);
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            'site_simulador' => 'Site / Simulador',
            'imobiliario' => 'Imobiliário',
            'manual' => 'Manual',
            'indicacao' => 'Indicação',
            default => Str::ucfirst($source),
        };
    }

    private function interestLabel(string $interest): string
    {
        return match ($interest) {
            'seguro' => 'Seguro',
            'financiamento' => 'Financiamento',
            'imobiliario' => 'Imobiliário',
            default => Str::ucfirst($interest),
        };
    }
}
