<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Lead;
use App\Models\LeadCreditSimulation;
use App\Models\LeadDeletion;
use App\Models\LeadPerson;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\MockModeService;
use App\Services\ProcessAssignmentService;
use App\Support\CsvValue;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\NoStore;

class LeadController extends Controller
{
    /**
     * Quem pode **distribuir** leads do Centro de Leads por outros consultores.
     *
     * Era `COMPANY_WIDE_ROLES` e o docblock dizia «vê todas as leads da
     * empresa». Desde a LF-100243 **não é isso que faz**: a visibilidade mudou-se
     * para `Lead::COMPANY_WIDE_ROLES`, porque havia dois ecrãs a responder à
     * mesma pergunta de maneira diferente, e o que aqui ficou só alimenta
     * `canDistribute()`. Uma constante cujo docblock descreve um trabalho que já
     * não tem é exactamente como a segunda resposta volta a nascer.
     *
     * **A lista coincide hoje com a da visibilidade, e mesmo assim não se
     * funde**: «ver todas as leads» e «poder atribuí-las a outra pessoa» são
     * duas decisões, e fundi-las faria uma alteração à visibilidade mudar em
     * silêncio quem distribui.
     */
    public const DISTRIBUTOR_ROLES = [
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
     * Roles a lead may be assigned to — the commercial/registrable staff, minus
     * the "Inactive" role (an archived collaborator is never a valid owner). Kept
     * in sync with StaffController::REGISTRABLE_ROLE_NAMES so the "Atribuir a"
     * dropdown lists exactly the people who can actually work a lead, not the
     * full user table (which also holds clients and companies).
     */
    private const ASSIGNABLE_STAFF_ROLES = [
        'JuniorDistrictDirector',
        'TeamDirector',
        'Consultant',
        'Coordinator',
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'FinancialDirector',
        'AdministrativeCoordinator',
        'MarketingDirector',
        'AcademyDirector',
        'CreditManager',
        'CreditTeamManager',
        'NorthCoordinator',
        'SouthCoordinator',
        'Trainer',
        // LF-100640 — o Formando saiu: não recebe leads reais.
        'RealEstateManager',
        'RealEstateAgent',
    ];

    /** XD "Origem da Lead" sub-nav buckets (Todas + the origins). */
    private const ORIGINS = ['todas', 'centro_lf', 'microsite'];

    /**
     * LF-100481 — origens que só a exportação CSV aceita. `simulador` deixou de
     * ser separador da listagem (24/09, «update leads»: intencional), mas a
     * exportação do LF-1131 com as colunas da simulação não podia perder-se.
     * Lista própria, para não trazer o separador de volta via ORIGINS.
     */
    private const EXPORT_ONLY_ORIGINS = ['simulador'];

    /**
     * LF-1137 — quem exporta a base de contactos em CSV e quem apaga uma lead
     * (direito ao esquecimento, RGPD). É a decisão do Francisco de 29/08 para
     * as leads do simulador (LF-1131): CEO + Super Gestor(a) de Crédito
     * (CreditManager). LF-100491 (André, 06/10): o SuperAdmin saiu — é a conta
     * técnica, não um papel comercial, e nem vê as leads dos consultores (não
     * está em Lead::COMPANY_WIDE_ROLES, que não se toca). Ver uma lead é uma
     * coisa; levar a lista inteira num ficheiro, ou apagar irreversivelmente,
     * é outra. A decisão sobre GC / Diretor de Marketing continua em aberto na
     * LF-1131.
     */
    public const LEAD_ADMIN_ROLES = ['CEO', 'CreditManager'];

    /**
     * The user ids whose leads the viewer may see. Null means "no scoping"
     * (company-wide). A consultant sees only leads they own or are assigned;
     * a manager sees their whole structure plus themselves.
     */
    private function scopeIds(User $user): ?array
    {
        // A regra vive no modelo desde a LF-100243 (Lead::visibleScopeIds):
        // o cartão de campanhas do processo de imobiliário faz a MESMA
        // pergunta, e duas cópias desta lista acabariam a discordar sobre o
        // que um papel pode ver. LF-100503: o `$role` (o primeiro papel) saiu
        // da assinatura — o âmbito decide-se pela união dos papéis, no modelo.
        return Lead::visibleScopeIds($user);
    }

    /**
     * Apply the visibility scope to a Lead query. Besides the viewer's own /
     * structure leads, everyone also sees leads sitting in the central pool
     * (unassigned pool/resgatada) — that is the Centro de Leads da L&F everyone
     * can pick from — AND any lead that belongs to nobody at all.
     *
     * That last clause is the guarantee (Ricardo, 26/08): **a lead nobody owns
     * is visible to every user**. Leads captured from the public site arrive
     * with no owner and no assignee, so without it they were visible only to
     * the company-wide roles and never reached the people who work them. It
     * also means no lead can ever fall out of every board — releasing an
     * assignment leaves the lead visible instead of stranding it.
     *
     * Credit-simulator leads (LF-1137) follow this same rule as any other
     * origin since LF-100251 — no per-origin carve-out.
     */
    private function applyScope($query, ?array $scopeIds)
    {
        // LF-100640 — em modo de treino nenhuma lead real (substitui, para o
        // Formando, a regra de leitura do LF-100251).
        if (MockModeService::isMockModeEnabled()) {
            return $query->whereRaw('1 = 0');
        }

        // Mesma razão do scopeIds(): o filtro é o do modelo (LF-100243).
        return $query->visibleToScopeIds($scopeIds);
    }

    /**
     * Ownership-only scope for the analytics/KPI view: owned OR assigned, with
     * NO pool availability. This is exactly DashboardController::leads()'s scope,
     * so the /leads/relatorio KPIs and the dashboard Leads tab count the same
     * totals for a scoped user — unclaimed pool leads (which belong to nobody)
     * must not inflate a consultant's personal totals or conversion rate.
     */
    private function applyOwnedScope($query, ?array $scopeIds)
    {
        if (MockModeService::isMockModeEnabled()) {
            return $query->whereRaw('1 = 0'); // LF-100640
        }

        if ($scopeIds === null) {
            return $query;
        }

        return $query->where(function ($q) use ($scopeIds) {
            $q->whereIn('owner_id', $scopeIds)
                ->orWhereIn('assigned_consultant_id', $scopeIds);
        });
    }

    /**
     * Users the viewer may assign leads to: assignable STAFF only (Consultant +
     * manager roles, active — i.e. not the "Inactive" role), scoped to the
     * viewer's structure. Company-wide roles see all active staff; everyone else
     * sees the active staff inside their own scope (self + subordinates).
     */
    private function assignableUsers(User $user, ?array $scopeIds)
    {
        $query = User::role(self::ASSIGNABLE_STAFF_ROLES)->orderBy('name');

        if ($scopeIds !== null) {
            $query->whereIn('id', $scopeIds);
        }

        return $query->get(['id', 'name']);
    }

    /** The set of user ids the viewer may legitimately assign a lead to. */
    private function assignableUserIds(User $user, ?array $scopeIds): array
    {
        return $this->assignableUsers($user, $scopeIds)->pluck('id')->all();
    }

    /**
     * Guard an incoming assignee id: it must be one the viewer may actually
     * assign to. Returns a validated int or null. Aborts 422 on a bad id so a
     * consultant cannot hand a lead to someone outside their structure.
     */
    private function validateAssignee($value, User $user, ?array $scopeIds): ?int
    {
        if (empty($value)) {
            return null;
        }

        $id = (int) $value;
        if (! in_array($id, $this->assignableUserIds($user, $scopeIds), true)) {
            abort(422, 'Só pode atribuir a lead a um colaborador da sua estrutura.');
        }

        return $id;
    }

    /**
     * Log a status change with a human-readable description (finding: timeline
     * entries were empty). Note reads e.g. "Estado: Novo → Contactado".
     */
    private function logStatusChange(Lead $lead, User $user, string $from, string $to): void
    {
        $lead->logActivity('status_changed', $user->id, sprintf(
            'Estado: %s → %s',
            Lead::statusLabel($from),
            Lead::statusLabel($to)
        ), [
            'from' => $from,
            'to' => $to,
            'from_label' => Lead::statusLabel($from),
            'to_label' => Lead::statusLabel($to),
        ]);
    }

    /**
     * LF-100640 — o Formando está sempre em modo de treino e só chega a dados
     * fictícios (André, 05/11). As leads são todas reais e não há leads de
     * treino: nenhuma escrita no Centro de Leads (criar, apanhar, atribuir,
     * editar, converter…) passa. A leitura fecha em applyScope()/canViewLead().
     */
    private function refuseInMockMode(): void
    {
        if (MockModeService::isMockModeEnabled()) {
            abort(403, 'Em modo de treino não pode trabalhar leads reais.');
        }
    }

    /** Load a lead and 403 if it is outside the viewer's scope. */
    private function findScopedLead(int $id, User $user): Lead
    {
        // LF-100640 — para o Formando uma lead real não existe.
        abort_if(MockModeService::isMockModeEnabled(), 404);
        $lead = Lead::findOrFail($id);

        if (! $this->canViewLead($lead, $user, $this->scopeIds($user))) {
            abort(403, 'Esta lead não pertence à sua estrutura.');
        }

        return $lead;
    }

    /**
     * Pode este utilizador abrir esta lead? A regra de findScopedLead() —
     * a mesma do applyScope() — num predicado, para a usar também na lista
     * «Outras leads desta pessoa» do detalhe (LF-1137): só se liga o que a
     * pessoa a ver pode abrir.
     */
    private function canViewLead(Lead $lead, User $user, ?array $scopeIds): bool
    {
        if (MockModeService::isMockModeEnabled()) {
            return false; // LF-100640
        }

        if ($scopeIds === null
            || in_array($lead->owner_id, $scopeIds, true)
            || in_array($lead->assigned_consultant_id, $scopeIds, true)) {
            return true;
        }

        return $lead->isAvailableInPool() || $lead->isUnowned();
    }

    /**
     * Load a lead for a MUTATION and 403 unless the viewer actually owns it
     * (owner or assigned consultant, or a company-wide role). Unlike
     * findScopedLead(), pool availability does NOT grant access here: a lead
     * sitting unclaimed in the pool may be viewed and claimed, but not edited,
     * moved, flagged, annotated or converted until it is actually taken —
     * otherwise a consultant could drag someone else's pool lead to "ganho" or
     * convert it into their own process without ever claiming it.
     */
    /**
     * LF-100312 — se o utilizador pode trabalhar esta lead AGORA (a mesma
     * regra do findOwnedLead). A emissão de seguros chama-o antes de ligar a
     * lead à proposta: a conversão pode ter sido feita antes de a lead mudar
     * de mãos.
     */
    public function userMayWorkLead(Lead $lead, User $user): bool
    {
        try {
            $this->findOwnedLead($lead->id, $user);

            return true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return false;
        }
    }

    private function findOwnedLead(int $id, User $user): Lead
    {
        abort_if(MockModeService::isMockModeEnabled(), 404); // LF-100640
        $lead = Lead::findOrFail($id);
        $scopeIds = $this->scopeIds($user);

        if ($scopeIds !== null
            && ! in_array($lead->owner_id, $scopeIds, true)
            && ! in_array($lead->assigned_consultant_id, $scopeIds, true)) {
            abort(403, 'Esta lead não pertence à sua estrutura.');
        }

        return $lead;
    }

    /**
     * The `?campanha=` filter, resolved only for someone who sees the campaign's
     * process (LF-100243). Shared by index() and export() so the CSV exports
     * exactly the list the campaign banner is showing.
     */
    private function visibleCampaignFilter(Request $request, User $user): ?\App\Models\RealEstateCampaign
    {
        $campaignId = ctype_digit((string) $request->get('campanha')) ? (int) $request->get('campanha') : null;

        return $campaignId
            ? \App\Models\RealEstateCampaign::whereKey($campaignId)
                ->whereHas('process', fn ($p) => $p->visibleTo($user))
                ->first()
            : null;
    }

    /**
     * Whether this user may distribute pool leads to other consultants.
     * Decide pela UNIÃO dos papéis (o `assignRole` acumula), não pelo primeiro.
     */
    private function canDistribute(User $user): bool
    {
        return self::distributes($user);
    }

    /**
     * LF-1710 — a mesma regra, acessível ao motor «Precisa de ti»: quem
     * distribui recebe «leads sem dono há mais de 24 h» em vez de «lead nova
     * no centro». Uma só lista (DISTRIBUTOR_ROLES) para as duas pontas.
     */
    public static function distributes(User $user): bool
    {
        return $user->hasAnyRole(self::DISTRIBUTOR_ROLES);
    }

    /** LF-1137 — exportar a base de contactos / apagar leads (ver LEAD_ADMIN_ROLES). */
    private function canManageLeads(User $user): bool
    {
        return $user->hasAnyRole(self::LEAD_ADMIN_ROLES);
    }

    /** Constrain a lead query to one XD origin bucket. */
    private function applyOrigin($query, string $origin)
    {
        return match ($origin) {
            'pessoais' => $query->where('source', 'pessoal')->whereNull('resgatada_at'),
            // LF-100481 — inclui as resgatadas que estão no centro (selo «Resgatada»).
            'centro_lf' => $query->inLeadCentreTab(),
            'microsite' => $query->where('source', 'microsite')->whereNull('resgatada_at'),
            'simulador' => $query->where('source', Lead::SOURCE_CREDIT_SIMULATOR)->whereNull('resgatada_at'),
            'resgatadas' => $query->whereNotNull('resgatada_at'),
            default => $query,
        };
    }

    /** Scope-aware count of leads per origin bucket for the sub-nav badges. */
    private function originCounts(?array $scopeIds, array $origins, ?int $campaignId = null): array
    {
        $counts = [];

        foreach ($origins as $origin) {
            $q = $this->applyScope(Lead::query(), $scopeIds);
            if ($campaignId) {
                $q->where('real_estate_campaign_id', $campaignId);
            }
            $this->applyOrigin($q, $origin);
            $counts[$origin] = (int) $q->count();
        }

        return $counts;
    }

    private function originLabel(string $origin): string
    {
        return match ($origin) {
            'todas' => 'Todas as Leads',
            'pessoais' => 'Leads Pessoais',
            'centro_lf' => 'Centro de Leads da L&F',
            'microsite' => 'Leads da Microsite',
            'simulador' => 'Simulador de Crédito',
            'resgatadas' => 'Leads Resgatadas',
            default => Str::ucfirst($origin),
        };
    }

    private function originOptions(array $counts, array $origins): array
    {
        return array_map(fn ($o) => [
            'id' => $o,
            'name' => $this->originLabel($o),
            'count' => $counts[$o] ?? 0,
        ], $origins);
    }

    // Index: Kanban board + list ------------------------------------------

    public function index(Request $request)
    {
        $user = Auth::user();
        $scopeIds = $this->scopeIds($user);
        $origins = self::ORIGINS;

        $origin = in_array($request->get('origin'), $origins, true) ? $request->get('origin') : 'todas';

        // LF-100243 — «Analisar leads» de uma campanha de imobiliário abre o
        // Centro de Leads já filtrado por essa campanha. O filtro é um id, não
        // uma pesquisa por texto: o nome da campanha pode mudar.
        //
        // A campanha só é resolvida para quem VÊ o processo dela. Sem isso,
        // qualquer utilizador do Centro de Leads lia o **nome** de qualquer
        // campanha a adivinhar ids — e o nome de uma campanha diz de que
        // imóvel e de que proprietário se trata. As leads em si nunca
        // estiveram expostas (o escopo abaixo trata disso); o nome estava.
        $campaign = $this->visibleCampaignFilter($request, $user);

        $filters = [
            'interest' => $request->get('interest'),
            'source' => $request->get('source'),
            'origin' => $origin,
            'search' => $request->get('search'),
            'view' => in_array($request->get('view'), ['board', 'list'], true) ? $request->get('view') : 'board',
            // Null quando a campanha não existe (apagada, id inventado): o ecrã
            // mostra todas as leads e não uma lista vazia com o nome de uma
            // campanha que já não existe.
            'campaign_id' => $campaign?->id,
            'campaign_name' => $campaign?->name,
            // LF-1402 — filtro pelo estado de marketing (Lead::marketingState).
            'marketing' => in_array($request->get('marketing'), Lead::MARKETING_STATES, true) ? $request->get('marketing') : null,
        ];

        // Contadores por origem do sub-nav «ORIGEM DA LEAD» — com escopo E
        // com o filtro de campanha. Sem o segundo, a faixa dizia «(1)» e as
        // abas logo por baixo diziam «Todas as Leads 2»: dois números sobre a
        // mesma lista, um deles a contar o que a lista não mostra.
        $originCounts = $this->originCounts($scopeIds, $origins, $campaign?->id);

        $query = Lead::query()
            ->with(['assignedConsultant:id,name', 'owner:id,name', 'creditSimulation'])
            ->latest('updated_at');

        $query = $this->applyScope($query, $scopeIds);
        $this->applyOrigin($query, $origin);

        if ($filters['interest']) {
            $query->where('interest', $filters['interest']);
        }
        if ($filters['source']) {
            $query->where('source', $filters['source']);
        }
        if ($filters['campaign_id']) {
            $query->where('real_estate_campaign_id', $filters['campaign_id']);
        }
        if ($filters['search']) {
            $term = trim($filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%");
                // A non-numeric term normalises to null, and LIKE '%%' would
                // match every lead with a phone (#286 validation 17/09, A6).
                if ($phoneKey = Lead::normalisePhone($term)) {
                    $q->orWhere('phone_normalized', 'like', '%' . $phoneKey . '%');
                }
            });
        }

        // LF-1402 — o estado de marketing de cada lead (coluna e filtro), com
        // as linhas do registo lidas de uma vez em vez de uma por lead.
        // A regra (registo inteiro por email, ou só as linhas da própria lead)
        // vive no LeadConsentController, com o separador.
        $leads = $query->get();
        $states = LeadConsentController::marketingStates($user, $leads);
        $leads = $leads->map(function (Lead $lead) use ($states) {
            $state = $states[$lead->id];

            return $this->transform($lead) + ['marketing_state' => $state, 'marketing_state_label' => Lead::marketingStateLabel($state)];
        })->when($filters['marketing'], fn ($rows, $state) => $rows->where('marketing_state', $state));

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
            'origins' => $this->originOptions($originCounts, $origins),
            'assignableUsers' => $this->assignableUsers($user, $scopeIds),
            'filters' => $filters,
            // O link do microsite do próprio utilizador, para ele o abrir/partilhar
            // a partir do Centro de Leads. null quando não tem microsite.
            'micrositeUrl' => $user->micrositeUrl(),
            // #286 validation 17/09 (A9) — the GDPR deletion log the old
            // simulator list showed; only for whoever may delete leads.
            'deletionLog' => $this->canManageLeads($user) ? $this->recentDeletions() : [],
            'pool' => [
                'max_active' => Lead::MAX_ACTIVE_POOL_LEADS,
                'active_count' => Lead::activePoolLeadCount($user->id),
                'at_max' => ! Lead::canHoldMorePoolLeads($user->id),
            ],
            'can' => [
                'seeAll' => $scopeIds === null,
                // LF-100640 — in training mode store() refuses, so the page
                // does not offer «+ Nova lead».
                'create' => ! MockModeService::isMockModeEnabled(),
                'assign' => true,
                'distribute' => $this->canDistribute($user),
                // LF-1137 — a exportação CSV das leads (a do LF-1131, agora por
                // origem) e o apagamento RGPD vivem aqui.
                'export' => $this->canManageLeads($user),
                'delete' => $this->canManageLeads($user),
                // LF-1402 — o separador «Consentimentos».
                'consents' => LeadConsentController::allows($user),
            ],
        ]);
    }

    // Show: detail + timeline ---------------------------------------------

    public function show($id)
    {
        $user = Auth::user();
        $lead = $this->findScopedLead((int) $id, $user);

        $lead->load([
            'assignedConsultant:id,name',
            'owner:id,name',
            'createdBy:id,name',
            'activities.author:id,name',
            'proposal:id,number',
            'creditSimulation',
            'person',
            'simulations:id,lead_id,user_id,is_public,assigned_id,simulation_type,premium_total,capital,wants_contact,created_at',
        ]);
        // LF-1806 — Simulation::viewableBy reads $simulation->lead; with two or
        // more simulations that is a lazy load (LazyLoadingViolationException
        // outside production, a query per row in it). It is this lead.
        $lead->simulations->each(fn ($s) => $s->setRelation('lead', $lead));

        $scopeIds = $this->scopeIds($user);
        $marketingState = $lead->isFromCreditSimulator()
            ? LeadConsentController::marketingStates($user, collect([$lead]))[$lead->id]
            : null;

        // LF-1137 (decisão do André, 05/09, tarde) — as OUTRAS leads da mesma
        // pessoa, da mais recente para a mais antiga. Só se liga o que quem
        // está a ver pode abrir (a regra de findScopedLead); o total conta
        // sempre, para se saber que há mais.
        $person = $lead->person;
        $otherLeads = $person
            ? $person->leads()
                ->where('id', '!=', $lead->id)
                ->with('assignedConsultant:id,name')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
            : collect();
        $visibleOtherLeads = $otherLeads
            ->filter(fn (Lead $other) => $this->canViewLead($other, $user, $scopeIds))
            ->values();
        $personLeads = $otherLeads->concat([$lead]);
        $visiblePersonLeads = $visibleOtherLeads->concat([$lead]);

        return Inertia::render('Leads/Show', [
            'person' => $person ? $this->transformPerson($person, $personLeads, $visiblePersonLeads) : null,
            'personLeads' => $visibleOtherLeads->map(fn (Lead $other) => [
                'id' => $other->id,
                'reference' => $other->reference(),
                'origin_label' => $this->originLabel($other->origin()),
                'source_label' => $other->displaySourceLabel(),
                'status' => $other->status,
                'status_label' => Lead::statusLabel($other->status),
                'is_closed' => $other->isClosed(),
                'assigned_consultant' => $other->assignedConsultant?->only(['id', 'name']),
                'created_at' => $other->created_at?->toIso8601String(),
                'closed_at' => $other->closedAt()?->toIso8601String(),
            ])->values(),
            'personLeadsTotal' => $otherLeads->count(),
            'lead' => array_merge($this->transform($lead), [
                'created_by' => $lead->createdBy?->only(['id', 'name']),
                'proposal' => $lead->proposal ? $lead->proposal->only(['id', 'number']) : null,
                // LF-1137 — o estado canónico de marketing (duplo opt-in,
                // retirada) só no detalhe. LF-1402: com a regra da lista — quem
                // não tem o registo inteiro lê só as linhas ligadas a esta
                // lead; por email, trocar o email da lead pelo de outra pessoa
                // mostrava o consentimento dessa pessoa.
                'marketing_state' => $marketingState,
                'marketing_state_label' => $marketingState !== null ? Lead::marketingStateLabel($marketingState) : null,
                // LF-100249 — the public insurance simulations behind this lead.
                'simulations' => $lead->simulations->map(fn ($s) => [
                    'id' => $s->id,
                    'simulation_type' => $s->simulation_type,
                    'premium_total' => $s->premium_total,
                    'capital' => $s->capital,
                    'wants_contact' => (bool) $s->wants_contact,
                    // Same gate as simulation.view (LF-100769): insurance access
                    // and Simulation::viewableBy.
                    'can_view' => (bool) $user->can_access_insurance && $s->viewableBy($user),
                    'created_at' => $s->created_at?->toIso8601String(),
                ])->values(),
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
            'outcomes' => $this->outcomeOptions(),
            'assignableUsers' => $this->assignableUsers($user, $scopeIds),
            'pool' => [
                'max_active' => Lead::MAX_ACTIVE_POOL_LEADS,
                'active_count' => Lead::activePoolLeadCount($user->id),
                'at_max' => ! Lead::canHoldMorePoolLeads($user->id),
            ],
            'can' => [
                'seeAll' => $scopeIds === null,
                'distribute' => $this->canDistribute($user),
                'delete' => $this->canManageLeads($user),
            ],
        ]);
    }

    // Store: manual creation ----------------------------------------------

    public function store(Request $request)
    {
        $user = Auth::user();
        $this->refuseInMockMode();

        $request->merge(['email' => $request->email ? Str::lower($request->email) : null]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:32',
            // Revisão #286 — a origem «Simulador de Crédito» não se escolhe à
            // mão (ver Lead::MANUAL_SOURCES).
            'source' => 'required|in:' . implode(',', Lead::MANUAL_SOURCES),
            'interest' => 'required|in:' . implode(',', Lead::INTERESTS),
            'status' => 'nullable|in:' . implode(',', Lead::STATUSES),
            'assigned_consultant_id' => 'nullable|exists:users,id',
            'priority_flag' => 'nullable|boolean',
            'rating' => 'nullable|integer|min:0|max:3',
            'notes' => 'nullable|string',
        ], [], [
            'name' => 'nome',
            'email' => 'email',
            'phone' => 'telefone',
        ]);

        if (empty($validated['email']) && empty($validated['phone'])) {
            return back()->withErrors(['phone' => 'Indique pelo menos um contacto (telefone ou email).']);
        }

        // The assignee must be a valid staff member inside the creator's scope.
        $scopeIds = $this->scopeIds($user);
        $validated['assigned_consultant_id'] = $this->validateAssignee(
            $validated['assigned_consultant_id'] ?? null,
            $user,
            $scopeIds
        );

        $lead = new Lead($validated);
        $lead->status = $validated['status'] ?? 'novo';
        $lead->owner_id = $user->id;
        $lead->created_by_id = $user->id;
        // A consultant creating their own lead is implicitly assigned to it.
        // LF-100503: por papel tido, não pelo primeiro; quem também distribui
        // não se auto-atribui — uma lead do centro que crie fica no centro,
        // para a distribuir.
        if (empty($lead->assigned_consultant_id)
            && $user->hasRole('Consultant')
            && ! $this->canDistribute($user)) {
            $lead->assigned_consultant_id = $user->id;
        }
        // A Centro de Leads da L&F lead with no owner drops into the pool for
        // distribution; a distributed one starts as "distributed".
        if ($lead->source === 'centro_lf') {
            $lead->pool_state = $lead->assigned_consultant_id ? 'distributed' : 'pool';
            if ($lead->assigned_consultant_id) {
                $lead->distributed_at = now();
            }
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
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

        // LF-100376: a lead de um processo «Recusado RGPD» foi expurgada pela
        // retirada (RgpdConsentWithdrawalService::anonymiseOriginatingLeads).
        // Editá-la voltava a escrever o nome, o email e o telefone da pessoa que
        // pediu para ser esquecida — e o dedupe da captura voltava a colar-lhe a
        // próxima lead. Mesma tranca do processo (canEditProposal). As notas
        // internas (addNote) continuam, como no processo (LF-100472).
        // Relida debaixo do bloqueio antes de gravar (abaixo).
        if (Lead::anyProcessRgpdLocked([$lead->proposal_id])) {
            abort(403, Lead::RGPD_REFUSED_EDIT_REFUSAL, ['X-Refusal-Reason' => '1']);
        }

        $request->merge(['email' => $request->email ? Str::lower($request->email) : null]);

        $validated = $request->validate([
            // Simulator leads may have no name (#286 validation 17/09, A5).
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:32',
            // Revisão #286 — a origem de uma lead do simulador é um facto, não
            // se edita (o formulário mostra-a como texto); nas outras leads só
            // se escolhe entre as origens manuais (ver Lead::MANUAL_SOURCES).
            'source' => $lead->isFromCreditSimulator()
                ? 'sometimes'
                : 'required|in:' . implode(',', Lead::MANUAL_SOURCES),
            'interest' => 'required|in:' . implode(',', Lead::INTERESTS),
            'status' => 'required|in:' . implode(',', Lead::STATUSES),
            'priority_flag' => 'nullable|boolean',
            'rating' => 'nullable|integer|min:0|max:3',
            'notes' => 'nullable|string',
        ]);

        if ($lead->isFromCreditSimulator()) {
            unset($validated['source']);
        }

        $previousStatus = $lead->status;
        $lead->fill($validated);

        // Reaching "contactado" (or beyond from novo) stamps the contact time.
        if ($previousStatus === 'novo' && $validated['status'] !== 'novo' && ! $lead->last_contacted_at) {
            $lead->last_contacted_at = now();
        }

        // A etapa relida debaixo do bloqueio da linha do processo, o mesmo que a
        // retirada toma: uma retirada a meio desta edição não a deixa gravar
        // por cima do expurgo.
        DB::transaction(function () use ($lead) {
            if (Lead::anyProcessRgpdLocked([$lead->proposal_id], lock: true)) {
                abort(403, Lead::RGPD_REFUSED_EDIT_REFUSAL, ['X-Refusal-Reason' => '1']);
            }
            $lead->save();
        });

        if ($previousStatus !== $lead->status) {
            $this->logStatusChange($lead, $user, $previousStatus, $lead->status);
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
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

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

        $this->logStatusChange($lead, $user, $previousStatus, $lead->status);

        return back()->with('success', 'Lead movida para ' . Lead::statusLabel($lead->status) . '.');
    }

    // Assign ---------------------------------------------------------------

    public function assign(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findScopedLead((int) $id, $user);

        $request->validate([
            'assigned_consultant_id' => 'nullable|exists:users,id',
        ]);

        $scopeIds = $this->scopeIds($user);
        $assigneeId = $this->validateAssignee($request->input('assigned_consultant_id'), $user, $scopeIds);

        // Taking / handing over a lead that is still sitting in the central pool
        // must go through the cap-checked pool transition (enforces the 5-active
        // limit and sets pool_state='distributed'). Otherwise the generic
        // "Atribuir a" dropdown becomes a way to grab pool leads without the cap.
        if ($assigneeId && $lead->isAvailableInPool()) {
            try {
                $lead->distributeTo($assigneeId, $user->id);
            } catch (\DomainException $e) {
                abort(422, 'O consultor já atingiu o máximo de ' . Lead::MAX_ACTIVE_POOL_LEADS . ' leads ativas.');
            }

            $this->notifyCreditSimulationAssignment($lead, null, $user);

            return back()->with('success', 'Atribuição atualizada.');
        }

        $previous = $lead->assigned_consultant_id;
        $lead->assigned_consultant_id = $assigneeId;
        $lead->save();

        if ($previous !== $lead->assigned_consultant_id) {
            $lead->load('assignedConsultant:id,name');
            $lead->logActivity('assigned', $user->id, null, [
                'from_id' => $previous,
                'to_id' => $lead->assigned_consultant_id,
                'to' => $lead->assignedConsultant?->name,
            ]);
            $this->notifyCreditSimulationAssignment($lead, $previous, $user);
        }

        return back()->with('success', 'Atribuição atualizada.');
    }

    /**
     * LF-1131 / LF-1137 — quem recebe uma lead do simulador de crédito é
     * avisado por email («Lead do Simulador Atribuída», gated pelas
     * Definições de Email; o destinatário é lido de assigned_consultant_id).
     * Só para leads do simulador: é a regra que existia na listagem antiga e
     * que a LF-1137 traz para o Centro de Leads; as restantes origens nunca
     * tiveram este aviso. Best effort — uma falha no email nunca desfaz a
     * atribuição. Quem se atribui a si próprio não recebe (excludeUserId).
     */
    private function notifyCreditSimulationAssignment(Lead $lead, ?int $previousId, User $actor): void
    {
        if (! $lead->isFromCreditSimulator() || ! $lead->assigned_consultant_id) {
            return;
        }

        try {
            $lead->loadMissing(['creditSimulation', 'assignedConsultant:id,name']);
            $previous = $previousId ? User::find($previousId) : null;

            EmailNotificationService::send('credit_simulation_lead_assigned', [
                'lead_id' => $lead->id,
                'lead_name' => $lead->name,
                'lead_email' => $lead->email,
                'lead_phone' => $lead->phone,
                'loan_amount' => $lead->creditSimulation?->loan_amount,
                'term_years' => $lead->creditSimulation?->term_years,
                'assigned_to_name' => $lead->assignedConsultant?->name,
                'previous_assignee_name' => $previous?->name,
                'assigned_by_name' => $actor->name,
                'detail_url' => route('leads.show', $lead->id),
            ], $lead->fresh(), null, $actor->id);
        } catch (\Throwable $e) {
            Log::warning('Failed to send credit simulation lead assignment notification: ' . $e->getMessage());
        }
    }

    // Centro de Leads da L&F: pool distribution ---------------------------

    /**
     * "Apanhar" — the acting consultant takes a pool lead for themselves. Capped
     * at MAX_ACTIVE_POOL_LEADS active pool leads (XD "Máximo de leads").
     */
    public function claim(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findScopedLead((int) $id, $user);

        if (! $lead->isAvailableInPool()) {
            return back()->withErrors(['pool' => 'Esta lead já não está disponível no centro.']);
        }

        try {
            $lead->distributeTo($user->id, $user->id);
        } catch (\DomainException $e) {
            abort(422, 'Máximo de leads ativas atingido (' . Lead::MAX_ACTIVE_POOL_LEADS . '). Conclua ou liberte uma lead antes de apanhar outra.');
        }

        return back()->with('success', 'Lead apanhada. Faça a 1ª tentativa de contacto.');
    }

    /**
     * Director/CEO distributes a pool lead to a consultant in their structure.
     * The cap is enforced for the target; a bad target id 422s.
     */
    public function distribute(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();

        if (! $this->canDistribute($user)) {
            abort(403, 'Não tem permissão para distribuir leads.');
        }

        $lead = $this->findScopedLead((int) $id, $user);

        $request->validate(['assigned_consultant_id' => 'required|exists:users,id']);
        $scopeIds = $this->scopeIds($user);
        $targetId = $this->validateAssignee($request->input('assigned_consultant_id'), $user, $scopeIds);

        if (! $lead->isAvailableInPool() && $lead->pool_state !== 'distributed') {
            return back()->withErrors(['pool' => 'Esta lead não está no centro para distribuição.']);
        }

        $previous = $lead->assigned_consultant_id;

        try {
            $lead->distributeTo($targetId, $user->id);
        } catch (\DomainException $e) {
            abort(422, 'O consultor já atingiu o máximo de ' . Lead::MAX_ACTIVE_POOL_LEADS . ' leads ativas.');
        }

        $this->notifyCreditSimulationAssignment($lead, $previous, $user);

        return back()->with('success', 'Lead distribuída.');
    }

    /**
     * Record a contact attempt (XD "1ª tentativa" / "não atendeu"). A "não
     * atendeu" that reaches the attempt cap auto-recovers the lead (resgatada).
     *
     * LF-100657 (auditoria #48): é uma escrita, por isso findOwnedLead, como
     * update/move/flags/nota/converter. Com findScopedLead qualquer consultor
     * registava tentativas numa lead da bolsa sem a apanhar, e o attempt_count
     * inflacionado passava a quem a recebesse depois.
     */
    public function recordAttempt(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

        $validated = $request->validate([
            'outcome' => 'required|in:' . implode(',', Lead::CONTACT_OUTCOMES),
            'note' => 'nullable|string|max:5000',
        ]);

        $rescued = $lead->recordAttempt($validated['outcome'], $user->id, $validated['note'] ?? null);

        return back()->with('success', $rescued
            ? 'Tentativa registada. Sem resposta — lead resgatada e devolvida ao centro.'
            : 'Tentativa de contacto registada.');
    }

    /**
     * "Resgatar" — recover an unattended lead back to the pool for
     * redistribution. The assigned consultant or a distributor may do it.
     */
    public function rescue(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findScopedLead((int) $id, $user);

        $isOwnerOfWork = $lead->assigned_consultant_id === $user->id;
        if (! $this->canDistribute($user) && ! $isOwnerOfWork) {
            abort(403, 'Não tem permissão para resgatar esta lead.');
        }

        // Only a lead that actually came out of the pool may be recovered to it.
        // Keyed on `pool_state`, NOT on `source`: `source` is editable on the
        // detail screen, so the old check let a consultant switch "Origem" to
        // Pessoais and keep the lead beyond the reach of "Resgatar" for good. A
        // lead that never entered the pool has pool_state 'none', so a personal
        // lead still cannot leak into the central pool this way.
        $isPoolLead = in_array($lead->pool_state, ['distributed', 'resgatada'], true);
        if (! $isPoolLead) {
            return back()->withErrors(['pool' => 'Só pode resgatar leads que saíram do centro de leads.']);
        }

        if ($lead->assigned_consultant_id === null) {
            return back()->withErrors(['pool' => 'Esta lead já está no centro.']);
        }

        $lead->resgatar($user->id, $request->input('note'));

        return back()->with('success', 'Lead resgatada e devolvida ao centro de leads.');
    }

    /** Quick toggle of the priority flag / star rating from the card or detail. */
    public function updateFlags(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

        $validated = $request->validate([
            'priority_flag' => 'nullable|boolean',
            'rating' => 'nullable|integer|min:0|max:3',
        ]);

        if ($request->has('priority_flag')) {
            $lead->priority_flag = $request->boolean('priority_flag');
        }
        if ($request->has('rating')) {
            $lead->rating = (int) $validated['rating'];
        }
        $lead->save();

        return back()->with('success', 'Lead atualizada.');
    }

    // Add a free-text note to the timeline --------------------------------

    public function addNote(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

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
     * "Converter em proposta" — real conversion (Phase 2).
     *
     * Credit interests (financiamento / imobiliário → business sector 2) get a
     * real Proposal DRAFT created and linked to the lead (leads.proposal_id),
     * prefilled with the lead's contact data (a first AccountHolder), the lead
     * moves to "proposta" and the user lands on the credit process detail to
     * finish it. Insurance (seguro → sector 1) is a session-driven emission
     * wizard that builds its own proposal, so there we seed that wizard with the
     * lead's product and contacts rather than persist a hollow shell, and the
     * lead is linked when the proposal is submitted (LF-100312). Both paths are
     * idempotent: a lead already carrying a proposal just reopens it.
     */
    public function convertToProposal(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        $lead = $this->findOwnedLead((int) $id, $user);

        // Already converted → reopen the existing proposal instead of duplicating.
        // An insurance proposal (sector 1) has no process detail: it reopens
        // on its review page (LF-100312).
        if ($lead->proposal_id) {
            if ((int) $lead->proposal?->business_sector_id === 1) {
                return redirect()->route('proposal.review-insurance-specific', $lead->proposal_id)
                    ->with('success', 'Esta lead já tem uma proposta associada.');
            }

            return redirect()->route('process.detail', $lead->proposal?->detailKey() ?? $lead->proposal_id)
                ->with('success', 'Esta lead já tem uma proposta associada.');
        }

        // Only an active lead can be converted: a `perdido` lead must not be
        // resurrected into "proposta", and a `ganho` lead with no linked proposal
        // must not spawn a duplicate one.
        if (in_array($lead->status, ['perdido', 'ganho'], true)) {
            return back()->withErrors(['convert' => 'Só pode converter uma lead ativa (não perdida nem ganha).']);
        }

        if (! $lead->phone && ! $lead->email) {
            return back()->withErrors(['convert' => 'A lead precisa de pelo menos um contacto (telefone ou email) para gerar uma proposta.']);
        }

        // Insurance: hand off to the emission wizard (it creates its own
        // proposal), seeded with the lead's product and contacts (LF-100312).
        if ($lead->interest === 'seguro') {
            // A credit-only account has no insurance side (CanAccessInsurance
            // 404s it): refuse before moving the lead anywhere.
            if ($user->can_access_insurance === false) {
                return back()->withErrors(['convert' => 'A sua conta não tem acesso aos seguros. Peça a um colega dos seguros que converta esta lead.']);
            }

            // Idempotent: the insurance proposal only exists once the wizard is
            // submitted, so there is no proposal_id to key on yet — guard on
            // this user's conversion event instead, so re-clicking just reopens
            // the wizard without a duplicate stage move / timeline entry. The
            // event is per user because the wizard links the lead back only for
            // whoever converted it (linkLeadToEmittedProposal).
            if (! $lead->activities()->where('event', 'converted')->where('author_id', $user->id)->exists()) {
                $this->moveToProposta($lead, $user);
                $lead->logActivity('converted', $user->id, 'Conversão em proposta de seguro — aberta a emissão com os dados da lead.');
            }

            return redirect()->to(InsuranceProposalEmissionController::startFromLead($lead, $user))
                ->with('success', 'Lead pronta para conversão. Complete a emissão para gerar a proposta de seguro.');
        }

        // Credit (financiamento / imobiliário) → real funding proposal draft.
        // The first account holder needs a name (account_holders.name is NOT
        // NULL, and the RGPD request goes out in that name). Credit-simulator
        // leads are often nameless, and site captures carry the «Sem nome»
        // placeholder — ask for the name instead of failing with the generic
        // error (#286 validation 17/09, A8).
        $holderName = trim((string) $lead->name);
        if ($holderName === '' || $holderName === Lead::PLACEHOLDER_NAME) {
            return back()->withErrors(['convert' => 'Indique o nome do cliente (em Editar) antes de converter em proposta.']);
        }

        try {
            $gcFromWebsiteRule = false;
            $proposal = DB::transaction(function () use ($lead, $user, &$gcFromWebsiteRule) {
                // The responsible follows the lead: whoever the lead was assigned
                // to, else its owner, else the acting user.
                $responsibleId = $lead->assigned_consultant_id ?: ($lead->owner_id ?: $user->id);
                $responsible = User::find($responsibleId) ?: $user;

                $status = ProposalStatus::where('business_sector_id', 2)
                    ->where('slug', 'funding-pending-validation')
                    ->first();
                if (! $status) {
                    throw new \RuntimeException('Estado de proposta de financiamento não encontrado.');
                }

                $proposal = new Proposal();
                $proposal->business_sector_id = 2; // Financiamentos
                $proposal->creator_id = $responsible->id;
                $proposal->assigned_id = $responsible->id;
                $proposal->credit_manager_id = ProcessAssignmentService::creditManagerOnCreate($responsible);
                // LF-100248 — a lead from the public financing form keeps the
                // website rule (29/07): when the responsible has no GC of her
                // own/default, the process goes to the Super Gestor(a) instead
                // of the «Por atribuir» queue.
                // #286 validation 17/09 (A1) — a public credit-simulator lead is a
                // website request too and follows the same rule.
                if (! $proposal->credit_manager_id
                    && ($lead->capture_channel === Lead::CHANNEL_SITE_FINANCING || $lead->isFromCreditSimulator())) {
                    $proposal->credit_manager_id = ProcessAssignmentService::creditManagerForWebsiteSubmission();
                    $gcFromWebsiteRule = (bool) $proposal->credit_manager_id;
                }
                $proposal->proposal_status_id = $status->id;
                $proposal->stage = 'Novo';
                $proposal->priority = 'media';
                $proposal->pending_side = 'Cliente';
                $proposal->save();

                $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id' => $user->id,
                    'description' => 'Processo criado a partir da lead #' . $lead->id,
                ]));

                $funding = new FundingProposal();
                // What the client asked for on the public form (LF-100248);
                // 0 otherwise — the column is NOT NULL, filled in the detail flow.
                // A credit-simulator lead carries the simulated loan amount instead
                // (A1, #286 validation 17/09).
                $requestedCapital = $lead->requested_capital ?? $lead->creditSimulation?->loan_amount ?? 0;
                $funding->requested_capital = $requestedCapital;
                $funding->loan_capital = $requestedCapital;
                $funding->financing_type = $lead->financing_type;
                $funding->notes = $lead->notes;
                $proposal->proposalDetails()->save($funding);

                $holder = new AccountHolder();
                $holder->name = $lead->name;
                // account_holders.email and .phone_number are NOT NULL with no default, but a lead is
                // valid with only ONE of the two (see the contact guard above). Passing the missing one
                // through as null made every phone-only lead fail conversion with the generic
                // "Não foi possível gerar a proposta" — store an empty string for the absent contact.
                $holder->email = $lead->email ?? '';
                $holder->phone_number = $lead->phone ?? '';
                $holder->first_holder = true;
                $funding->accountHolders()->save($holder);

                return $proposal;
            });
        } catch (\Throwable $e) {
            Log::error('Lead convert-to-proposal failed for lead ' . $lead->id . ': ' . $e->getMessage());

            return back()->withErrors(['convert' => 'Não foi possível gerar a proposta. Tente novamente.']);
        }

        $this->moveToProposta($lead, $user);
        $lead->proposal_id = $proposal->id;
        $lead->save();
        $lead->logActivity('converted', $user->id, 'Convertida em proposta ' . ($proposal->number ?: ('#' . $proposal->id)) . '.', [
            'proposal_id' => $proposal->id,
            'proposal_number' => $proposal->number,
        ]);

        // Mirror the staff funding-create post-commit flow (ProcessManagementController
        // / FundingProposalEmissionController): audit a defaulted GC, alert the
        // triage queue when the process landed unassigned, and dispatch the RGPD
        // consent requests (which also advances the stage to "RGPD enviado").
        // Without this, lead-converted credit processes never trigger RGPD and are
        // invisible to GC triage. All best-effort — a failure must not lose the
        // process that is already committed.
        try {
            if ($gcFromWebsiteRule) {
                ProcessAssignmentService::recordWebsiteLeadGcAssignment($proposal, $lead->name);
            } else {
                ProcessAssignmentService::recordDefaultGcAssignment($proposal, $lead->name);
            }
        } catch (\Throwable $e) {
            Log::warning('Lead convert: failed to record default-GC assignment for proposal ' . $proposal->id . ': ' . $e->getMessage());
        }

        if (! $proposal->credit_manager_id) {
            try {
                EmailNotificationService::send('gc_process_unassigned', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name' => $lead->name,
                    'submitted_by_name' => $user->name,
                    'detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                ], $proposal->fresh(), null, $user->id);
            } catch (\Throwable $e) {
                Log::warning('Lead convert: failed to send gc_process_unassigned for proposal ' . $proposal->id . ': ' . $e->getMessage());
            }
        }

        try {
            ProposalRgpdConsent::dispatchForProposal($proposal);
        } catch (\Throwable $e) {
            Log::warning('Lead convert: failed to dispatch RGPD consent for proposal ' . $proposal->id . ': ' . $e->getMessage());
        }

        return redirect()->route('process.detail', $proposal->detailKey())
            ->with('success', 'Proposta ' . ($proposal->number ?: ('#' . $proposal->id)) . ' criada a partir da lead.');
    }

    /** Move a lead into "proposta" (idempotent) and log the change. */
    private function moveToProposta(Lead $lead, User $user): void
    {
        if ($lead->status === 'proposta' || $lead->status === 'ganho') {
            return;
        }
        $previous = $lead->status;
        $lead->status = 'proposta';
        if ($previous === 'novo' && ! $lead->last_contacted_at) {
            $lead->last_contacted_at = now();
        }
        $lead->save();
        $this->logStatusChange($lead, $user, $previous, 'proposta');
    }

    // Report: funnel + analytics -----------------------------------------

    /**
     * CRM funnel/analytics, scoped exactly like the board: a consultant sees
     * their own + structure, managers see their structure, company-wide roles
     * see everything. Counts per stage, conversion rate, breakdown by consultant
     * and by period (this month / last 30 days).
     */
    public function report(Request $request)
    {
        $user = Auth::user();
        $scopeIds = $this->scopeIds($user);

        // Owner/assigned scope (NOT applyScope) so these KPIs match the dashboard
        // Leads tab exactly — see applyOwnedScope().
        $scoped = fn () => $this->applyOwnedScope(Lead::query(), $scopeIds);

        // Per-stage counts (full pipeline, always all six columns).
        $rawStage = $scoped()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $stageCounts = collect(Lead::STATUSES)->map(fn ($s) => [
            'status' => $s,
            'label' => Lead::statusLabel($s),
            'count' => (int) ($rawStage[$s] ?? 0),
        ])->values();

        // KPI buckets — same disjoint definitions as the dashboard Leads tab
        // (DashboardController::leads()): Novas = `novo` without a first contact
        // attempt; Em Tratamento = contactado/qualificado/proposta plus `novo`
        // that already has an attempt; Convertidas = ganho. They always sum with
        // Perdidas to Total.
        $total = (int) $scoped()->count();
        $novas = (int) $scoped()->where('status', 'novo')
            ->whereNull('first_attempt_at')
            ->where('attempt_count', 0)
            ->count();
        $tratamento = (int) $scoped()->where(function ($q) {
            $q->whereIn('status', ['contactado', 'qualificado', 'proposta'])
                ->orWhere(fn ($w) => $w->where('status', 'novo')
                    ->where(fn ($x) => $x->whereNotNull('first_attempt_at')->orWhere('attempt_count', '>', 0)));
        })->count();
        $ganho = (int) $scoped()->where('status', 'ganho')->count();
        $perdido = (int) $scoped()->where('status', 'perdido')->count();
        $conversionRate = $total > 0 ? round($ganho / $total * 100, 1) : 0.0;

        $monthStart = Carbon::now()->startOfMonth();
        $last30 = Carbon::now()->subDays(30);

        $period = [
            'this_month' => [
                'label' => 'Este mês',
                'total' => (int) $scoped()->where('created_at', '>=', $monthStart)->count(),
                'ganho' => (int) $scoped()->where('created_at', '>=', $monthStart)->where('status', 'ganho')->count(),
            ],
            'last_30' => [
                'label' => 'Últimos 30 dias',
                'total' => (int) $scoped()->where('created_at', '>=', $last30)->count(),
                'ganho' => (int) $scoped()->where('created_at', '>=', $last30)->where('status', 'ganho')->count(),
            ],
        ];

        // Breakdown by consultant (assignee). Unassigned bucketed under id 0.
        $rows = $scoped()
            ->selectRaw("coalesce(assigned_consultant_id, 0) as uid, count(*) as total, sum(case when status = 'ganho' then 1 else 0 end) as ganho")
            ->groupBy('uid')
            ->get();

        $names = User::whereIn('id', $rows->pluck('uid')->filter()->all())->pluck('name', 'id');
        $byConsultant = $rows->map(fn ($r) => [
            'id' => (int) $r->uid,
            'name' => $r->uid ? ($names[$r->uid] ?? ('#' . $r->uid)) : 'Sem atribuição',
            'total' => (int) $r->total,
            'ganho' => (int) $r->ganho,
            'rate' => $r->total > 0 ? round($r->ganho / $r->total * 100, 1) : 0.0,
        ])->sortByDesc('total')->values();

        return Inertia::render('Leads/Report', [
            'stageCounts' => $stageCounts,
            'summary' => [
                'total' => $total,
                'novas' => $novas,
                'tratamento' => $tratamento,
                'ganho' => $ganho,
                'perdido' => $perdido,
                'conversion_rate' => $conversionRate,
            ],
            'period' => $period,
            'byConsultant' => $byConsultant,
            'can' => ['seeAll' => $scopeIds === null],
        ]);
    }

    // Export (CSV) --------------------------------------------------------

    /**
     * LF-1137 — exportação CSV do Centro de Leads, com a mesma origem e
     * pesquisa da listagem. É a exportação do LF-1131 (leads do simulador)
     * trazida para aqui: com a origem «Simulador de Crédito» (só exportação,
     * EXPORT_ONLY_ORIGINS; não é separador, LF-100481) saem as colunas
     * da simulação (montante, valor de aquisição, prazo, datas de nascimento,
     * consentimentos, marketing e o «Pedido» do #267); nas outras origens
     * saem só os campos comuns.
     *
     * Reservada a LEAD_ADMIN_ROLES (levar a base de contactos inteira num
     * ficheiro) e, ainda assim, limitada ao que a pessoa vê (scope).
     *
     * TODAS as células passam pelo CsvValue::row(): nome, email e telefone
     * vêm de formulários PÚBLICOS e o ficheiro abre no Excel — sem o escape,
     * uma lead chamada `=cmd|' /C calc'!A1` executava no computador de quem
     * exporta (ver CsvValue). Aplica-se à linha inteira de propósito, para
     * que uma coluna nova não reabra o buraco.
     */
    public function export(Request $request): StreamedResponse
    {
        $user = Auth::user();
        if (! $this->canManageLeads($user)) {
            abort(403, 'Não tem permissão para exportar leads.');
        }

        $scopeIds = $this->scopeIds($user);
        $origin = in_array($request->get('origin'), array_merge(self::ORIGINS, self::EXPORT_ONLY_ORIGINS), true) ? $request->get('origin') : 'todas';
        $search = trim((string) $request->get('search'));
        $withSimulation = $origin === 'simulador';

        $columns = ['ID', 'Data de Submissão', 'Nome', 'Email', 'Telefone'];
        if ($withSimulation) {
            $columns = array_merge($columns, [
                'Montante do Crédito (€)',
                'Valor de Aquisição (€)',
                'Prazo (anos)',
                // LF-100235 — a escolha do cliente muda os impostos de
                // escritura; sem ela, a coluna do montante conta metade.
                'Tipo de Financiamento',
                'Data de Nascimento 1.º Titular',
                'Data de Nascimento 2.º Titular',
                'Consentimento de Dados',
                'Política de Privacidade',
                'Marketing',
                // LF-100171 (revisão #267) — o que a pessoa pediu no passo de
                // contacto: é daí que a GC trabalha a lista de follow-up.
                'Pedido',
            ]);
        } else {
            $columns = array_merge($columns, ['Origem', 'Interesse']);
        }
        $columns = array_merge($columns, ['Estado', 'Responsável']);

        $filename = ($withSimulation ? 'leads-simulador-credito-' : 'leads-') . now()->format('Y-m-d-His') . '.csv';

        Log::info('LF-1137: exportação CSV de leads', [
            'user_id' => $user->id,
            'origin' => $origin,
            'search' => $search !== '' ? $search : null,
        ]);

        $query = Lead::query()->with(['assignedConsultant:id,name', 'creditSimulation']);
        $query = $this->applyScope($query, $scopeIds);
        $this->applyOrigin($query, $origin);
        if ($campaign = $this->visibleCampaignFilter($request, $user)) {
            $query->where('real_estate_campaign_id', $campaign->id);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
                // Same guard as index(): no phone clause for a non-numeric term (A6).
                if ($phoneKey = Lead::normalisePhone($search)) {
                    $q->orWhere('phone_normalized', 'like', '%' . $phoneKey . '%');
                }
            });
        }

        return NoStore::apply(response()->streamDownload(function () use ($query, $columns, $withSimulation, $user) {
            $handle = fopen('php://output', 'w');
            // BOM: o Excel em PT abre o ficheiro em UTF-8 e não parte os acentos.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, CsvValue::row($columns), ';');

            $query->orderByDesc('created_at')->orderByDesc('id')->chunk(500, function ($leads) use ($handle, $withSimulation, $user) {
                // LF-100569: the deciding consent rows of the chunk in one query, not one per lead.
                // LF-100890: the SAME rule as the list's «Marketing» column (marketingStates): only the
                // register roles read by email; everyone else only the rows linked to the lead, or a
                // planted email would reveal another form (recruitment, another consultant's process).
                $states = $withSimulation ? LeadConsentController::marketingStates($user, $leads) : [];
                foreach ($leads as $lead) {
                    $row = [
                        $lead->id,
                        $lead->created_at?->format('Y-m-d H:i:s'),
                        $lead->name,
                        $lead->email,
                        $lead->phone,
                    ];

                    if ($withSimulation) {
                        $sim = $lead->creditSimulation;
                        $row = array_merge($row, [
                            $this->csvNumber($sim?->loan_amount),
                            $this->csvNumber($sim?->acquisition_value),
                            $sim?->term_years,
                            $sim?->financingTypeLabel() ?? '',
                            $sim?->birth_date_1?->format('Y-m-d'),
                            $sim?->birth_date_2?->format('Y-m-d'),
                            $sim?->data_consent ? 'Sim' : 'Não',
                            $sim?->privacy_consent ? 'Sim' : 'Não',
                            Lead::marketingStateLabel($states[$lead->id]),
                            $sim?->requestLabel() ?? '',
                        ]);
                    } else {
                        $row = array_merge($row, [
                            $lead->displaySourceLabel(),
                            $this->interestLabel($lead->interest),
                        ]);
                    }

                    $row = array_merge($row, [
                        Lead::statusLabel($lead->status),
                        $lead->assignedConsultant?->name,
                    ]);

                    fputcsv($handle, CsvValue::row($row), ';');
                }
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']));
    }

    /** Números no CSV com vírgula decimal (convenção PT do Excel). */
    private function csvNumber($value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, ',', '');
    }

    // Destroy (RGPD) ------------------------------------------------------

    /**
     * LF-1137 — apagar uma lead: é isto que serve o direito ao esquecimento
     * (RGPD art.º 17). Veio do LF-1131 (leads do simulador) e vale para
     * qualquer lead do Centro de Leads.
     *
     * UMA LEAD DO SIMULADOR ESCREVE A PESSOA EM VÁRIOS SÍTIOS, NÃO NUM. Apagar
     * só a linha de `leads` seria um apagamento a fingir:
     *   - lead_credit_simulations (FK em cascata) e lead_activities (idem);
     *   - marketing_consents — nome, email, IP, user-agent e os tokens, com um
     *     morph para a lead;
     *   - notifications — o BaseNotification::toArray() guarda o payload
     *     INTEIRO no canal database, com nome, email e telefone;
     *   - real_estate_leads — a lead imobiliária de origem (LF-100644);
     *   - mida_messages / mida_message_fragments — o texto da Mida que leu a
     *     lead (LF-100644).
     *
     * Fica uma linha de auditoria (quem apagou o quê e quando) SEM os dados
     * pessoais — só o email mascarado: ver LeadDeletion. Tudo ou nada
     * (transação): uma auditoria escrita com a lead ainda de pé, ou uma lead
     * apagada com o email vivo noutra tabela, são os dois piores do que falhar.
     */
    public function destroy(Request $request, $id)
    {
        $user = Auth::user();
        $this->refuseInMockMode();
        if (! $this->canManageLeads($user)) {
            abort(403, 'Não tem permissão para apagar leads.');
        }

        $lead = $this->findScopedLead((int) $id, $user);

        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        // LF-1137 — a pessoa só desaparece com a ÚLTIMA lead dela: enquanto
        // outra lead a referir, os contactos da pessoa fazem parte dessa
        // lead. Sem leads, uma pessoa é PII sem razão de ser.
        $personId = $lead->person_id;

        DB::transaction(function () use ($lead, $user, $validated, $personId) {
            $deletion = LeadDeletion::create([
                'lead_id' => $lead->id,
                'lead_email_masked' => LeadDeletion::maskEmail($lead->email),
                'lead_created_at' => $lead->created_at,
                'deleted_by' => $user->id,
                // Nome desnormalizado: o registo tem de continuar legível mesmo
                // que a conta de quem apagou seja removida (FK nullOnDelete).
                'deleted_by_name' => $user->name,
                'reason' => $validated['reason'] ?? null,
                'created_at' => now(),
            ]);

            $this->purgeMidaLeadEvidence($lead, $deletion);
            $this->purgeMarketingConsents($lead);
            $this->purgeStaffNotifications($lead);
            $this->purgeLinkedSimulations($lead);
            $this->anonymiseRealEstateSource($lead);

            $lead->delete();

            // Revisão v2 do #286 — e o que fica na pessoa é só o que as leads
            // restantes lhe trouxeram (um email que só esta lead tinha sai);
            // sem leads, a pessoa desaparece.
            if ($personId !== null) {
                LeadPerson::find($personId)?->refreshFromLeads();
            }
        });

        Log::info('LF-1137: lead apagada (RGPD)', [
            'lead_id' => $lead->id,
            'user_id' => $user->id,
        ]);

        return redirect()
            ->route('leads.index', ['origin' => 'todas'])
            ->with('success', 'Lead apagada. O apagamento ficou registado.');
    }

    /**
     * The most recent GDPR deletions (#286 validation 17/09, A9) — proof that an
     * erasure request was served. Masked email only, never the erased data.
     */
    private function recentDeletions(): array
    {
        return LeadDeletion::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (LeadDeletion $row) => [
                'id' => $row->id,
                'lead_id' => $row->lead_id,
                'lead_email_masked' => $row->lead_email_masked,
                'deleted_by_name' => $row->deleted_by_name,
                'reason' => $row->reason,
                'created_at' => $row->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * O registo canónico de marketing desta pessoa: por email E pelo morph,
     * agrupados. O email é o que serve um pedido de apagamento («apaguem tudo
     * o que têm sobre mim»); o morph apanha a linha mesmo que o endereço tenha
     * entretanto mudado. O agrupamento é o que impede o orWhere de se alargar
     * para lá desta lead — o mesmo cuidado do RgpdConsentWithdrawalService.
     */
    private function purgeMarketingConsents(Lead $lead): void
    {
        $email = mb_strtolower(trim((string) $lead->email));

        // #286 validation 17/09 (A4) — the marketing record is per address. While
        // another lead still carries this email, that lead relies on it (opt-in
        // or opt-out), so only this lead's own morph rows go.
        if ($email !== '' && Lead::query()->where('id', '!=', $lead->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $email = '';
        }

        MarketingConsent::query()
            ->where(function ($q) use ($email, $lead) {
                if ($email !== '') {
                    $q->where('email', $email);
                }

                $q->orWhere(function ($inner) use ($lead) {
                    $inner->where('consentable_type', $lead->getMorphClass())
                        ->where('consentable_id', $lead->getKey());
                });
            })
            ->delete();
    }

    /**
     * As notificações internas que levam os contactos da pessoa no payload —
     * só as desta lead, pelo par related_model_type/related_model_id que o
     * BaseNotification grava. As leads migradas da LF-1131 têm as suas
     * notificações reapontadas para a Lead pela migração de dados.
     */
    private function purgeStaffNotifications(Lead $lead): void
    {
        DB::table('notifications')
            ->where('data->related_model_type', $lead->getMorphClass())
            ->where('data->related_model_id', $lead->getKey())
            ->delete();
    }

    /**
     * #286 validation 17/09 (A2) — the insurance simulations linked to this lead
     * (LF-100249) hold the person's email, phone and NIF (columns, form_data and
     * the insurer response), and the staff notifications about them point at the
     * Simulation, not the Lead. `simulations.lead_id` is nullOnDelete, so without
     * this the rows would survive the erasure, detached and untraceable. Both go.
     */
    private function purgeLinkedSimulations(Lead $lead): void
    {
        $simulationIds = \App\Models\Simulation::idsForErasedLeads([$lead->id]);
        if ($simulationIds->isEmpty()) {
            return;
        }

        DB::table('notifications')
            ->where('data->related_model_type', (new \App\Models\Simulation)->getMorphClass())
            ->whereIn('data->related_model_id', $simulationIds->all())
            ->delete();

        DB::table('simulations')->whereIn('id', $simulationIds->all())->delete();
    }

    /**
     * LF-100644 (auditoria run 2, #21) — a lead que veio de um pedido
     * imobiliário (LeadCaptureService::captureFromRealEstate) tem a pessoa
     * também em `real_estate_leads`: nome, email, telefone e notas na lista do
     * agente, IP e user-agent do tracker. A FK é de `leads` para essa linha,
     * por isso apagar a lead não lhe toca. Anonimiza-se como na retirada de
     * consentimento (RgpdConsentWithdrawalService); a linha fica para as
     * contas do agente, sem a pessoa.
     *
     * Só o PRIMEIRO pedido fica ligado por real_estate_lead_id: um segundo
     * pedido da mesma pessoa junta-se à lead por email/telefone, de qualquer
     * agente (LeadCaptureService::findDuplicate), e a linha dele não fica
     * ligada. Por isso também saem os pedidos com o email ou o telefone desta
     * lead — menos os ligados a outra lead e os contactos que outra lead ainda
     * tem (esses pedidos podem ser dela).
     *
     * Revisão #65 — o dedupe junta por email OU telefone, e um telefone ou um
     * email partilhado não prova que o pedido é desta pessoa. Um pedido não
     * ligado só sai com dois de email/telefone/nome iguais aos da lead (um deles
     * um contacto) e nenhum diferente; os outros ficam e vão para o log, para
     * confirmação à mão (como as memórias por confirmar).
     *
     * Revisão #80 — o pedido ligado também não é prova: o dedupe liga a uma
     * lead sem ligação o pedido de outra pessoa que só partilha o telefone
     * (LeadCaptureService::capture). Passa pelo mesmo critério; se falhar,
     * fica e vai para o mesmo log.
     */
    private function anonymiseRealEstateSource(Lead $lead): void
    {
        $ids = [];
        $review = [];
        $linkedId = (int) $lead->real_estate_lead_id;

        $others = Lead::query()->where('id', '!=', $lead->id);
        $leadEmail = $email = mb_strtolower(trim((string) $lead->email));
        if ($email !== '' && (clone $others)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $email = '';
        }
        $leadPhone = $phone = Lead::normalisePhone($lead->phone);
        if ($phone && (clone $others)->where('phone_normalized', $phone)->exists()) {
            $phone = null;
        }

        // O ligado compara-se com os contactos da própria lead: a ligação é
        // 1:1, um contacto partilhado com outra lead não o torna dela.
        $linked = $linkedId ? DB::table('real_estate_leads')->where('id', $linkedId)->whereNull('erased_at')->first(['id', 'name', 'email', 'phone']) : null;
        if ($linked) {
            if (\App\Models\RealEstateLead::isPersonOfLead($linked, $lead, $leadEmail, $leadPhone, linked: true)) {
                $ids[] = $linkedId;
            } else {
                $review[] = $linkedId;
            }
        }

        if ($email !== '' || $phone) {
            $linkedElsewhere = (clone $others)->whereNotNull('real_estate_lead_id')->pluck('real_estate_lead_id');
            DB::table('real_estate_leads')
                ->whereNotIn('id', array_merge($linkedElsewhere->all(), [$linkedId]))
                ->where(fn ($q) => $q->whereNotNull('email')->orWhereNotNull('phone'))
                ->get(['id', 'name', 'email', 'phone'])
                ->each(function ($row) use (&$ids, &$review, $email, $phone, $lead) {
                    $rowEmail = mb_strtolower(trim((string) $row->email));
                    $rowPhone = (string) Lead::normalisePhone($row->phone);
                    if (! ($email !== '' && $rowEmail === $email) && ! ($phone && $rowPhone === $phone)) {
                        return;
                    }
                    if (\App\Models\RealEstateLead::isPersonOfLead($row, $lead, $email, $phone)) {
                        $ids[] = (int) $row->id;
                    } else {
                        $review[] = (int) $row->id;
                    }
                });
        }

        if ($review !== []) {
            Log::warning('LF-100644: pedidos imobiliários com um contacto da lead apagada ficaram por confirmar (a identidade não está provada)', [
                'lead_id' => $lead->id,
                'real_estate_lead_ids' => $review,
            ]);
        }

        if ($ids === []) {
            return;
        }

        DB::table('real_estate_leads')
            ->whereIn('id', array_values(array_unique($ids)))
            ->update([
                'name' => null,
                'email' => null,
                'phone' => null,
                'notes' => null,
                'ip_address' => null,
                'user_agent' => null,
                // LF-100644 — a marca e os nulos no mesmo UPDATE: o trigger
                // real_estate_leads_erased_fence não deixa um writer repô-los.
                'erased_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * LF-100644 (auditoria run 2, #49) — o que a Mida respondeu depois de ler
     * esta lead (list_leads) fica em texto em mida_messages/fragments. Sem
     * isto só era escondido quando alguém reabrisse a conversa; aqui sai da
     * base de dados, pelo mesmo expurgo da retirada de consentimento
     * (MidaFragmentStore::purgeLeadEvidence), pelos recibos tool_lead_ids.
     * As memórias da Mida que citam a pessoa saem como na retirada.
     *
     * Na transação só se lê e se guarda o que falta fazer: os ids das memórias
     * ficam em lead_deletions. O resto corre depois do commit, porque espera
     * por locks da Mida (um lock ocupado não pode virar um 500 num apagamento)
     * e escreve na ligação separada (um rollback deixava a memória de volta,
     * marcada como revogada). Se falhar, ou se o processo morrer antes, o
     * mida:reconcile-erasures repete a partir de lead_deletions.
     */
    private function purgeMidaLeadEvidence(Lead $lead, LeadDeletion $deletion): void
    {
        $leadId = (int) $lead->id;
        [$identifiers, $names] = $this->midaMemoryTerms($lead);

        $messageIds = fn () => DB::table('mida_messages')
            ->whereJsonContains('tool_calls->tool_lead_ids', $leadId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // LF-100644 — id => HMAC do que foi escolhido (LeadDeletion::eraseMidaMemories
        // só apaga a linha se ainda for esta); as que o nome não prova ficam
        // para confirmação, sem apagar.
        [$memories, $review] = \App\Services\Mida\MidaPrivateQueries::run(function () use ($messageIds, $identifiers, $names): array {
            $scoped = DB::table('mida_messages')->whereIn('id', $messageIds())->pluck('conversation_id')->unique()->values();
            [$ids, $review] = \App\Services\RgpdConsentWithdrawalService::midaMemoryIdsMentioning($identifiers, $names, $scoped);

            return [
                DB::table('mida_memories')->whereIn('id', $ids)->get(['id', 'user_id', 'key', 'value'])
                    ->mapWithKeys(fn ($m) => [(int) $m->id => LeadDeletion::memoryFingerprint($m)])->all(),
                $review->map(fn ($id) => (int) $id)->all(),
            ];
        });
        if ($memories !== [] || $review !== []) {
            $deletion->update(['mida_memory_ids' => $memories ?: null, 'mida_memory_review_ids' => $review ?: null]);
        }
        if ($review !== []) {
            Log::warning('LF-100644: memórias da Mida com o nome da lead ficam para confirmação', ['lead_id' => $leadId, 'memory_ids' => $review]);
        }

        DB::afterCommit(function () use ($deletion, $messageIds, $leadId): void {
            try {
                $deletion->eraseMidaMemories();
            } catch (\Throwable) {
                Log::warning('LF-100644: o apagamento das memórias da Mida falhou; o reconcile repete', ['lead_id' => $leadId]);
            }
            try {
                \App\Services\Mida\MidaPrivateQueries::run(fn () => app(\App\Services\Mida\MidaFragmentStore::class)->purgeLeadEvidence($messageIds(), [$leadId]));
            } catch (\Throwable) {
                Log::warning('LF-100644: o expurgo do texto da Mida falhou; o reconcile repete', ['lead_id' => $leadId]);
            }
        });
    }

    /**
     * O que identifica SÓ esta pessoa, para procurar nas memórias da Mida. Um
     * apagamento de memória não se desfaz: o telefone da família, o email da
     * empresa ou um nome repetido, que outra lead, um colaborador ou um titular
     * de um processo ainda têm, não contam, nem os nomes que o sistema põe a uma
     * lead sem nome.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function midaMemoryTerms(Lead $lead): array
    {
        $others = Lead::query()->where('id', '!=', $lead->id);
        $identifiers = [];

        $email = trim((string) $lead->email);
        if ($email !== '' && ! (clone $others)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()
            && ! DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()
            && ! DB::table('account_holders')->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()) {
            $identifiers[] = $email;
        }

        // `phone` guarda-se em E.164 (+351…), mas uma memória cita-o como foi dito.
        $national = (string) $lead->phone_normalized;
        $knownPhones = DB::table('users')->whereNotNull('phone_number')->pluck('phone_number')
            ->merge(DB::table('account_holders')->whereNotNull('phone_number')->pluck('phone_number'));
        if ($national !== '' && ! (clone $others)->where('phone_normalized', $national)->exists()
            && ! $knownPhones->contains(fn ($phone) => Lead::normalisePhone($phone) === $national)) {
            array_push($identifiers, trim((string) $lead->phone), $national, preg_replace('/^(\d{3})(\d{3})(\d{3})$/', '$1 $2 $3', $national));
        }
        $identifiers = array_values(array_unique(array_filter($identifiers, fn ($v) => mb_strlen($v) >= 6)));

        $name = trim(preg_replace('/\s+/u', ' ', (string) $lead->name));
        $folded = mb_strtolower($name);
        $names = [];
        if (count(explode(' ', $name)) >= 2
            && ! in_array($folded, array_map('mb_strtolower', [Lead::PLACEHOLDER_NAME, 'Interesse imobiliário']), true)
            && ! (clone $others)->whereRaw('LOWER(TRIM(name)) = ?', [$folded])->exists()
            && ! DB::table('users')->whereRaw('LOWER(TRIM(name)) = ?', [$folded])->exists()
            && ! DB::table('account_holders')->whereRaw('LOWER(TRIM(name)) = ?', [$folded])->exists()) {
            $names[] = $name;
        }

        return [$identifiers, $names];
    }

    // Transform / option helpers ------------------------------------------

    /**
     * LF-1137 — a pessoa por trás da lead: o que ela tem (email, telefone,
     * nome) e QUAL das leads dela trouxe cada contacto (a mais antiga que o
     * tem — barato, porque as leads da pessoa já vêm carregadas para a
     * lista «Outras leads desta pessoa»).
     *
     * Revisão v2 do #286 — só se mostra o que vem de uma lead que quem está
     * a ver PODE ABRIR ($visibleLeads: a lead atual + as de «Outras leads»
     * com link). Um contacto que só existe em leads fora do âmbito de quem
     * vê fica de fora e conta em `hidden_contacts`: senão um telefone
     * partilhado (casal, escritório) dava a um consultor o email e o nome
     * do cliente de OUTRA estrutura — que o Centro de Leads lhe esconde. A
     * direção vê tudo, porque abre tudo.
     */
    private function transformPerson(LeadPerson $person, $leads, $visibleLeads): array
    {
        $byAge = $visibleLeads->sortBy([['created_at', 'asc'], ['id', 'asc']]);
        $emailFrom = $person->email !== null
            ? $byAge->first(fn (Lead $l) => $l->email !== null && mb_strtolower($l->email) === $person->email)
            : null;
        $phoneFrom = $person->phone_normalized !== null
            ? $byAge->first(fn (Lead $l) => $l->phone_normalized === $person->phone_normalized)
            : null;
        $nameVisible = $person->name !== null
            && $byAge->contains(fn (Lead $l) => mb_strtolower(trim((string) $l->name)) === mb_strtolower($person->name));

        $hidden = (int) ($person->email !== null && $emailFrom === null)
            + (int) ($person->phone_normalized !== null && $phoneFrom === null);

        $shown = new LeadPerson([
            'name' => $nameVisible ? $person->name : null,
            'email' => $emailFrom ? $person->email : null,
            'phone' => $phoneFrom ? $person->phone : null,
        ]);
        $shown->id = $person->id;

        return [
            'id' => $person->id,
            'name' => $shown->name,
            'display_name' => $shown->displayName(),
            'email' => $shown->email,
            'phone' => $shown->phone,
            'email_from' => $emailFrom?->reference(),
            'phone_from' => $phoneFrom?->reference(),
            'hidden_contacts' => $hidden,
            'leads_count' => $leads->count(),
        ];
    }

    private function transform(Lead $lead): array
    {
        return [
            'id' => $lead->id,
            'name' => $lead->name,
            // LF-1137 — uma lead do simulador pode não ter nome: o ecrã mostra
            // o contacto que existe, nunca um nome inventado.
            'display_name' => $lead->displayName(),
            // LF-1137 — a simulação que trouxe a lead (só origem simulador).
            'credit_simulation' => $lead->relationLoaded('creditSimulation')
                ? $lead->creditSimulation?->toPayload()
                : null,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'source' => $lead->source,
            'source_label' => $lead->displaySourceLabel(),
            'interest' => $lead->interest,
            'interest_label' => $this->interestLabel($lead->interest),
            'status' => $lead->status,
            'status_label' => Lead::statusLabel($lead->status),
            'origin' => $lead->origin(),
            'origin_label' => $this->originLabel($lead->origin()),
            'reference' => $lead->reference(),
            'pool_state' => $lead->pool_state,
            'pool_state_label' => Lead::poolStateLabel($lead->pool_state),
            'in_pool' => $lead->isAvailableInPool(),
            'is_resgatada' => $lead->isResgatada(),
            'priority_flag' => (bool) $lead->priority_flag,
            'rating' => (int) $lead->rating,
            'attempt_count' => (int) $lead->attempt_count,
            'contact_outcome' => $lead->contact_outcome,
            'contact_outcome_label' => Lead::contactOutcomeLabel($lead->contact_outcome),
            'first_attempt_at' => $lead->first_attempt_at?->toIso8601String(),
            'resgatada_at' => $lead->resgatada_at?->toIso8601String(),
            'notes' => $lead->notes,
            'requested_capital' => $lead->requested_capital,
            'financing_type' => $lead->financing_type,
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

    /** As origens que se escolhem ao criar/editar uma lead à mão (ver Lead::MANUAL_SOURCES). */
    private function sourceOptions(): array
    {
        return array_map(fn ($s) => ['id' => $s, 'name' => $this->sourceLabel($s)], Lead::MANUAL_SOURCES);
    }

    private function interestOptions(): array
    {
        return array_map(fn ($s) => ['id' => $s, 'name' => $this->interestLabel($s)], Lead::INTERESTS);
    }

    private function outcomeOptions(): array
    {
        return array_map(fn ($o) => ['id' => $o, 'name' => Lead::contactOutcomeLabel($o)], Lead::CONTACT_OUTCOMES);
    }

    private function sourceLabel(string $source): string
    {
        return Lead::sourceLabel($source);
    }

    /** pt-PT do interesse da lead; estática para o motor «Precisa de ti» (LF-1710). */
    public static function interestLabel(?string $interest): string
    {
        return match ((string) $interest) {
            'seguro' => 'Seguro',
            'financiamento' => 'Financiamento',
            'imobiliario' => 'Imobiliário',
            default => Str::ucfirst($interest),
        };
    }
}
