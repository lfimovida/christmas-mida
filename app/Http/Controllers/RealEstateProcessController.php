<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStructureHeads;
use App\Models\Document;
use App\Models\House;
use App\Models\HouseImage;
use App\Models\HouseVirtualTour;
use App\Models\HouseVirtualTourScene;
use App\Models\Lead;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateCampaign;
use App\Models\RealEstateCpcv;
use App\Models\RealEstateCpcvSignatureRequest;
use App\Models\RealEstateFlyer;
use App\Models\RealEstateSocialPost;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateOffer;
use App\Models\RealEstateOfferChoiceRequest;
use App\Models\RealEstateOfferLink;
use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessNote;
use App\Models\RealEstateProcessStageHistory;
use App\Models\RealEstatePropertyDocsRequest;
use App\Models\RealEstateReminderLog;
use App\Models\RealEstateRgpdConsent;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\HouseVirtualTourImages;
use App\Services\RealEstateCpcvClauseWriter;
use App\Services\RealEstateCreditHandoff;
use App\Services\RealEstateListingTextWriter;
use App\Services\RealEstateOfferRegister;
use App\Services\RealEstateOwnerReminderService;
use App\Services\RealEstateStageAutoAdvance;
use App\Support\Features;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Processos de Imobiliário — hub, listas, detalhe e acções (LF-1166, F0–F2).
 *
 * Decalcado do ProcessManagementController do crédito, parte a parte: o mesmo
 * controlo de acesso por papel, o mesmo scope de visibilidade (próprios /
 * estrutura / tudo), os mesmos endpoints de prioridade, etapa e pendência, o
 * mesmo padrão de notas. O que é próprio da mediação — proprietário, imóvel,
 * contrato de angariação, RGPD do proprietário, lembretes diários — vive nos
 * métodos do fim.
 */
class RealEstateProcessController extends Controller
{
    use ResolvesStructureHeads;

    /** 403 e não 404 (card LF-1166): quem não tem papel no módulo não entra. */
    /**
     * Who may open the module. The route's guard and the homepage card's
     * `routeAccess.realEstateProcesses` both call this, so the card can never
     * be drawn for someone the route refuses (LF-100338).
     */
    public static function canOpen(?\App\Models\User $user): bool
    {
        return $user !== null && $user->hasAnyRole(RealEstateProcess::allowedRoles());
    }

    private function checkAccess(): void
    {
        if (! self::canOpen(Auth::user())) {
            abort(403, 'Não tens permissão para aceder aos Processos de Imobiliário.');
        }
    }

    private function scopedQuery()
    {
        return RealEstateProcess::query()->visibleTo(Auth::user());
    }

    private function findVisible($id): RealEstateProcess
    {
        return $this->scopedQuery()->findOrFail($id);
    }

    private function canClose(): bool
    {
        return Auth::user()->hasAnyRole(RealEstateProcess::CLOSE_ROLES);
    }

    /**
     * LF-1833 — o imóvel pode ser ligado a um processo novo por quem está
     * autenticado (a regra de store: attachableHousesQuery), para a Mida
     * recusar antes de pré-visualizar e sem descrever o imóvel.
     */
    public function canAttachHouse(int $houseId): bool
    {
        return $this->attachableHousesQuery()->whereKey($houseId)->exists();
    }

    /**
     * LF-1832 — quem pode pedir os documentos do imóvel ao proprietário (a
     * regra de requestPropertyDocuments: canEdit 'property_documents'), para a
     * Mida recusar antes de pré-visualizar. O chamador já verificou canOpen()
     * e visibleTo().
     */
    public function canRequestPropertyDocuments(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'property_documents');
    }

    /**
     * LF-1831 — quem pode enviar o pedido RGPD neste processo (a regra de
     * sendRgpd: canEdit 'rgpd'), para a Mida recusar antes de pré-visualizar.
     * O chamador já verificou canOpen() e visibleTo().
     */
    public function canSendRgpd(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'rgpd');
    }

    /**
     * LF-1836 — quem pode disparar o lembrete ao proprietário neste processo
     * (a regra de sendReminderNow: canEdit 'reminders'), para a Mida recusar
     * antes de pré-visualizar. O chamador já verificou canOpen() e visibleTo().
     */
    public function canSendOwnerReminder(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'reminders');
    }

    /**
     * LF-1839 — quem pode mudar a prioridade / a pendência neste processo (a
     * regra de updatePriority / updatePendingSide: canEdit), para a Mida
     * recusar antes de pré-visualizar. O chamador já verificou canOpen() e visibleTo().
     */
    public function canSetPriority(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'priority');
    }

    public function canSetPendingSide(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'pending_side');
    }

    /**
     * LF-1830 — quem pode registar uma proposta de compra neste processo (a
     * regra de storeOffer: canEdit 'offers'), para a Mida recusar antes de
     * pré-visualizar. O chamador já verificou canOpen() e visibleTo().
     */
    public function canManageOffers(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'offers');
    }

    /**
     * LF-1828 — quem pode pôr uma nota no processo (a regra do botão e de
     * addNote), para a Mida recusar antes de pré-visualizar. O chamador já
     * verificou canOpen() e visibleTo().
     */
    public function canAddNote(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'add_note');
    }

    /**
     * LF-100389 — who may write in the process's team WhatsApp conversation:
     * whoever may add a note to it (the same rule, so the two never diverge).
     * The caller has already checked canOpen() and visibleTo().
     */
    public function canMessageClient(RealEstateProcess $process): bool
    {
        return $this->canEdit($process, 'add_note');
    }

    /**
     * Quem pode fazer o quê num processo. Mesma forma do crédito, com uma
     * diferença deliberada: aqui o consultor trabalha o processo sozinho (não
     * há Gestor(a) de Crédito a meio), por isso pode mudar etapa, prioridade e
     * pendência nos SEUS processos; só fechar (terminais e Escriturado) fica
     * para o Gestor(a) de Imobiliário / CEO. Ver docs/imobiliario-F0-F2-notas.md.
     */
    private function canEdit(RealEstateProcess $process, string $action = 'edit'): bool
    {
        $user = Auth::user();

        if ($action === 'close') {
            return $this->canClose();
        }

        // Processo fechado: só quem pode fechar o reabre; as notas continuam
        // abertas para registar o seguimento.
        if ($process->isCompleted() && $action !== 'add_note' && ! $this->canClose()) {
            return false;
        }

        if ($user->hasAnyRole(RealEstateProcess::CLOSE_ROLES)) {
            return true;
        }

        // Direção (Operações/Financeira) vê tudo mas não mexe — como no crédito.
        if ($user->hasAnyRole(['OperationsDirector', 'FinancialDirector'])) {
            return false;
        }

        if ($user->hasRole('AdministrativeCoordinator')) {
            return false;
        }

        if ($user->hasAnyRole(['Consultant', 'RealEstateAgent'])) {
            return (int) $process->creator_id === (int) $user->id
                || (int) $process->assigned_user_id === (int) $user->id;
        }

        if ($user->hasAnyRole(RealEstateProcess::STRUCTURE_ROLES)) {
            $ids = $user->getTeamMembers()->pluck('id')->push($user->id)->all();

            return in_array((int) $process->creator_id, $ids, true)
                || in_array((int) $process->assigned_user_id, $ids, true);
        }

        return false;
    }

    private function permissionsFor(RealEstateProcess $process): array
    {
        $edit = $this->canEdit($process);

        return [
            'canEditStage' => $edit,
            'canClose' => $this->canClose(),
            'canEditPriority' => $edit,
            'canEditPendingSide' => $edit,
            'canEditOwner' => $edit,
            'canEditHouse' => $edit,
            'canAddNote' => $this->canEdit($process, 'add_note'),
            'canSendRgpd' => $edit,
            'canManageContract' => $edit,
            'canManageReminders' => $edit,
            // LF-100242 — documentos do imóvel, marketing e o interruptor do
            // avanço automático seguem a mesma permissão de edição do processo.
            'canManagePropertyDocuments' => $edit,
            // LF-1482 — os documentos dos intervenientes (CC, Ficha BCFT).
            'canManageClientDocuments' => $edit,
            'canManageMarketing' => $edit,
            // LF-100243 — campanhas e flyers seguem a mesma permissão do
            // marketing: quem trabalha o imóvel anuncia-o.
            'canManageCampaigns' => $edit,
            'canManageFlyers' => $edit,
            // LF-100460 — as publicações para redes sociais, como os flyers.
            'canManageSocialPosts' => $edit,
            'canManageAutoAdvance' => $edit,
            // LF-100244 — propostas, CPCV e crédito seguem a mesma permissão
            // de edição: quem trabalha o processo fecha o negócio.
            'canManageOffers' => $edit,
            'canManageCpcv' => $edit,
            'canManageCredit' => $edit,
        ];
    }

    /** O papel pode editar algum processo? (arrastar cartões, botões de acção) */
    private function canEditSomething(): bool
    {
        $user = Auth::user();

        return $user->hasAnyRole(RealEstateProcess::CLOSE_ROLES)
            || $user->hasAnyRole(['Consultant', 'RealEstateAgent'])
            || $user->hasAnyRole(RealEstateProcess::STRUCTURE_ROLES);
    }

    /**
     * Um papel de estrutura só navega pelos consultores da SUA estrutura —
     * doutra forma /consultor/{id} devolvia o nome de qualquer utilizador.
     */
    private function canBrowseConsultant(int $userId): bool
    {
        $user = Auth::user();
        if ($this->seesOnlyOwn()) {
            return false;
        }
        if ($user->hasAnyRole(RealEstateProcess::SEE_ALL_ROLES)) {
            return true;
        }

        // LF-100264: navegar é VER — a mesma equipa do scopeVisibleTo().
        return $user->getTeamViewScope()->pluck('id')->push($user->id)->contains($userId);
    }

    private function seesOnlyOwn(): bool
    {
        return Auth::user()->hasAnyRole(RealEstateProcess::OWN_ONLY_ROLES)
            && ! Auth::user()->hasAnyRole(RealEstateProcess::SEE_ALL_ROLES);
    }

    /** As constantes que o frontend recebe em vez de repetir. */
    private function constants(): array
    {
        return [
            'stages' => RealEstateProcess::STAGES,
            'terminalStages' => RealEstateProcess::TERMINAL_STAGES,
            'completedStages' => RealEstateProcess::COMPLETED_STAGES,
            'completedSlugs' => RealEstateProcess::COMPLETED_SLUGS,
            'stagesBehindGate' => RealEstateProcess::stagesBehindGate(),
            'gateStage' => RealEstateProcess::GATE_STAGE,
            'stagePendingSideMap' => RealEstateProcess::STAGE_TO_PENDING_SIDE,
            'priorities' => RealEstateProcess::PRIORITIES,
            'priorityLabels' => RealEstateProcess::PRIORITY_LABELS,
            'contractTypeLabels' => RealEstateProcess::CONTRACT_TYPE_LABELS,
            // LF-100242 — a etapa onde o avanço automático para.
            'autoAdvanceStopStage' => RealEstateStageAutoAdvance::STOP_STAGE,
            'listingTextSourceLabels' => RealEstateProcess::LISTING_TEXT_SOURCE_LABELS,
            // LF-100243 — o funil de anúncio e o vocabulário das campanhas e
            // dos flyers vive no servidor; o frontend recebe-o em vez de o
            // repetir (é o que evita duas listas a divergir).
            'advertisingStage' => RealEstateProcess::ADVERTISING_STAGE,
            'advertisedStages' => RealEstateProcess::ADVERTISED_STAGES,
            'advertisingExitReasons' => RealEstateProcess::ADVERTISING_EXIT_REASONS,
            'campaignChannels' => RealEstateCampaign::CHANNELS,
            'campaignChannelLabels' => RealEstateCampaign::CHANNEL_LABELS,
            'campaignStatusLabels' => RealEstateCampaign::STATUS_LABELS,
            'flyerTemplates' => RealEstateFlyer::TEMPLATES,
            'flyerTemplateLabels' => RealEstateFlyer::TEMPLATE_LABELS,
            'flyerTemplateDescriptions' => RealEstateFlyer::TEMPLATE_DESCRIPTIONS,
            'flyerTextFields' => RealEstateFlyer::TEXT_FIELDS,
            'flyerFieldMax' => RealEstateFlyer::FIELD_MAX,
            'flyerMaxSpecs' => RealEstateFlyer::MAX_SPECS,
            // LF-100460 — publicações para redes sociais.
            'socialPostFormats' => RealEstateSocialPost::FORMATS,
            'socialPostFormatLabels' => RealEstateSocialPost::FORMAT_LABELS,
            'socialPostTextFields' => RealEstateSocialPost::TEXT_FIELDS,
            'socialPostFieldMax' => RealEstateSocialPost::FIELD_MAX,
            'socialPostCaptionMax' => RealEstateSocialPost::CAPTION_MAX,
            // LF-100244 — o vocabulário das propostas, do CPCV e das duas vias
            // da análise de crédito vive no servidor, como o resto.
            'offerStatusLabels' => RealEstateOffer::STATUS_LABELS,
            'offerSourceLabels' => RealEstateOffer::SOURCE_LABELS,
            'creditStage' => RealEstateProcess::CREDIT_STAGE,
            'creditModes' => RealEstateProcess::CREDIT_MODES,
            'creditModeLabels' => RealEstateProcess::CREDIT_MODE_LABELS,
        ];
    }

    // ------------------------------------------------------------------- hub

    public function index(): Response
    {
        $this->checkAccess();
        $base = $this->scopedQuery();

        $stages = collect(RealEstateProcess::STAGES)->map(fn ($stage) => [
            'label' => $stage,
            'count' => (clone $base)->where('stage', $stage)->count(),
        ])->values();

        $priorities = collect(RealEstateProcess::PRIORITIES)->mapWithKeys(fn ($p) => [
            $p => (clone $base)->active()->where('priority', $p)->count(),
        ]);

        $completed = collect(RealEstateProcess::COMPLETED_SLUGS)->map(
            fn ($stage) => (clone $base)->where('stage', $stage)->count()
        );

        return Inertia::render('RealEstateProcesses/Index', [
            'stages' => $stages,
            'priorities' => $priorities,
            'completed' => $completed,
            'consultants' => $this->seesOnlyOwn() ? [] : $this->consultantGrouping($base, true),
            'showConsultants' => ! $this->seesOnlyOwn(),
            'constants' => $this->constants(),
        ]);
    }

    /**
     * «Por consultor»: o responsável (atribuído, senão criador), só com
     * processos activos — mesma atribuição que o crédito.
     */
    private function consultantGrouping($base, bool $withCount = false): array
    {
        $viewer = Auth::user();

        return (clone $base)
            ->active()
            ->with(['assignee', 'creator'])
            ->get()
            ->groupBy(fn ($p) => $p->assigned_user_id ?? $p->creator_id)
            ->map(function ($processes) use ($viewer, $withCount) {
                $person = $processes->first()->assignee ?? $processes->first()->creator;
                if (! $person) {
                    return null;
                }

                return array_filter([
                    'id' => $person->id,
                    'name' => $person->name,
                    'count' => $withCount ? $processes->count() : null,
                    'isMe' => (int) $person->id === (int) $viewer->id,
                ], fn ($v) => $v !== null);
            })
            ->filter()
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    private function sideMenuData(): array
    {
        $base = $this->scopedQuery();

        return [
            'stages' => collect(RealEstateProcess::STAGES)->map(fn ($stage) => [
                'label' => $stage,
                'count' => (clone $base)->where('stage', $stage)->count(),
            ])->values(),
            'completed' => collect(RealEstateProcess::COMPLETED_SLUGS)->map(
                fn ($stage) => (clone $base)->where('stage', $stage)->count()
            ),
            'consultants' => $this->seesOnlyOwn() ? [] : $this->consultantGrouping($base),
            'showConsultants' => ! $this->seesOnlyOwn(),
        ];
    }

    // ----------------------------------------------------------------- listas

    private function transformProcess(RealEstateProcess $p): array
    {
        $house = $p->house;

        return [
            'id' => $p->id,
            'number' => $p->number,
            'ownerName' => $p->owner_name,
            'ownerEmail' => $p->owner_email,
            'stage' => $p->stage,
            'priority' => $p->priority,
            'contractType' => $p->listing_contract_type,
            'issuedAt' => $p->issued_at?->toIso8601String(),
            'createdAt' => $p->created_at?->toIso8601String(),
            'escrituradoAt' => $p->escriturado_at?->toIso8601String(),
            'closedAt' => $p->closed_at?->toIso8601String(),
            'consultantName' => $p->responsibleConsultant()?->name,
            'consultantId' => $p->assigned_user_id ?? $p->creator_id,
            'pendingSide' => $p->effectivePendingSide(),
            'house' => $house ? [
                'id' => $house->id,
                'price' => $house->price !== null ? (float) $house->price : null,
                'location' => $house->location,
                'city' => $house->city,
                'propertyType' => $house->property_type,
                'area' => $house->area !== null ? (float) $house->area : null,
                'bedrooms' => $house->bedrooms,
                'bathrooms' => $house->bathrooms,
                'image' => $house->relationLoaded('images') ? $house->images->first()?->url : null,
            ] : null,
        ];
    }

    private function listPayload($query, Request $request): array
    {
        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('owner_name', 'like', "%{$search}%")
                    ->orWhere('owner_email', 'like', "%{$search}%")
                    ->orWhere('number', 'like', "%{$search}%")
                    ->orWhereHas('house', fn ($h) => $h->where('location', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('consultant_id') && $this->canBrowseConsultant((int) $request->consultant_id)) {
            $id = (int) $request->consultant_id;
            $query->where(fn ($q) => $q->where('assigned_user_id', $id)
                ->orWhere(fn ($s) => $s->whereNull('assigned_user_id')->where('creator_id', $id)));
        }

        if ($request->filled('priority') && in_array($request->priority, RealEstateProcess::PRIORITIES, true)) {
            $query->where('priority', $request->priority);
        }

        return $query->with(['house.images', 'assignee', 'creator'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($p) => $this->transformProcess($p))
            ->all();
    }

    private function renderList(string $mode, string $filter, string $title, array $processes, Request $request, array $extra = []): Response
    {
        return Inertia::render('RealEstateProcesses/List', array_merge([
            'mode' => $mode,
            'filter' => $filter,
            'title' => $title,
            'processes' => $processes,
            'sideMenu' => $this->sideMenuData(),
            // Quem só vê (Direção, Coordenador Administrativo) não recebe alvos
            // de arrastar que responderiam sempre 403.
            'canUseDragAndDrop' => $this->canEditSomething(),
            'canClose' => $this->canClose(),
            'constants' => $this->constants(),
            'activeFilters' => [
                'search' => $request->input('search'),
                'consultant' => ($request->filled('consultant_id') && $this->canBrowseConsultant((int) $request->consultant_id))
                    ? User::select('id', 'name')->find($request->consultant_id)
                    : null,
            ],
        ], $extra));
    }

    public function showByPriority(string $priority, Request $request): Response
    {
        $this->checkAccess();
        if (! in_array($priority, RealEstateProcess::PRIORITIES, true)) {
            abort(404);
        }

        $processes = $this->listPayload($this->scopedQuery()->active()->where('priority', $priority), $request);

        return $this->renderList('priority', $priority, RealEstateProcess::PRIORITY_LABELS[$priority], $processes, $request);
    }

    public function showByStage(string $stage, Request $request): Response
    {
        $this->checkAccess();
        $stage = urldecode($stage);
        if (! in_array($stage, RealEstateProcess::STAGES, true)) {
            abort(404);
        }

        $processes = $this->listPayload($this->scopedQuery()->where('stage', $stage), $request);

        return $this->renderList('stage', $stage, $stage, $processes, $request);
    }

    public function showCompleted(string $status, Request $request): Response
    {
        $this->checkAccess();
        $stage = RealEstateProcess::COMPLETED_SLUGS[$status] ?? null;
        if (! $stage) {
            abort(404);
        }

        $labels = [
            'escriturados' => 'Escriturados',
            'nao-qualificados' => 'Não Qualificados',
            'recusados' => 'Recusados',
            'expirados' => 'Expirados',
        ];

        $processes = $this->listPayload($this->scopedQuery()->where('stage', $stage), $request);

        return $this->renderList('completed', $status, $labels[$status], $processes, $request);
    }

    public function showByConsultant(int $userId, Request $request): Response
    {
        $this->checkAccess();
        if ($this->seesOnlyOwn()) {
            abort(403);
        }
        if (! $this->canBrowseConsultant($userId)) {
            abort(404);
        }

        $consultant = User::select('id', 'name')->findOrFail($userId);
        $query = $this->scopedQuery()->active()->where(fn ($q) => $q->where('assigned_user_id', $userId)
            ->orWhere(fn ($s) => $s->whereNull('assigned_user_id')->where('creator_id', $userId)));

        $processes = $this->listPayload($query, $request);

        return $this->renderList('consultant', (string) $userId, $consultant->name, $processes, $request);
    }

    /** Pesquisa global do hub: todos os processos visíveis que batem com o termo. */
    public function search(Request $request): Response
    {
        $this->checkAccess();
        $processes = $this->listPayload($this->scopedQuery(), $request);

        return $this->renderList('search', (string) $request->input('search', ''), 'Pesquisa', $processes, $request);
    }

    // ---------------------------------------------------------------- criação

    /**
     * Em nome de quem se pode criar: os papéis de gestão escolhem um consultor
     * (o seu, ou qualquer um para quem vê tudo); o consultor cria em nome próprio.
     */
    private function assignableUsers(): array
    {
        $user = Auth::user();

        if ($user->hasAnyRole(RealEstateProcess::SEE_ALL_ROLES)) {
            return User::role(array_merge(RealEstateProcess::OWN_ONLY_ROLES, RealEstateProcess::STRUCTURE_ROLES))
                ->where('id', '!=', $user->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->toArray();
        }

        if ($user->hasAnyRole(RealEstateProcess::STRUCTURE_ROLES)) {
            $ids = $user->getTeamMembers()->pluck('id')->all();

            return $ids
                ? User::whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'email'])->toArray()
                : [];
        }

        return [];
    }

    /**
     * Que imóveis se podem ligar a um processo novo (H2 da revisão): nunca um
     * imóvel com processo activo (um processo por imóvel), e — para quem só vê
     * os seus / a sua estrutura — só os seus (agent_id) ou os ainda não
     * publicados SEM dono (LF-100348). Quem vê tudo liga qualquer um. A mesma regra serve a lista
     * do formulário e a validação do store(), para não haver dois critérios.
     */
    private function attachableHousesQuery()
    {
        $user = Auth::user();
        $activeHouseIds = RealEstateProcess::active()->whereNotNull('house_id')->pluck('house_id');

        $query = House::query()->whereNotIn('id', $activeHouseIds);

        if ($user->hasAnyRole(RealEstateProcess::SEE_ALL_ROLES)) {
            return $query;
        }

        $ownerIds = $user->hasAnyRole(RealEstateProcess::STRUCTURE_ROLES)
            ? $user->getTeamMembers()->pluck('id')->push($user->id)->all()
            : [$user->id];

        // LF-100348: «por publicar» só vale para um imóvel SEM dono. A casa
        // não aprovada de outro agente ficava ligável, e o processo dava a
        // quem a ligou a edição e as fotografias dela.
        return $query->where(function ($q) use ($ownerIds) {
            $q->whereIn('agent_id', $ownerIds)
                ->orWhere(fn ($free) => $free->whereNull('agent_id')->where('status', '!=', 'approved'));
        });
    }

    public function create(): Response
    {
        $this->checkAccess();

        // Imóveis já registados que este utilizador pode ligar a um processo —
        // para a opção «a partir de um imóvel existente» (decisão 06/09).
        $houses = $this->attachableHousesQuery()
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'title', 'location', 'city', 'property_type', 'price', 'area', 'bedrooms', 'bathrooms'])
            ->map(fn ($h) => [
                'id' => $h->id,
                'label' => trim(($h->property_type ? $h->property_type . ' — ' : '') . $h->location . ($h->city ? ', ' . $h->city : '')),
                'price' => (float) $h->price,
            ])
            ->values();

        return Inertia::render('RealEstateProcesses/Create', [
            'users' => $this->assignableUsers(),
            'houses' => $houses,
            'constants' => $this->constants(),
        ]);
    }

    public function store(Request $request)
    {
        $this->checkAccess();
        $user = Auth::user();

        $request->merge(['owner_email' => $request->owner_email ? Str::lower(trim($request->owner_email)) : null]);

        $validated = $request->validate([
            'owner_name' => 'required|string|max:255',
            'owner_email' => 'nullable|email|max:255',
            'owner_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s-]{7,20}$/'],
            'owner_nif' => 'nullable|digits:9',
            'priority' => 'nullable|in:' . implode(',', RealEstateProcess::PRIORITIES),
            'creator_id' => 'nullable|integer|exists:users,id',
            'house_mode' => 'required|in:existing,new',
            'house_id' => 'required_if:house_mode,existing|nullable|integer|exists:houses,id',
            'house.location' => 'required_if:house_mode,new|nullable|string|max:255',
            'house.city' => 'required_if:house_mode,new|nullable|string|max:255',
            'house.district' => 'nullable|string|max:255',
            'house.postal_code' => 'nullable|string|max:20',
            'house.property_type' => 'required_if:house_mode,new|nullable|string|max:255',
            'house.price' => 'required_if:house_mode,new|nullable|numeric|min:0|max:999999999.99',
            'house.area' => 'required_if:house_mode,new|nullable|numeric|min:0|max:999999.99',
            'house.bedrooms' => 'nullable|integer|min:0|max:50',
            'house.bathrooms' => 'nullable|integer|min:0|max:50',
            'house.listing_type' => 'nullable|in:buy,rent',
            'house.description' => 'nullable|string|max:5000',
            'notes' => 'nullable|string|max:5000',
        ], [
            'owner_name.required' => 'O nome do proprietário é obrigatório.',
            'owner_email.email' => 'O email do proprietário deve ser um endereço válido.',
            'owner_phone.regex' => 'O contacto deve ter entre 7 e 20 caracteres (números, espaços, hífens ou +).',
            'owner_nif.digits' => 'O NIF deve ter 9 dígitos.',
            'house_id.required_if' => 'Escolhe o imóvel.',
            'house.location.required_if' => 'A morada do imóvel é obrigatória.',
            'house.city.required_if' => 'A localidade do imóvel é obrigatória.',
            'house.property_type.required_if' => 'A tipologia do imóvel é obrigatória.',
            'house.price.required_if' => 'O preço do imóvel é obrigatório.',
            'house.area.required_if' => 'A área bruta do imóvel é obrigatória.',
        ]);

        // O imóvel existente tem de ser um que este utilizador possa ligar: sem
        // processo activo e seu / da sua estrutura / por publicar (ver
        // attachableHousesQuery). Antes, qualquer id de `houses` servia — e o
        // processo dava escrita sobre o anúncio de outro agente.
        if ($validated['house_mode'] === 'existing'
            && ! $this->attachableHousesQuery()->whereKey($validated['house_id'])->exists()) {
            throw ValidationException::withMessages([
                'house_id' => 'Este imóvel não pode ser ligado a um processo novo: já tem um processo ativo ou não é teu (nem da tua estrutura).',
            ]);
        }

        // Em nome de quem — só entre os que este utilizador pode escolher.
        $creatorId = $user->id;
        if (! empty($validated['creator_id'])) {
            $allowed = collect($this->assignableUsers())->pluck('id')->map(fn ($id) => (int) $id);
            if ($allowed->contains((int) $validated['creator_id'])) {
                $creatorId = (int) $validated['creator_id'];
            }
        }
        $assignee = User::find($creatorId);

        try {
            $process = DB::transaction(function () use ($validated, $user, $creatorId, $assignee) {
                if ($validated['house_mode'] === 'existing') {
                    $house = House::findOrFail($validated['house_id']);
                } else {
                    $h = $validated['house'];
                    // O imóvel nasce fora do site público: pendente e inactivo,
                    // como os que um RealEstateAgent regista em /admin/imoveis.
                    // A publicação é a etapa «Anúncio do Imóvel» (F3, Q9).
                    $house = House::create([
                        'listing_type' => $h['listing_type'] ?? 'buy',
                        'location' => $h['location'],
                        'city' => $h['city'],
                        'district' => $h['district'] ?? null,
                        'property_type' => $h['property_type'],
                        'price' => $h['price'],
                        'area' => $h['area'],
                        'bedrooms' => (int) ($h['bedrooms'] ?? 0),
                        'bathrooms' => (int) ($h['bathrooms'] ?? 0),
                        'description' => $h['description'] ?? null,
                        'location_description' => ! empty($h['postal_code']) ? 'Código-postal: ' . $h['postal_code'] : null,
                        'agent_id' => $creatorId,
                        'agent_name' => $assignee?->name,
                        'status' => 'pending',
                        'is_active' => false,
                    ]);
                }

                $process = RealEstateProcess::create([
                    'owner_name' => $validated['owner_name'],
                    'owner_email' => $validated['owner_email'] ?? null,
                    'owner_phone' => $validated['owner_phone'] ?? null,
                    'owner_nif' => $validated['owner_nif'] ?? null,
                    'priority' => $validated['priority'] ?? 'media',
                    'stage' => 'Novo',
                    'house_id' => $house->id,
                    'creator_id' => $user->id,
                    'assigned_user_id' => $creatorId,
                    'supervisor_id' => $assignee?->supervisor_id,
                    'issued_at' => now(),
                ]);

                RealEstateProcessStageHistory::create([
                    'real_estate_process_id' => $process->id,
                    'user_id' => $user->id,
                    'from_stage' => null,
                    'to_stage' => 'Novo',
                    'description' => 'Processo criado' . ($creatorId !== $user->id ? ' em nome de ' . $assignee?->name : ''),
                ]);

                if (! empty($validated['notes'])) {
                    RealEstateProcessNote::create([
                        'real_estate_process_id' => $process->id,
                        'user_id' => $user->id,
                        'note' => $validated['notes'],
                    ]);
                }

                return $process;
            });
        } catch (\Throwable $e) {
            Log::error('RealEstateProcessController store error: ' . $e->getMessage(), ['exception' => $e]);

            return redirect()->back()->withErrors(['error' => 'Ocorreu um erro ao criar o processo. Por favor, tenta novamente.']);
        }

        return redirect()->route('real-estate.process.detail', ['id' => $process->id])
            ->with('success', 'Processo criado com sucesso!');
    }

    // ---------------------------------------------------------------- detalhe

    private static function roleCode(?User $user): string
    {
        return match ($user?->getRoleNames()->first()) {
            'CEO' => 'CEO',
            'RealEstateManager' => 'GI',
            'Consultant', 'RealEstateAgent' => 'CO',
            'TeamDirector' => 'DE',
            'JuniorDistrictDirector' => 'DDJ',
            default => mb_strtoupper(mb_substr($user?->name ?? '?', 0, 2)),
        };
    }

    private function personCard(?User $user): ?array
    {
        if (! $user) {
            return null;
        }
        $role = Role::where('name', $user->getRoleNames()->first())->first();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone_number,
            'role' => $role?->display_name,
        ];
    }

    private function rgpdPayload(RealEstateProcess $process): array
    {
        $consent = $process->activeRgpdConsent();
        if (! $consent) {
            return ['status' => 'missing', 'proof' => null];
        }

        $status = match (true) {
            $consent->rejected_at !== null => 'rejected',
            $consent->signed_at !== null => 'signed',
            $consent->sent_at === null => 'email_invalid',
            default => 'pending',
        };

        return [
            'status' => $status,
            'sent_at_formatted' => $consent->sent_at?->format('d-m-Y H:i'),
            'signed_at_formatted' => $consent->signed_at?->format('d-m-Y H:i:s'),
            'rejected_at_formatted' => $consent->rejected_at?->format('d-m-Y H:i'),
            'rejected_explicit' => $consent->rejected_at !== null && $consent->rejected_ip !== null,
            'public_url' => $consent->isPending() ? $consent->publicUrl() : null,
            'proof' => $consent->signed_at ? [
                'client_name' => $consent->client_name,
                'client_email' => $consent->client_email,
                'client_nif' => $consent->client_nif,
                'client_phone' => $consent->client_phone,
                'process_number' => $process->number,
                'property_label' => $process->house?->location,
                'consultant_name' => $consent->consultant?->name,
                'signed_at_formatted' => $consent->signed_at->format('d-m-Y H:i:s'),
                'marketing_consent' => $consent->marketing_consent,
            ] : null,
        ];
    }

    private function contractPayload(RealEstateProcess $process): array
    {
        $doc = $process->listingContractDocument;

        return [
            'type' => $process->listing_contract_type,
            'type_label' => RealEstateProcess::CONTRACT_TYPE_LABELS[$process->listing_contract_type] ?? null,
            'starts_at' => $process->listing_contract_starts_at?->toDateString(),
            'ends_at' => $process->listing_contract_ends_at?->toDateString(),
            'commission_pct' => $process->listing_commission_pct !== null ? (float) $process->listing_commission_pct : null,
            'registered_at_formatted' => $process->listing_contract_registered_at?->format('d-m-Y H:i:s'),
            'registered_by' => $process->listingContractRegistrar?->name,
            'document' => $doc ? [
                'id' => $doc->id,
                'name' => $doc->name,
                'url' => route('documents.view', ['id' => $doc->id]),
                'uploaded_by' => $doc->creator?->name,
                'uploaded_at_formatted' => $doc->created_at?->format('d-m-Y H:i:s'),
                // Sent by the owner through the link (no account, so no
                // creator): the line says who validated it instead of «—».
                'from_owner' => $doc->created_by === null,
            ] : null,
            'complete' => $process->hasListingContract(),
            // The prepared contract the owner downloads and signs.
            'draft' => ($draft = $process->listingContractDraftDocument) ? [
                'id' => $draft->id,
                'name' => $draft->name,
                'url' => route('documents.view', ['id' => $draft->id]),
            ] : null,
            // O pedido por link, quando existe. `awaiting` é o que o detalhe
            // destaca: chegou ficheiro do proprietário e ninguém o validou.
            'request' => $this->contractRequestPayload($process),
            // What is still missing for the link request to go out — shown only
            // when there is something to act on: RGPD signed, contract not yet
            // registered and no request already out. Before the signature it
            // stays null, so the page does not talk about the contract early.
            'request_block_reason' => $process->rgpdSigned()
                && ! $process->hasListingContract()
                && ! RealEstateListingContractRequest::activeFor($process)
                    ? RealEstateListingContractRequest::blockReason($process)
                    : null,
        ];
    }

    /** O pedido do contrato feito ao proprietário por link, ou null. */
    private function contractRequestPayload(RealEstateProcess $process): ?array
    {
        $contractRequest = RealEstateListingContractRequest::activeFor($process);

        if (! $contractRequest) {
            return null;
        }

        $doc = $contractRequest->document;

        return [
            'sent_at_formatted' => $contractRequest->sent_at?->format('d-m-Y H:i:s'),
            // sent_at a null com pedido criado significa que o email NÃO saiu.
            'email_failed' => $contractRequest->sent_at === null,
            'awaiting' => $contractRequest->awaitsValidation(),
            'uploaded_at_formatted' => $contractRequest->uploaded_at?->format('d-m-Y H:i:s'),
            'document' => $doc ? [
                'id' => $doc->id,
                'name' => $doc->name,
                'url' => route('documents.view', ['id' => $doc->id]),
            ] : null,
        ];
    }

    public function showDetail($id): Response
    {
        $this->checkAccess();

        $process = $this->scopedQuery()
            ->with([
                'house.images', 'creator.supervisor', 'assignee.supervisor', 'supervisor',
                'listingContractDocument.creator', 'listingContractDraftDocument', 'listingContractRegistrar',
                'marketingTextAuthor', 'marketingDocuments.creator',
                // LF-1482 — documentos dos intervenientes.
                'clientDocuments.creator',
                // LF-100243 — anúncio, campanhas (com as leads do Centro de
                // Leads) e flyers.
                // `campaigns.leads` de propósito NÃO vai aqui: as leads são
                // lidas com o escopo de visibilidade do Centro de Leads dentro
                // do campaignsPayload. Carregá-las aqui sem escopo e filtrar
                // depois era a maneira de a regra se perder numa refactorização.
                'campaigns.creator', 'flyers.heroImage', 'flyers.creator', 'flyers.editor',
                'socialPosts.heroImage', 'socialPosts.creator', 'socialPosts.editor',
                // LF-100244 — propostas, CPCV e a ligação ao crédito.
                'offers.registrar', 'offerLinks.creator',
                'cpcv.signedDocument', 'cpcv.signedRegistrar', 'cpcv.author',
                // `creditProposal.proposalDetails` NÃO entra: essa relação
                // resolve-se por `business_sector_id` e devolve null num
                // contexto de consulta, o que rebenta o eager load. O capital
                // é lido por consulta explícita no RealEstateCreditHandoff.
                'creditProposal.creditManager', 'creditHandoffBy',
                'creditApprovalDocument',
                // .roles: os autores das notas passam por getRoleNames() e a
                // guarda de lazy loading (fora de produção) não perdoa.
                'notes.user.roles', 'stageHistories.user', 'reminderLogs.sender',
            ])
            ->findOrFail($id);

        $consultant = $process->responsibleConsultant();
        // Superior hierárquico: o guardado na criação; se entretanto mudou, o
        // supervisor actual do consultor responsável.
        $supervisor = $process->supervisor ?? $consultant?->supervisor;

        $house = $process->house;
        $next = $process->nextReminderAt();

        // Um processo já para lá do portão que volta a ter motivo de bloqueio
        // (contrato apagado à mão, consentimento retirado) não tem quem o avise;
        // fica pelo menos no log.
        if (RealEstateProcess::stageRequiresGate($process->stage) && ($blocked = $process->gateBlockReason())) {
            Log::warning('Processo de imobiliário para lá do portão com o portão fechado', [
                'process_id' => $process->id,
                'stage' => $process->stage,
                'reason' => $blocked,
            ]);
        }

        return Inertia::render('RealEstateProcesses/Detail', [
            // LF-100389 — conversa WhatsApp da equipa de Imobiliário (null com a
            // flag desligada).
            'teamWhatsApp' => \App\Services\TeamWhatsApp\TeamWhatsApp::panelForRealEstate(Auth::user(), $process, $this->canMessageClient($process)),
            'process' => [
                'id' => $process->id,
                'number' => $process->number,
                'stage' => $process->stage,
                'priority' => $process->priority,
                'pending_side' => $process->effectivePendingSide(),
                'pending_side_manual' => (bool) $process->pending_side_manual,
                'is_completed' => $process->isCompleted(),
                'issued_at_formatted' => $process->issued_at?->format('d-m-Y'),
                'created_at_formatted' => $process->created_at?->format('d-m-Y H:i'),
                'closed_at_formatted' => $process->closed_at?->format('d-m-Y H:i'),
                'owner' => [
                    'name' => $process->owner_name,
                    'email' => $process->owner_email,
                    'phone' => $process->owner_phone,
                    'nif' => $process->owner_nif,
                ],
                'house' => $house ? [
                    'id' => $house->id,
                    'title' => $house->title,
                    'location' => $house->location,
                    'city' => $house->city,
                    'district' => $house->district,
                    'property_type' => $house->property_type,
                    'price' => $house->price !== null ? (float) $house->price : null,
                    'area' => $house->area !== null ? (float) $house->area : null,
                    'bedrooms' => $house->bedrooms,
                    'bathrooms' => $house->bathrooms,
                    'listing_type' => $house->listing_type,
                    'description' => $house->description,
                    'images' => $house->images->map(fn ($i) => $i->url)->values(),
                ] : null,
                'consultant' => $this->personCard($consultant),
                // LF-289 — DE e DDJ da cadeia do responsável, sob o cartão do
                // superior (mesmo público; o imobiliário não tem pagamentos).
                'supervisor' => $supervisor
                    ? $this->personCard($supervisor) + $this->resolveStructureHeads($consultant)
                    : null,
                'rgpd' => $this->rgpdPayload($process),
                'contract' => $this->contractPayload($process),
                'gate_block_reason' => $process->gateBlockReason(),
                // LF-100242 — checklist de documentos do imóvel, marketing e
                // estado do avanço automático.
                // `array_replace` e NÃO `+`: a união de arrays guarda o operando
                // da ESQUERDA, por isso `$row + ['document' => …]` descartava em
                // silêncio o `url` acrescentado — a linha da checklist mostrava
                // «Ver» sem destino nenhum. Apanhado na validação em Chrome.
                'property_documents' => $process->propertyDocumentChecklist()
                    ->map(fn (array $row) => array_replace($row, [
                        'document' => $row['document'] ? array_replace($row['document'], [
                            'url' => route('documents.view', ['id' => $row['document']['id']]),
                        ]) : null,
                        'files' => array_map(fn (array $f) => array_replace($f, [
                            'url' => route('documents.view', ['id' => $f['id']]),
                        ]), $row['files']),
                    ]))->values(),
                // LF-100383 — where the round stands (closing button) and what
                // was last sent back to the owner.
                'property_documents_round' => array_replace($process->propertyDocumentsValidationSummary(), [
                    'approved_at_formatted' => $process->property_docs_approved_at?->format('d-m-Y H:i'),
                    // Only while the devolution is unanswered — once the owner
                    // submits again it is history (same rule as his page).
                    'return_open' => $returnOpen = $process->propertyDocumentsReturnOpen(),
                    'returned_at_formatted' => $returnOpen ? $process->property_docs_returned_at?->format('d-m-Y H:i') : null,
                    'return_note' => $returnOpen ? $process->property_docs_return_note : null,
                    // «Invalidar» only until «Marketing do Imóvel» (see invalidatePropertyDocument).
                    'can_invalidate' => in_array($process->stage, [RealEstatePropertyDocsRequest::STAGE, 'Marketing do Imóvel'], true),
                    'can_return' => $process->stage === RealEstatePropertyDocsRequest::STAGE,
                    'can_conclude' => $process->canConcludePropertyDocuments(),
                    'request_sent' => RealEstatePropertyDocsRequest::activeFor($process)?->sent_at !== null,
                ]),
                // The link that asks the owner for the documents (23/09/2026).
                'property_documents_request' => ($docsRequest = RealEstatePropertyDocsRequest::activeFor($process)) ? [
                    'sent_at_formatted' => $docsRequest->sent_at?->format('d-m-Y H:i'),
                    'email_failed' => $docsRequest->sent_at === null,
                    'public_url' => $docsRequest->acceptsUploads() ? $docsRequest->publicUrl() : null,
                ] : null,
                'property_documents_awaiting_review' => $process->propertyDocumentsAwaitingReview(),
                'property_documents_complete' => $process->propertyDocumentsComplete(),
                'property_documents_missing' => $process->propertyDocumentsMissingCount(),
                // M2 — o aviso «lista inicial, a confirmar» cala-se assim que a
                // L&F editar a lista.
                'property_documents_initial_list' => \App\Models\PropertyChecklistConfirmation::shouldWarnInitialList(),
                // LF-1482 — documentos dos intervenientes e o checklist da etapa Novo.
                'client_documents' => $this->clientDocumentsPayload($process),
                'marketing' => $this->marketingPayload($process),
                // LF-100243 — o anúncio no site público, as campanhas em
                // registo manual e os flyers.
                'advertising' => $this->advertisingPayload($process),
                'campaigns' => $this->campaignsPayload($process),
                // Cada bloco diz por palavras suas porque é que está fechado.
                'campaigns_locked_reason' => $this->gateLockedReason($process, 'As campanhas deste imóvel só abrem'),
                // The date pickers cannot go before the process existed.
                'campaigns_min_date' => $this->campaignMinDate($process),
                'flyers' => $this->flyersPayload($process),
                // LF-100244 — propostas de compra, CPCV e análise de crédito.
                'offers' => $this->offersPayload($process),
                'cpcv' => $this->cpcvPayload($process),
                'credit' => $this->creditPayload($process),
                'flyers_locked_reason' => $this->gateLockedReason($process, 'Os flyers deste imóvel só abrem'),
                // LF-100460 — publicações para redes sociais (imagem + legenda).
                'social_posts' => $this->socialPostsPayload($process),
                'social_posts_locked_reason' => $this->gateLockedReason($process, 'As publicações deste imóvel só abrem'),
                'auto_advance' => [
                    'enabled' => (bool) $process->auto_advance_enabled,
                    'stop_stage' => RealEstateStageAutoAdvance::STOP_STAGE,
                    'pending_reason' => RealEstateStageAutoAdvance::pendingReason($process),
                    // LF-100385 — the «CPCV» confirmation says the process goes
                    // straight on to «Processo em Análise de Crédito».
                    'credit_handed_off' => $process->creditHandedOffInternally(),
                ],
                'notes' => $process->notes->map(fn ($n) => [
                    'id' => $n->id,
                    'note' => $n->note,
                    'created_at' => $n->created_at->toISOString(),
                    'created_at_formatted' => $n->created_at->format('d-m-Y H:i'),
                    'user' => [
                        'id' => $n->user?->id,
                        'name' => $n->user?->name ?? 'Utilizador removido',
                        'role_code' => self::roleCode($n->user),
                    ],
                ])->values(),
                'stage_history' => $process->stageHistories->map(fn ($h) => [
                    'id' => $h->id,
                    'from' => $h->from_stage,
                    'to' => $h->to_stage,
                    'description' => $h->description,
                    // LF-100242 — o histórico distingue quem mexeu: pessoa ou
                    // automatismo. É isto que torna o funil depurável.
                    'automatic' => $h->isAutomatic(),
                    // Sem utilizador é o proprietário na página pública (o
                    // RgpdConsentController grava user_id = null) — não o consultor.
                    'user' => $h->isAutomatic()
                        ? 'Automático'
                        : ($h->user?->name ?? ($h->user_id === null ? 'Proprietário (página pública)' : '—')),
                    'at_formatted' => $h->created_at->format('d-m-Y H:i'),
                ])->values(),
                'reminders' => [
                    'enabled' => (bool) $process->reminders_enabled,
                    'time' => $process->reminder_time ?: RealEstateProcess::DEFAULT_REMINDER_TIME,
                    'due' => $process->ownerRemindersDue(),
                    // What the owner has to do right now. Empty means there is
                    // nothing to remind him of, so the manual send is refused.
                    'owner_pending_items' => $process->ownerPendingItems(),
                    'next_at_formatted' => $next?->format('d-m-Y'),
                    'next_time_formatted' => $next?->format('H:i:s'),
                    'history' => $process->reminderLogs->map(fn ($l) => [
                        'id' => $l->id,
                        'kind' => $l->kind,
                        'subject' => $l->subject,
                        'recipient' => $l->recipient_email,
                        'sent_by' => $l->sender?->name,
                        'sent_at_formatted' => $l->sent_at->setTimezone(RealEstateProcess::OFFICE_TIMEZONE)->format('d/m/Y \à\s H\hi'),
                    ])->values(),
                ],
            ],
            'permissions' => $this->permissionsFor($process),
            'sideMenu' => $this->sideMenuData(),
            'constants' => $this->constants(),
        ]);
    }

    // ------------------------------------------------ prioridade / etapa / lado

    public function updatePriority(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate([
            'priority' => 'required|in:' . implode(',', RealEstateProcess::PRIORITIES),
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'priority')) {
            abort(403, 'Não tens permissão para alterar a prioridade deste processo.');
        }

        $process->priority = $validated['priority'];
        $process->save();

        return $request->header('X-Inertia')
            ? redirect()->back()
            : response()->json(['success' => true]);
    }

    /**
     * Mudança de etapa — o mesmo endpoint serve o arrastar do cartão e o
     * «GUARDAR» do detalhe. Regras, por ordem: permissão; terminais só para
     * quem fecha; portão F2 (RGPD + contrato) para tudo depois de «Angariação
     * do Imóvel»; histórico com quem/quando; pendência automática pelo hook.
     */
    public function updateStage(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate([
            'stage' => ['required', 'string', 'in:' . implode(',', RealEstateProcess::allStages())],
            'notes' => 'nullable|string|max:1000',
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'stage')) {
            abort(403, 'Não tens permissão para alterar a etapa deste processo.');
        }

        $old = $process->stage;
        $new = $validated['stage'];

        if ($old === $new) {
            return $request->header('X-Inertia') ? redirect()->back() : response()->json(['success' => true]);
        }

        if (RealEstateProcess::isCompletedStage($new) && ! $this->canClose()) {
            abort(403, 'Apenas o Gestor(a) de Imobiliário e o CEO podem fechar um processo.');
        }

        if (RealEstateProcess::stageRequiresGate($new) && ($reason = $process->gateBlockReason())) {
            throw ValidationException::withMessages(['stage' => $reason]);
        }

        // LF-1502 (revisão do #830): entrar no «Anúncio do Imóvel» publica uma
        // casa nunca revista. Sem o Certificado Energético (ou a exceção da
        // gestão) a etapa recusa-se com a frase, em vez de avançar com a casa
        // fora do site sem ninguém saber porquê.
        if (RealEstateProcess::stageAdvertises($new) && ! RealEstateProcess::stageAdvertises($old)
            && $process->resolvedHouse()?->advertisingNeedsEnergyCertificate()) {
            throw ValidationException::withMessages(['stage' => House::ENERGY_CERTIFICATE_STAGE_REFUSAL]);
        }

        // LF-100242 — recuar a etapa à mão desliga o avanço automático DESTE
        // processo. Sem isto, o acontecimento que já aconteceu (por exemplo a
        // checklist completa) empurrava-o outra vez para a frente no instante
        // seguinte, e quem recuou não conseguia lá chegar. Quem recua tem uma
        // razão; volta a ligar-se no detalhe, num clique.
        $wentBackwards = self::isBackwardsMove($old, $new);
        $housePublished = false;

        DB::transaction(function () use ($process, $old, $new, $validated, $wentBackwards, &$housePublished) {
            // Reabrir um processo que o proprietário recusou: o consentimento
            // recusado deixa de contar, senão nunca mais se podia pedir outro e
            // o portão ficava fechado para sempre (M2 da revisão).
            if (RealEstateProcess::isCompletedStage($old) && ! RealEstateProcess::isCompletedStage($new)) {
                RealEstateRgpdConsent::supersedeRejectedFor($process);
            }

            if ($new === 'Escriturado') {
                $process->escriturado_at = now();
            } elseif ($old === 'Escriturado') {
                $process->escriturado_at = null;
            }
            $process->closed_at = RealEstateProcess::isCompletedStage($new) ? now() : null;
            $process->stage = $new;
            if ($wentBackwards) {
                $process->auto_advance_enabled = false;
            }
            $process->save();

            RealEstateProcessStageHistory::create([
                'real_estate_process_id' => $process->id,
                'user_id' => Auth::id(),
                'from_stage' => $old,
                'to_stage' => $new,
                'trigger_type' => RealEstateStageAutoAdvance::TRIGGER_MANUAL,
                'description' => $validated['notes'] ?? null,
            ]);

            // LF-100243 — entering «Anúncio do Imóvel» publishes a house that
            // was never reviewed (see House::approveForAdvertising).
            if (RealEstateProcess::stageAdvertises($new) && ! RealEstateProcess::stageAdvertises($old)) {
                $housePublished = (bool) $process->resolvedHouse()?->approveForAdvertising();
            }
        });

        // Entering the documents stage by hand asks the owner for them, as
        // the automatism does (RealEstateStageAutoAdvance::applyAdvance).
        if ($new === RealEstatePropertyDocsRequest::STAGE) {
            RealEstatePropertyDocsRequest::dispatchIfNotSent($process->fresh(), Auth::id());
        }

        // Avanço manual para a frente: se os acontecimentos seguintes já
        // aconteceram, o funil continua sozinho até à paragem.
        $auto = $wentBackwards ? [] : RealEstateStageAutoAdvance::evaluate($process);

        $message = 'Etapa atualizada.';
        if ($wentBackwards) {
            $message = 'Etapa atualizada. O avanço automático deste processo ficou desligado — volta a ligá-lo quando quiseres.';
        } elseif ($auto) {
            $message = 'Etapa atualizada. O processo avançou sozinho até «' . end($auto) . '».';
        }
        if ($housePublished) {
            $message .= ' O imóvel foi aprovado e publicado no site.';
        }

        if ($request->header('X-Inertia')) {
            return redirect()->back()->with('success', $message);
        }

        return response()->json(['success' => true, 'stage' => $process->stage, 'auto_advanced_to' => $auto ? end($auto) : null]);
    }

    /**
     * Recuar = ir para uma etapa ANTERIOR do funil. Fechar (terminais) não é
     * recuar, e reabrir um processo fechado também não — nesses casos o
     * automatismo fica como estava.
     */
    private static function isBackwardsMove(?string $from, string $to): bool
    {
        $fromIndex = array_search($from, RealEstateProcess::STAGES, true);
        $toIndex = array_search($to, RealEstateProcess::STAGES, true);

        return $fromIndex !== false && $toIndex !== false && $toIndex < $fromIndex;
    }

    /** Liga/desliga o avanço automático de um processo (saída de emergência). */
    public function updateAutoAdvance(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate(['auto_advance_enabled' => 'required|boolean']);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'auto_advance')) {
            abort(403, 'Não tens permissão para alterar o avanço automático deste processo.');
        }

        $process->auto_advance_enabled = (bool) $validated['auto_advance_enabled'];
        $process->save();

        $moved = $process->auto_advance_enabled ? RealEstateStageAutoAdvance::evaluate($process) : [];

        return redirect()->back()->with('success', $process->auto_advance_enabled
            ? ($moved
                ? 'Avanço automático ligado. O processo avançou até «' . end($moved) . '».'
                : 'Avanço automático ligado.')
            : 'Avanço automático desligado — as etapas passam a mudar só à mão.');
    }

    public function updatePendingSide(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate([
            'pending_side' => 'required|in:' . implode(',', array_merge(RealEstateProcess::PENDING_SIDES, ['Auto'])),
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'pending_side')) {
            abort(403, 'Não tens permissão para alterar a pendência deste processo.');
        }

        if ($validated['pending_side'] === 'Auto') {
            $process->pending_side_manual = false;
            $auto = RealEstateProcess::pendingSideForStage($process->stage);
            if ($auto !== null) {
                $process->pending_side = $auto;
            }
        } else {
            $process->pending_side = $validated['pending_side'];
            $process->pending_side_manual = true;
        }
        $process->save();

        return $request->header('X-Inertia') ? redirect()->back() : response()->json(['success' => true]);
    }

    // ------------------------------------------------- proprietário / imóvel

    public function updateOwner(Request $request, $id)
    {
        $this->checkAccess();
        $request->merge(['owner_email' => $request->owner_email ? Str::lower(trim($request->owner_email)) : null]);
        $validated = $request->validate([
            'owner_name' => 'required|string|max:255',
            'owner_email' => 'nullable|email|max:255',
            'owner_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s-]{7,20}$/'],
            'owner_nif' => 'nullable|digits:9',
        ], [
            'owner_name.required' => 'O nome do proprietário é obrigatório.',
            'owner_email.email' => 'O email do proprietário deve ser um endereço válido.',
            'owner_nif.digits' => 'O NIF deve ter 9 dígitos.',
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'owner')) {
            abort(403);
        }

        [$linksChanged, $previousEmail, $process, $consent] = DB::transaction(function () use ($id, $validated) {
            RealEstateProcess::whereKey($id)->lockForUpdate()->firstOrFail();
            $process = $this->findVisible($id);
            if (! $this->canEdit($process, 'owner')) {
                abort(403);
            }
            $previousEmail = $process->owner_email;
            $normaliseEmail = fn (?string $email) => mb_strtolower(trim((string) $email));
            $rotate = $normaliseEmail($validated['owner_email'] ?? null) !== $normaliseEmail($previousEmail);
            $process->fill($validated)->save();
            $consent = null;
            if ($rotate) {
                RealEstateRgpdConsent::supersedePendingFor($process);
                $consent = $process->rotateOwnerLinks($previousEmail);
            }

            return [$rotate, $previousEmail, $process, $consent];
        });

        // Email novo com pedido RGPD pendente: o link antigo deixa de contar e
        // o consultor reenvia de propósito (como no crédito, superseded_at).
        if ($linksChanged) {
            // The email and every revocation are committed before a notice can leave.
            $reissue = match (true) {
                ! $consent => null,
                blank($process->owner_email) => 'no_address',
                default => match ($consent->sendLinkReissuedEmail($process->owner_email)) {
                    true => 'sent', false => 'failed', null => null,
                },
            };
            $sentNote = $reissue === 'sent' ? ' O novo link para consultar ou retirar o consentimento foi enviado para o novo endereço.' : '';

            return match (true) {
                $reissue === 'failed' => redirect()->back()->with('warning', 'Dados do proprietário guardados e links anteriores desativados, mas o email com o novo link de retirada do RGPD não saiu: o proprietário não tem esse link até ao próximo email do processo. Verifique as Definições de Email e avise o proprietário.'),
                $reissue === 'no_address' => redirect()->back()->with('warning', 'Dados do proprietário guardados e links anteriores desativados. O processo ficou sem email do proprietário, por isso o novo link de retirada do RGPD não foi enviado. Preencha o email: o link segue quando o guardar.'),
                blank($process->owner_email) => redirect()->back()->with('success', 'Dados do proprietário guardados. Como o email foi removido, os links enviados para o endereço anterior deixaram de funcionar. Preencha o email do proprietário antes de reenviar pedidos.'),
                blank($previousEmail) => redirect()->back()->with('success', 'Dados do proprietário guardados.' . $sentNote),
                default => redirect()->back()->with('success', 'Dados do proprietário guardados. Como o email mudou, os links enviados para o endereço anterior deixaram de funcionar. Se houver pedidos em curso, reenvie-os a partir do processo.' . $sentNote),
            };
        }

        return redirect()->back()->with('success', 'Dados do proprietário guardados.');
    }

    public function updateHouse(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate([
            'location' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'nullable|string|max:255',
            'property_type' => 'required|string|max:255',
            'price' => 'required|numeric|min:0|max:999999999.99',
            'area' => 'required|numeric|min:0|max:999999.99',
            'bedrooms' => 'nullable|integer|min:0|max:50',
            'bathrooms' => 'nullable|integer|min:0|max:50',
            'description' => 'nullable|string|max:5000',
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'house') || ! $process->house) {
            abort(403);
        }

        $house = $process->house;
        $data = $validated + ['bedrooms' => $validated['bedrooms'] ?? 0, 'bathrooms' => $validated['bathrooms'] ?? 0];

        // Um imóvel que já foi revisto, que está no site ou que já tem
        // alterações à espera não se reescreve a partir do processo: as
        // alterações seguem o MESMO circuito de aprovação que o agente
        // imobiliário tem em Gestão de Imóveis (Admin\HouseController::update
        // → pending_changes + status pending → approve()), com a mesma regra e
        // a mesma junção. LF-100650: a regra antiga só olhava para «approved»,
        // e uma segunda edição (a casa já «pending» mas ainda no ar) ia
        // directa ao anúncio. Quem gere imóveis aprova lá. Só um imóvel nunca
        // revisto e fora do site (os criados a partir do processo) se edita
        // directamente.
        if ($house->editsNeedApproval()) {
            $pending = $house->mergePendingChanges($data);
            if ($pending) {
                $house->update(['pending_changes' => $pending, 'status' => 'pending']);
            }

            return redirect()->back()->with('success', 'Alterações ao imóvel enviadas para aprovação em Gestão de Imóveis.');
        }

        $house->fill($data)->save();

        return redirect()->back()->with('success', 'Dados do imóvel guardados.');
    }

    // ------------------------------------------------------------------ notas

    public function addNote(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate(['note' => 'required|string|max:5000']);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'add_note')) {
            abort(403, 'Não tens permissão para adicionar notas a este processo.');
        }

        RealEstateProcessNote::create([
            'real_estate_process_id' => $process->id,
            'user_id' => Auth::id(),
            'note' => $validated['note'],
        ]);

        return redirect()->back()->with('success', 'Nota adicionada.');
    }

    // ------------------------------------------------------------------- RGPD

    public function sendRgpd(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'rgpd')) {
            abort(403);
        }

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'owner_email' => 'Indica um email válido do proprietário antes de enviar o pedido RGPD.',
            ]);
        }

        $consent = RealEstateRgpdConsent::dispatchForProcess($process, Auth::id());

        if ($consent->sent_at === null && $consent->isPending()) {
            return redirect()->back()->withErrors([
                'rgpd' => 'O pedido RGPD não foi enviado — confirma o email do proprietário e tenta novamente.',
            ]);
        }

        // LF-100242 — o pedido ter saído é o acontecimento que fecha «Novo»:
        // o consultor fez a sua parte e a bola passa para o proprietário.
        $moved = RealEstateStageAutoAdvance::evaluate($process);

        return redirect()->back()->with('success', $moved
            ? 'Pedido RGPD enviado ao proprietário. O processo avançou para «' . end($moved) . '».'
            : 'Pedido RGPD enviado ao proprietário.');
    }

    // -------------------------------------------------- contrato de angariação

    public const CONTRACT_MAX_KB = 16384;

    public function saveListingContract(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'contract')) {
            abort(403);
        }

        // Partial terms may be saved as a draft; a contract being registered
        // (or already registered) needs all of them. Nothing is pre-filled in
        // the form, so an empty type is an unchosen type, never «exclusivo».
        $complete = $request->hasFile('file') || $process->hasListingContract();

        $validated = $request->validate(self::contractTermRules($complete) + [
            // Both optional. The signed PDF used to be required while there was
            // no contract, which made it impossible to save the terms and the
            // prepared contract alone — the link route was blocked at the door.
            'file' => 'nullable|file|mimes:pdf|max:' . self::CONTRACT_MAX_KB,
            'draft' => 'nullable|file|mimes:pdf|max:' . self::CONTRACT_MAX_KB,
        ], self::contractTermMessages() + [
            'file.mimes' => 'O contrato de angariação tem de ser um ficheiro PDF.',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
            'draft.mimes' => 'O contrato preparado tem de ser um ficheiro PDF.',
            'draft.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $terms = array_intersect_key($validated, RealEstateProcess::CONTRACT_TERM_LABELS);
        if (! array_filter($terms, fn ($v) => $v !== null && $v !== '') && ! $request->hasFile('file') && ! $request->hasFile('draft')) {
            throw ValidationException::withMessages([
                'contract' => 'Não há nada para guardar — preenche as condições do contrato ou escolhe um ficheiro.',
            ]);
        }

        $signed = $request->file('file');
        $old = $this->storeContractFiles($process, $validated, $signed, $request->file('draft'));

        foreach ($old as $document) {
            if (! DocumentStorageService::deleteDocument($document)) {
                Log::warning('Documento de contrato anterior não apagado', [
                    'process_id' => $process->id,
                    'document_id' => $document->id,
                    'path' => $document->path,
                ]);
            }
        }

        // With the RGPD signed, a registered contract opens the gate and the
        // process moves on by itself.
        $moved = RealEstateStageAutoAdvance::evaluate($process);

        // And if what the consultant just saved was the last missing piece for
        // the link request — terms, prepared contract — it goes out now,
        // without a second click.
        $dispatched = RealEstateListingContractRequest::dispatchIfReady($process->fresh(), Auth::id());

        $message = match (true) {
            (bool) $moved => 'Contrato de angariação registado. O processo avançou para «' . end($moved) . '».',
            $signed !== null => 'Contrato de angariação registado.',
            $dispatched && $dispatched->sent_at => 'Condições guardadas. O pedido do contrato foi enviado ao proprietário.',
            default => 'Condições do contrato guardadas.',
        };

        return redirect()->back()->with('success', $message);
    }

    /**
     * Pede o contrato assinado ao proprietário por link, como o RGPD já fazia
     * (Ricardo, 22/09/2026 — as duas coisas que o proprietário tem de nos
     * devolver passam a chegar-lhe da mesma maneira).
     *
     * The terms and the prepared contract travel with this same request, so the
     * consultant never has to press «Guardar» and then «Pedir» in the right
     * order. What must be true for it to go out lives in one place:
     * RealEstateListingContractRequest::blockReason().
     */
    public function sendListingContractLink(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'contract')) {
            abort(403);
        }

        $validated = $request->validate(self::contractTermRules(true) + [
            'draft' => 'nullable|file|mimes:pdf|max:' . self::CONTRACT_MAX_KB,
        ], self::contractTermMessages() + [
            'draft.mimes' => 'O contrato preparado tem de ser um ficheiro PDF.',
            'draft.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        // Checked before anything is written: no point saving a prepared
        // contract for an owner who has not consented yet.
        if (! $process->rgpdSigned()) {
            throw ValidationException::withMessages([
                'contract_request' => RealEstateListingContractRequest::blockReason($process),
            ]);
        }

        $old = $this->storeContractFiles($process, $validated, null, $request->file('draft'));
        foreach ($old as $document) {
            DocumentStorageService::deleteDocument($document);
        }

        $process->refresh();
        if ($reason = RealEstateListingContractRequest::blockReason($process)) {
            throw ValidationException::withMessages(['contract_request' => $reason]);
        }

        $contractRequest = RealEstateListingContractRequest::dispatchForProcess($process, Auth::id());

        return redirect()->back()->with(
            $contractRequest->sent_at ? 'success' : 'error',
            $contractRequest->sent_at
                ? 'Pedido do contrato de angariação enviado ao proprietário.'
                : 'O pedido foi criado mas o email não saiu. Confirma o email do proprietário e tenta de novo.'
        );
    }

    /** The contract terms — shared by the paper route and the link route. */
    private static function contractTermRules(bool $complete = false): array
    {
        $presence = $complete ? 'required' : 'nullable';

        return [
            'listing_contract_type' => $presence . '|in:' . implode(',', RealEstateProcess::CONTRACT_TYPES),
            'listing_contract_starts_at' => $presence . '|date',
            'listing_contract_ends_at' => $presence . '|date|after_or_equal:listing_contract_starts_at',
            'listing_commission_pct' => $presence . '|numeric|min:0|max:100',
        ];
    }

    private static function contractTermMessages(): array
    {
        return [
            'listing_contract_type.required' => 'Indica o tipo de contrato (exclusivo ou aberto).',
            'listing_commission_pct.required' => 'Indica a comissão do contrato.',
            'listing_contract_starts_at.required' => 'Indica a data de início do contrato.',
            'listing_contract_ends_at.required' => 'Indica a data de fim do contrato.',
            'listing_contract_type.in' => 'O tipo de contrato tem de ser exclusivo ou aberto.',
            'listing_contract_ends_at.after_or_equal' => 'O fim do contrato não pode ser anterior ao início.',
            'listing_commission_pct.max' => 'A comissão é uma percentagem (0 a 100).',
        ];
    }

    /**
     * Saves the terms and whichever contract files came in, and returns the
     * documents they replaced so the caller deletes them once the new ones are
     * committed.
     *
     * Files are written to disk BEFORE the transaction (the disk does not roll
     * back) and removed if the write fails, so no orphan PDF with the owner's
     * data is left on the private disk.
     *
     * The signed contract is what registers the contract: only it writes
     * registered_by/_at. Saving terms alone used to stamp «registado em X por
     * Y» onto a contract that did not exist.
     *
     * @return array<int, Document>
     */
    private function storeContractFiles(RealEstateProcess $process, array $validated, $signed, $draft): array
    {
        $dir = 'real-estate-processes/' . $process->id . '/contract';
        $signedPath = $signed ? DocumentStorageService::storePersonalFile($signed, $dir) : null;
        $draftPath = $draft ? DocumentStorageService::storePersonalFile($draft, $dir) : null;

        try {
            return DB::transaction(function () use ($process, $validated, $signed, $draft, $signedPath, $draftPath) {
                $old = [];

                // Never house_id, only real_estate_process_id: with house_id
                // the file would fall into the property-documents branch
                // (DocumentsController, Admin\HouseController::edit) and be
                // readable by any real-estate agent (H1 of #298).
                $make = fn ($file, $path, $type) => Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => $type,
                    'real_estate_process_id' => $process->id,
                    'created_by' => Auth::id(),
                ]);

                if ($signed) {
                    if ($previous = $process->listingContractDocument) {
                        $old[] = $previous;
                    }
                    $process->listing_contract_document_id = $make($signed, $signedPath, 'listing_contract')->id;
                    $process->listing_contract_registered_by = Auth::id();
                    $process->listing_contract_registered_at = now();
                }

                if ($draft) {
                    if ($previous = $process->listingContractDraftDocument) {
                        $old[] = $previous;
                    }
                    $process->listing_contract_draft_document_id = $make($draft, $draftPath, 'listing_contract_draft')->id;
                }

                $process->listing_contract_type = $validated['listing_contract_type'] ?? null;
                $process->listing_contract_starts_at = $validated['listing_contract_starts_at'] ?? null;
                $process->listing_contract_ends_at = $validated['listing_contract_ends_at'] ?? null;
                $process->listing_commission_pct = $validated['listing_commission_pct'] ?? null;
                $process->save();

                return $old;
            });
        } catch (\Throwable $e) {
            foreach (array_filter([$signedPath, $draftPath]) as $path) {
                DocumentStorageService::deleteFile($path);
            }
            throw $e;
        }
    }

    /**
     * O consultor valida o ficheiro que o proprietário enviou. É AQUI, e só
     * aqui, que o ficheiro passa a ser o contrato do processo — e portanto é
     * aqui que o portão da etapa pode abrir.
     *
     * A razão de não ser automático (decisão do Ricardo, 22/09/2026): o
     * proprietário pode enganar-se no ficheiro, e um PDF errado não pode
     * empurrar o processo para «Requisição de Documentos» sozinho.
     */
    public function validateListingContract(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'contract')) {
            abort(403);
        }

        $contractRequest = RealEstateListingContractRequest::activeFor($process);
        if (! $contractRequest || ! $contractRequest->awaitsValidation()) {
            throw ValidationException::withMessages([
                'contract_request' => 'Não há contrato enviado pelo proprietário à espera de validação.',
            ]);
        }

        $old = DB::transaction(function () use ($process, $contractRequest) {
            $old = $process->listingContractDocument;

            $process->listing_contract_document_id = $contractRequest->document_id;
            $process->listing_contract_registered_by = Auth::id();
            $process->listing_contract_registered_at = now();
            $process->save();

            $contractRequest->update([
                'validated_at' => now(),
                'validated_by' => Auth::id(),
            ]);

            return $old;
        });

        // O contrato anterior sai depois de o novo estar no lugar: só há um
        // contrato válido, como no upload pelo consultor.
        if ($old && $old->id !== $contractRequest->document_id
            && ! DocumentStorageService::deleteDocument($old)) {
            Log::warning('Contrato de angariação anterior não apagado', [
                'process_id' => $process->id,
                'document_id' => $old->id,
            ]);
        }

        $moved = RealEstateStageAutoAdvance::evaluate($process);

        return redirect()->back()->with('success', $moved
            ? 'Contrato de angariação validado. O processo avançou para «' . end($moved) . '».'
            : 'Contrato de angariação validado.');
    }

    // -------------------------------------------------------------- lembretes

    public function updateReminders(Request $request, $id)
    {
        $this->checkAccess();
        $validated = $request->validate([
            'reminders_enabled' => 'required|boolean',
            'reminder_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ], [
            'reminder_time.regex' => 'Indica uma hora válida (HH:MM).',
        ]);

        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'reminders')) {
            abort(403);
        }

        $process->reminders_enabled = (bool) $validated['reminders_enabled'];
        $process->reminder_time = $validated['reminder_time'];
        $process->save();

        return redirect()->back()->with('success', 'Horário do lembrete atualizado.');
    }

    public function sendReminderNow(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'reminders')) {
            abort(403);
        }

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'owner_email' => 'Indica um email válido do proprietário antes de disparar o lembrete.',
            ]);
        }

        // Same condition the daily reminder already honours: with nothing in
        // the owner's hands the email told him the process «precisa de ti para
        // continuar» followed by an empty list (Ricardo, 23/09/2026).
        if ($process->ownerPendingItems() === []) {
            throw ValidationException::withMessages([
                'reminder' => 'Não há nada do lado do proprietário para lembrar — o próximo passo é do consultor.',
            ]);
        }

        $log = RealEstateOwnerReminderService::send($process, RealEstateReminderLog::KIND_MANUAL, Auth::user());

        if (! $log) {
            return redirect()->back()->withErrors([
                'reminder' => 'O lembrete não foi enviado. Confirma que o tipo «Imobiliário — Lembrete Diário ao Proprietário» está ativo nas Definições de Email.',
            ]);
        }

        return redirect()->back()->with('success', 'Lembrete enviado ao proprietário.');
    }

    // ---------------------------------------- documentos do imóvel (LF-100242)

    /** Extensões aceites num documento do imóvel. Iguais às do crédito. */
    public const PROPERTY_DOCUMENT_MIMES = 'pdf,jpg,jpeg,png';

    /**
     * The only formats a house photo may be (LF-1422). Narrower than Laravel's
     * `image` rule on purpose — see uploadHouseImages(). Admin\HouseController
     * uses the same list for the same reason: both write to the public disk.
     */
    public const HOUSE_IMAGE_MIMES = 'jpg,jpeg,png,webp';

    /**
     * Acrescenta um ficheiro a uma linha da checklist de documentos do imóvel.
     *
     * LF-100383 — several files per row, as in credit: nothing is replaced. The
     * team's upload counts straight away (approved) and stays out of the
     * validation round; it never closes the round on its own.
     *
     * Disco PRIVADO, sempre: isto é documentação do proprietário — caderneta
     * predial, certidão permanente, certificado energético — com nome, NIF e
     * morada lá dentro. O disco `public` é servido pelo servidor web sem
     * autenticação nenhuma (ver DocumentStorageService::DISK, LF-100089). A
     * leitura passa pela rota documents.view, que autoriza primeiro.
     */
    public function uploadPropertyDocument(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403, 'Não tens permissão para carregar documentos do imóvel neste processo.');
        }

        $validated = $request->validate([
            'property_required_document_id' => 'required|integer|exists:property_required_documents,id',
            'file' => 'required|file|mimes:' . self::PROPERTY_DOCUMENT_MIMES . '|max:' . self::CONTRACT_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do documento.',
            'file.mimes' => 'O documento tem de ser um PDF ou uma imagem (JPG/PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        // A linha tem de pertencer à checklist DESTE imóvel: `exists` só garante
        // que a linha existe, não que se aplica a este processo — sem isto um id
        // de outra lista era aceite e o ficheiro ficava numa linha que o
        // processo nem mostra (o mesmo cuidado que o crédito tem com holder_id).
        $checklistIds = PropertyRequiredDocument::forProperty($process->resolvedHouse())->pluck('id');
        if (! $checklistIds->contains((int) $validated['property_required_document_id'])) {
            abort(404, 'Esse documento não faz parte da checklist deste imóvel.');
        }

        $file = $request->file('file');
        // Escrito antes da transacção (o disco não faz rollback) e apagado se a
        // gravação falhar — o mesmo padrão do contrato de angariação.
        $path = DocumentStorageService::storePersonalFile($file, 'real-estate-processes/' . $process->id . '/documentos-imovel');

        try {
            DB::transaction(function () use ($file, $path, $process, $validated) {
                // Só real_estate_process_id, NUNCA house_id: com house_id o
                // documento entrava no ramo dos documentos do imóvel público
                // (DocumentsController, Admin\HouseController) e ficava legível
                // por qualquer agente imobiliário (revisão H1 da LF-1166).
                Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
                    'real_estate_process_id' => $process->id,
                    'property_required_document_id' => (int) $validated['property_required_document_id'],
                    'created_by' => Auth::id(),
                    // The team's own upload counts straight away; only what the
                    // owner sends by link waits for validation.
                    'review_status' => 'approved',
                    'reviewed_at' => now(),
                    'reviewed_by' => Auth::id(),
                    'submitted_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        return redirect()->back()->with('success', 'Documento carregado.');
    }

    /**
     * Apaga um ficheiro. If that leaves a required row with no approved file,
     * an approved round is reopened (`property_docs_approved_at` cleared) —
     * but the stage never moves back: the process may already have photos and
     * text done, and undoing that over a swapped file would be worse.
     */
    public function deletePropertyDocument(Request $request, $id, $documentId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403, 'Não tens permissão para apagar documentos do imóvel neste processo.');
        }

        $document = $process->propertyDocuments()->whereKey($documentId)->firstOrFail();

        if (! DocumentStorageService::deleteDocument($document)) {
            Log::warning('Documento do imóvel não apagado', [
                'process_id' => $process->id,
                'document_id' => $document->id,
                'path' => $document->path,
            ]);
        }

        $process = $process->fresh();
        if ($process->property_docs_approved_at !== null && $process->propertyDocumentsMissingCount() > 0) {
            $process->forceFill(['property_docs_approved_at' => null, 'property_docs_approved_by' => null])->save();
        }

        return redirect()->back()->with('success', 'Documento removido da checklist.');
    }

    /**
     * «Reenviar pedido de documentos»: emails the owner the link again (same
     * token, so a link he already has keeps working).
     */
    public function requestPropertyDocuments(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403);
        }

        if ($process->stage !== RealEstatePropertyDocsRequest::STAGE) {
            throw ValidationException::withMessages([
                'property_documents' => 'Os documentos só se pedem ao proprietário na etapa «' . RealEstatePropertyDocsRequest::STAGE . '».',
            ]);
        }

        $docsRequest = RealEstatePropertyDocsRequest::dispatchForProcess($process, Auth::id());

        return redirect()->back()->with(
            $docsRequest->sent_at ? 'success' : 'error',
            $docsRequest->sent_at
                ? 'Pedido de documentos enviado ao proprietário.'
                : 'O pedido não saiu. Confirma o email do proprietário e tenta de novo.'
        );
    }

    /**
     * The owner files picked in the card, still waiting for a decision: only
     * SUBMITTED owner files (a draft is still his; a team file is not in the
     * round).
     */
    private function pendingOwnerFiles(RealEstateProcess $process, array $ids)
    {
        $files = $process->propertyDocuments()
            ->whereKey($ids)
            ->whereNull('created_by')
            ->whereNotNull('submitted_at')
            ->where('review_status', 'pending')
            ->get();

        if ($files->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages([
                'property_documents' => 'Um dos documentos escolhidos já não está por validar. Atualiza a página.',
            ]);
        }

        return $files;
    }

    /** «Aprovar seleção» — the consultant accepts owner files. Nothing is emailed. */
    public function approvePropertyDocuments(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403);
        }

        $validated = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
        ], [
            'document_ids.required' => 'Escolhe pelo menos um documento.',
        ]);

        $files = $this->pendingOwnerFiles($process, $validated['document_ids']);

        Document::whereKey($files->modelKeys())->update([
            'review_status' => 'approved',
            'reviewed_at' => now(),
            'reviewed_by' => Auth::id(),
            'review_note' => null,
        ]);

        return redirect()->back()->with('success', $files->count() === 1 ? 'Documento aprovado.' : $files->count() . ' documentos aprovados.');
    }

    /**
     * «Rejeitar seleção» — one note per document. Nothing is emailed yet: the
     * owner hears about every rejection at once, on «Devolver ao proprietário».
     */
    public function rejectPropertyDocuments(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403);
        }

        $validated = $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'integer',
            'notes' => 'required|array',
            'notes.*' => 'required|string|min:3|max:500',
        ], [
            'document_ids.required' => 'Escolhe pelo menos um documento.',
            'notes.*.required' => 'Diz ao proprietário porque é que cada documento foi rejeitado.',
            'notes.*.min' => 'Diz ao proprietário porque é que cada documento foi rejeitado.',
        ]);

        $files = $this->pendingOwnerFiles($process, $validated['document_ids']);
        foreach ($files as $file) {
            if (blank($validated['notes'][$file->id] ?? null)) {
                throw ValidationException::withMessages([
                    'notes' => 'Diz ao proprietário porque é que cada documento foi rejeitado.',
                ]);
            }
        }

        DB::transaction(function () use ($files, $validated) {
            foreach ($files as $file) {
                $file->update([
                    'review_status' => 'rejected',
                    'reviewed_at' => now(),
                    'reviewed_by' => Auth::id(),
                    'review_note' => trim($validated['notes'][$file->id]),
                ]);
            }
        });

        return redirect()->back()->with('success', ($files->count() === 1 ? 'Documento rejeitado.' : $files->count() . ' documentos rejeitados.')
            . ' O proprietário só é avisado quando carregares em «Devolver ao proprietário».');
    }

    /**
     * Closes the round, like credit's finalizeDocsValidation:
     *
     *  - `approve` — «Concluir e aprovar»: stamps the approval; this is what
     *    moves the process to «Marketing do Imóvel» (auto-advance);
     *  - `return`  — «Devolver ao proprietário»: one email with every
     *    rejection and its note; the link stays open for the owner.
     */
    public function finalizePropertyDocuments(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403);
        }

        $summary = $process->propertyDocumentsValidationSummary();

        if ($summary['ready'] === 'approve') {
            // The owner always goes through the link (Ricardo, 28/09/2026):
            // staff may upload ahead, but the round only closes from the
            // documents stage on, once the link was sent. Concluding earlier
            // emailed him «aprovados» before the RGPD and later skipped the
            // stage, so the link he got was already closed.
            if (! $process->canConcludePropertyDocuments()) {
                throw ValidationException::withMessages([
                    'property_documents' => 'Só se concluem os documentos na etapa «' . RealEstatePropertyDocsRequest::STAGE . '», depois de o proprietário receber o link.',
                ]);
            }

            $process->forceFill([
                'property_docs_approved_at' => now(),
                'property_docs_approved_by' => Auth::id(),
            ])->save();

            $moved = RealEstateStageAutoAdvance::evaluate($process->fresh());

            // The owner hears the round is over (as credit's «documentos
            // aprovados»); a failed email never undoes the approval.
            $told = false;
            if (filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
                try {
                    $told = \App\Services\EmailNotificationService::send(
                        'real_estate_property_documents_approved',
                        [
                            'client_name' => $process->owner_name,
                            'client_email' => $process->owner_email,
                            'process_number' => $process->number,
                            'property_label' => $process->resolvedHouse()?->location,
                            'consultant_name' => $process->responsibleConsultant()?->name,
                        ],
                        $process,
                        (string) $process->owner_email
                    );
                } catch (\Throwable $e) {
                    Log::warning('real_estate_property_documents_approved não enviado', ['process_id' => $process->id, 'error' => $e->getMessage()]);
                }
            }

            return redirect()->back()->with('success', ($moved
                ? 'Documentos concluídos e aprovados. O processo avançou para «' . end($moved) . '».'
                : 'Documentos concluídos e aprovados.')
                . ($told ? ' O proprietário foi avisado por email.' : ' O email ao proprietário não saiu — avisa-o por outra via.'));
        }

        if ($summary['ready'] === 'return') {
            if ($process->stage !== RealEstatePropertyDocsRequest::STAGE) {
                throw ValidationException::withMessages([
                    'property_documents' => 'Só se devolvem documentos ao proprietário na etapa «' . RealEstatePropertyDocsRequest::STAGE . '», onde o link dele aceita envios.',
                ]);
            }

            $sent = $this->returnPropertyDocuments($process);

            return redirect()->back()->with('success', $sent
                ? 'Documentos devolvidos ao proprietário. Recebeu um email com o que tem de corrigir.'
                : 'Documentos devolvidos. O email ao proprietário não saiu — avisa-o por outra via.');
        }

        throw ValidationException::withMessages([
            'property_documents' => match (true) {
                $summary['approved'] => 'Os documentos já estão concluídos e aprovados.',
                $summary['pending'] > 0 => $summary['pending'] === 1
                    ? 'Ainda há 1 documento por validar.'
                    : "Ainda há {$summary['pending']} documentos por validar.",
                $summary['missing_required'] > 0 => $summary['missing_required'] === 1
                    ? 'Falta 1 documento obrigatório.'
                    : "Faltam {$summary['missing_required']} documentos obrigatórios.",
                default => 'Não há documentos para concluir.',
            },
        ]);
    }

    /**
     * «Invalidar» an owner file that had been approved: it becomes rejected
     * with the note and the round reopens — exactly like «Rejeitar seleção»,
     * so there is one path to the owner: he is told on «Devolver ao
     * proprietário», together with any other rejection (Ricardo, 28/09/2026;
     * credit emails at once, deliberately not copied). In «Marketing do Imóvel» the process returns to
     * «Requisição de Documentos do Imóvel» — the property is not on the site
     * yet — and moves forward again on the next «Concluir e aprovar». From
     * «Anúncio do Imóvel» on it is refused: undoing the documents there would
     * take the listing down behind everyone's back.
     */
    public function invalidatePropertyDocument(Request $request, $id, $documentId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'property_documents')) {
            abort(403);
        }

        $validated = $request->validate([
            'note' => 'required|string|min:3|max:500',
        ], [
            'note.required' => 'Diz ao proprietário porque é que o documento deixou de servir.',
            'note.min' => 'Diz ao proprietário porque é que o documento deixou de servir.',
        ]);

        if (! in_array($process->stage, [RealEstatePropertyDocsRequest::STAGE, 'Marketing do Imóvel'], true)) {
            throw ValidationException::withMessages([
                'property_documents' => 'Só se invalida um documento até «Marketing do Imóvel». Com o imóvel já anunciado, fala com a gestão antes de mexer nos documentos.',
            ]);
        }

        $document = $process->propertyDocuments()
            ->whereKey($documentId)
            ->whereNull('created_by')
            ->where('review_status', 'approved')
            ->firstOrFail();

        DB::transaction(function () use ($process, $document, $validated) {
            $document->update([
                'review_status' => 'rejected',
                'reviewed_at' => now(),
                'reviewed_by' => Auth::id(),
                'review_note' => trim($validated['note']),
            ]);

            $process->property_docs_approved_at = null;
            $process->property_docs_approved_by = null;

            if ($process->stage !== RealEstatePropertyDocsRequest::STAGE) {
                $from = $process->stage;
                $process->stage = RealEstatePropertyDocsRequest::STAGE;
                $process->save();

                RealEstateProcessStageHistory::create([
                    'real_estate_process_id' => $process->id,
                    'user_id' => Auth::id(),
                    'from_stage' => $from,
                    'to_stage' => RealEstatePropertyDocsRequest::STAGE,
                    'trigger_type' => RealEstateStageAutoAdvance::TRIGGER_MANUAL,
                    'description' => 'Documento do imóvel invalidado: ' . trim($validated['note']),
                ]);
            } else {
                $process->save();
            }
        });

        return redirect()->back()->with('success', 'Documento invalidado. O proprietário só é avisado quando carregares em «Devolver ao proprietário».');
    }

    /**
     * Sends the documents back: stamps the round as returned with the grouped
     * note (one line per document, credit's buildRejectionNote) and emails
     * the owner once, with the link. Returns whether the email went out.
     */
    private function returnPropertyDocuments(RealEstateProcess $process): bool
    {
        $items = $process->propertyDocumentChecklist()
            ->where('applies_now', true)
            ->flatMap(fn (array $row) => collect($row['files'])
                ->filter(fn (array $f) => ! $f['staff_upload'] && $f['status'] === 'rejected'
                    && $row['rejected_open_count'] > 0)
                ->map(fn (array $f) => ['title' => $row['title'], 'note' => $f['note'] ?: 'rejeitado pelo consultor.']))
            ->unique(fn (array $i) => $i['title'] . '|' . $i['note'])
            ->values();

        $note = Str::limit($items->map(fn (array $i) => '• ' . $i['title'] . ': ' . $i['note'])->implode("\n"), 1000, '…');

        $process->forceFill([
            'property_docs_returned_at' => now(),
            'property_docs_return_note' => $note,
            'property_docs_returned_by' => Auth::id(),
        ])->save();

        $docsRequest = RealEstatePropertyDocsRequest::activeFor($process);

        return $docsRequest && filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)
            && \App\Services\EmailNotificationService::send(
                'real_estate_property_document_rejected',
                [
                    'client_name' => $process->owner_name,
                    'client_email' => $process->owner_email,
                    'process_number' => $process->number,
                    'property_label' => $process->resolvedHouse()?->location,
                    'items' => $items->all(),
                    // Kept for the one-document wording of the same email.
                    'document_title' => $items->count() === 1 ? $items[0]['title'] : null,
                    'note' => $items->count() === 1 ? $items[0]['note'] : null,
                    'upload_url' => $docsRequest->publicUrl(),
                ],
                $process,
                (string) $process->owner_email
            );
    }

    // ------------------------------------------- marketing do imóvel (LF-100242)

    private function marketingPayload(RealEstateProcess $process): array
    {
        $house = $process->resolvedHouse();

        return [
            'listing_text' => $process->marketing_listing_text,
            'listing_text_source' => $process->marketing_listing_text_source,
            'listing_text_source_label' => RealEstateProcess::LISTING_TEXT_SOURCE_LABELS[$process->marketing_listing_text_source] ?? null,
            'listing_text_updated_by' => $process->marketingTextAuthor?->name,
            'listing_text_updated_at_formatted' => $process->marketing_listing_text_updated_at?->format('d-m-Y H:i'),
            'images' => $house
                ? $house->images->map(fn ($i) => ['id' => $i->id, 'src' => $i->url, 'order' => $i->order])->values()
                : collect(),
            'materials' => $process->marketingDocuments->map(fn ($d) => [
                'id' => $d->id,
                'name' => $d->name,
                'url' => route('documents.view', ['id' => $d->id]),
                'uploaded_by' => $d->creator?->name,
                'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
            ])->values(),
            // «Pilotar o Drone» entra na interface apenas como «Brevemente»
            // (decisão de 06/09). Sem backend, de propósito.
            'drone_available' => false,
            // M3 — o marketing só abre depois do RGPD e do contrato. Null = aberto.
            // A frase é a DO MARKETING (ver gateLockedReason), não a do cartão
            // de etapa: a regra é a mesma, a prosa não se empresta.
            'locked_reason' => $this->gateLockedReason($process, 'O marketing deste imóvel só abre'),
            // LF-1421 — as fotografias estão à vista de toda a gente? É a
            // mesma pergunta que o site e a rota das fotografias fazem, para a
            // frase do cartão não poder discordar delas.
            'publicly_visible' => (bool) $house?->isPubliclyAdvertised(),
            // LF-1554 — null com a flag desligada (a secção não aparece).
            'virtual_tours' => $this->virtualToursPayload($house),
            'virtual_tour_hosts' => HouseVirtualTour::EXTERNAL_HOSTS,
        ];
    }

    /**
     * O marketing só abre depois do portão (M3).
     *
     * Aceitar fotografias, texto ou material de um imóvel para o qual a L&F
     * ainda não tem consentimento RGPD nem contrato de angariação assinado é
     * fazer marketing de uma casa que ninguém nos autorizou a vender. É a mesma
     * regra que já trava o avanço de etapa (`gateBlockReason`), aplicada ao
     * mesmo sítio — não uma regra nova.
     *
     * **Já não é por serem públicas.** Até à F3 as fotografias iam para o disco
     * público e carregá-las era, na prática, publicá-las; desde a LF-1421 ficam
     * no disco privado e só são servidas ao público enquanto o imóvel estiver
     * anunciado. O portão fica na mesma, agora pelo motivo certo: sem
     * autorização do proprietário não se trabalha o anúncio dele.
     *
     * **Apagar nunca é travado**: tirar uma fotografia que não devia ter
     * entrado tem de funcionar sempre.
     */
    private function assertMarketingUnlocked(RealEstateProcess $process): void
    {
        if ($reason = $process->gateBlockReason()) {
            throw ValidationException::withMessages([
                'marketing' => $reason . ' O marketing do imóvel abre a seguir.',
            ]);
        }
    }

    /**
     * Fotografias do imóvel — na LF-1166 eram só de leitura a partir do
     * processo; é aqui que passam a editáveis.
     *
     * Ficam em `house_images`, a mesma convenção da Gestão de Imóveis, mas
     * desde a LF-1421 **no disco privado**: são as fotos do anúncio e ficam
     * visíveis a toda a gente enquanto o imóvel estiver anunciado — nem antes
     * nem depois. Ver HouseImage e HouseImageController.
     */
    public function uploadHouseImages(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $process->resolvedHouse();
        if (! $this->canEdit($process, 'marketing') || ! $house) {
            abort(403, 'Não tens permissão para gerir as fotografias deste imóvel.');
        }
        $this->assertMarketingUnlocked($process);

        // `mimes` and not `image` alone (LF-1422): Laravel's `image` rule is
        // jpg, jpeg, png, gif, bmp, SVG, webp — and an SVG is XML that can
        // carry a <script>. These files are served off our own origin under the
        // content type the extension implies, and an advertised property serves
        // them to anonymous visitors, so an accepted SVG is stored XSS. The
        // message below already promised three formats; the rule matches it.
        $request->validate([
            'images' => 'required|array|min:1|max:20',
            'images.*' => 'image|mimes:' . self::HOUSE_IMAGE_MIMES . '|max:' . self::CONTRACT_MAX_KB,
        ], [
            'images.required' => 'Escolhe pelo menos uma fotografia.',
            'images.*.image' => 'Só são aceites imagens (JPG, PNG, WEBP).',
            'images.*.mimes' => 'Só são aceites imagens (JPG, PNG, WEBP).',
            'images.*.max' => 'Cada fotografia não pode exceder 16MB.',
        ]);

        $maxOrder = $house->images()->max('order') ?? -1;

        foreach ($request->file('images') as $index => $image) {
            HouseImage::storeFor($house, $image, $maxOrder + $index + 1);
        }

        return redirect()->back()->with('success', 'Fotografias adicionadas.');
    }

    public function deleteHouseImage(Request $request, $id, $imageId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing') || ! $process->house_id) {
            abort(403, 'Não tens permissão para gerir as fotografias deste imóvel.');
        }

        $image = HouseImage::where('house_id', $process->house_id)->whereKey($imageId)->firstOrFail();

        $image->deleteWithFile();

        return redirect()->back()->with('success', 'Fotografia removida.');
    }

    /** Guarda o texto do anúncio — escrito pela Mida ou pelo consultor. */
    public function saveMarketingText(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar o marketing deste processo.');
        }

        $validated = $request->validate([
            'listing_text' => 'nullable|string|max:8000',
            'listing_text_source' => 'required|in:' . implode(',', RealEstateProcess::LISTING_TEXT_SOURCES),
        ], [
            'listing_text.max' => 'O texto do anúncio não pode exceder 8000 caracteres.',
        ]);

        $text = trim((string) ($validated['listing_text'] ?? ''));

        // O portão trava escrever, nunca **apagar** — a mesma isenção que os
        // botões de remover têm. Guardar texto vazio é como se tira o texto do
        // ar, e tirar do ar tem de funcionar sempre. A validação corre antes,
        // para se saber o que se está a guardar antes de decidir travá-lo.
        if ($text !== '') {
            $this->assertMarketingUnlocked($process);
        }

        $process->marketing_listing_text = $text !== '' ? $text : null;
        $process->marketing_listing_text_source = $text !== '' ? $validated['listing_text_source'] : null;
        $process->marketing_listing_text_updated_by = $text !== '' ? Auth::id() : null;
        $process->marketing_listing_text_updated_at = $text !== '' ? now() : null;
        $process->save();

        return redirect()->back()->with('success', 'Texto do anúncio guardado.');
    }

    /**
     * «A Mida ajuda-te a escrever»: devolve um RASCUNHO do texto do anúncio.
     *
     * Devolve, não guarda. O consultor lê, corrige e carrega em Guardar — é ele
     * quem decide o que vai para o anúncio, e o `source` só passa a «mida»
     * quando ele guardar o que ela escreveu.
     */
    public function generateMarketingText(Request $request, $id, RealEstateListingTextWriter $writer)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar o marketing deste processo.');
        }
        $this->assertMarketingUnlocked($process);

        try {
            $draft = $writer->writeFor($process);
        } catch (\Throwable $e) {
            Log::warning('Rascunho do anúncio não gerado', [
                'process_id' => $process->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'listing_text' => $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'A Mida não conseguiu escrever o texto agora. Tenta novamente daqui a pouco.',
            ]);
        }

        return response()->json(['success' => true, 'draft' => $draft]);
    }

    // ============================== documentos dos intervenientes (LF-1482)
    //
    // Incremento 1 da LF-1471: a secção «Documentos» do processo — documento
    // de identificação e Ficha BCFT (Lei 83/2017, modelo do IMPIC) por
    // interveniente, e «Outro». Carregar, ver, remover (com nota no processo).
    // SEM bloqueio de avanço neste incremento (decisão da reunião): o
    // checklist só mostra o que falta. Quem mexe é quem edita o processo
    // (canEdit); quem vê o processo abre o ficheiro (DocumentsController, o
    // ramo real_estate_process_id). Os ficheiros vão cifrados.

    private function clientDocumentsPayload(RealEstateProcess $process): array
    {
        $documents = $process->clientDocuments->sortBy('id')->values();
        $has = fn (string $kind) => $documents->contains(
            fn (Document $d) => $d->document_type === RealEstateProcess::CLIENT_DOCUMENT_TYPES[$kind]
        );

        return [
            'items' => $documents->map(function (Document $d) {
                $kind = RealEstateProcess::clientDocumentKind($d->document_type);

                return [
                    'id' => $d->id,
                    'kind' => $kind,
                    'kind_label' => RealEstateProcess::CLIENT_DOCUMENT_KIND_LABELS[$kind] ?? null,
                    'party' => $d->category,
                    'party_label' => RealEstateProcess::CLIENT_DOCUMENT_PARTIES[$d->category] ?? null,
                    'name' => $d->name,
                    'url' => route('documents.view', ['id' => $d->id]),
                    'uploaded_by' => $d->creator?->name,
                    'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
                ];
            })->all(),
            // Sem bloqueio: o checklist só informa (decisão da reunião, LF-1482).
            'checklist' => [
                ['key' => 'identity', 'label' => 'CC carregado', 'done' => $has('identity')],
                ['key' => 'bcft', 'label' => 'Ficha BCFT carregada', 'done' => $has('bcft')],
            ],
            'kinds' => collect(RealEstateProcess::CLIENT_DOCUMENT_KIND_LABELS)
                ->map(fn ($label, $key) => [
                    'value' => $key,
                    'label' => $label,
                    'needs_party' => in_array($key, RealEstateProcess::CLIENT_DOCUMENT_KINDS_WITH_PARTY, true),
                ])->values()->all(),
            'parties' => collect(RealEstateProcess::CLIENT_DOCUMENT_PARTIES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'template_url' => asset(RealEstateProcess::BCFT_TEMPLATE_PATH),
        ];
    }

    public function uploadClientDocument(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'client_documents')) {
            abort(403, 'Não tens permissão para carregar documentos neste processo.');
        }

        $kinds = array_keys(RealEstateProcess::CLIENT_DOCUMENT_TYPES);
        $validated = $request->validate([
            'kind' => ['required', 'string', Rule::in($kinds)],
            'party' => [
                Rule::requiredIf(fn () => in_array($request->input('kind'), RealEstateProcess::CLIENT_DOCUMENT_KINDS_WITH_PARTY, true)),
                'nullable', 'string', Rule::in(array_keys(RealEstateProcess::CLIENT_DOCUMENT_PARTIES)),
            ],
            'file' => 'required|file|mimes:' . self::PROPERTY_DOCUMENT_MIMES . '|max:' . self::CONTRACT_MAX_KB,
        ], [
            'kind.required' => 'Escolhe o tipo de documento.',
            'kind.in' => 'Escolhe o tipo de documento.',
            'party.required' => 'Escolhe de que interveniente é o documento.',
            'party.in' => 'Escolhe de que interveniente é o documento.',
            'file.required' => 'Escolhe o ficheiro do documento.',
            'file.mimes' => 'O documento tem de ser um PDF ou uma imagem (JPG/PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $file = $request->file('file');
        // Escrito antes da gravação (o disco não faz rollback) e apagado se
        // ela falhar — o mesmo padrão dos documentos do imóvel.
        $path = DocumentStorageService::storeEncryptedPersonalFile($file, 'real-estate-processes/' . $process->id . '/documentos-clientes');

        try {
            // Só real_estate_process_id, NUNCA house_id (ver uploadPropertyDocument).
            Document::create([
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'size' => $file->getSize(),
                'url' => '',
                'is_public' => false,
                'is_sensitive' => true,
                'encrypted' => true,
                'document_type' => RealEstateProcess::CLIENT_DOCUMENT_TYPES[$validated['kind']],
                'category' => $validated['party'] ?? null,
                'real_estate_process_id' => $process->id,
                'created_by' => Auth::id(),
            ]);
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        return redirect()->back()->with('success', 'Documento carregado.');
    }

    /**
     * Remove um documento de um interveniente e deixa o registo numa nota do
     * processo: que documento, de que interveniente, quem — nunca o nome do
     * ficheiro (pode trazer o nome do cliente) nem o do cliente.
     */
    public function deleteClientDocument(Request $request, $id, $documentId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'client_documents')) {
            abort(403, 'Não tens permissão para remover documentos neste processo.');
        }

        $document = $process->clientDocuments()->whereKey($documentId)->firstOrFail();
        $kind = RealEstateProcess::clientDocumentKind($document->document_type);
        $label = RealEstateProcess::CLIENT_DOCUMENT_KIND_LABELS[$kind] ?? 'Documento';
        $party = RealEstateProcess::CLIENT_DOCUMENT_PARTIES[$document->category] ?? null;

        // Disks never throw on a failed delete: the return value says it.
        if (! DocumentStorageService::deleteDocument($document)) {
            Log::warning('Documento de interveniente não apagado', [
                'process_id' => $process->id,
                'document_id' => $document->id,
            ]);

            return redirect()->back()->with('error', 'Não foi possível remover o documento. Tenta novamente.');
        }

        RealEstateProcessNote::create([
            'real_estate_process_id' => $process->id,
            'user_id' => Auth::id(),
            'note' => 'Documento removido: ' . $label . ($party ? ' (' . $party . ')' : '') . '.',
        ]);

        return redirect()->back()->with('success', 'Documento removido.');
    }

    /** Material de marketing do imóvel (flyer, planta comercial, vídeo, …). */
    public function uploadMarketingMaterial(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar o marketing deste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $request->validate([
            'file' => 'required|file|max:' . self::CONTRACT_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do material.',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $file = $request->file('file');
        $path = DocumentStorageService::storePersonalFile($file, 'real-estate-processes/' . $process->id . '/marketing');

        try {
            Document::create([
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'size' => $file->getSize(),
                'url' => '',
                'is_public' => false,
                'is_sensitive' => false,
                'document_type' => RealEstateProcess::MARKETING_DOCUMENT_TYPE,
                'real_estate_process_id' => $process->id,
                'created_by' => Auth::id(),
            ]);
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        return redirect()->back()->with('success', 'Material de marketing carregado.');
    }

    public function deleteMarketingMaterial(Request $request, $id, $documentId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar o marketing deste processo.');
        }

        $document = $process->marketingDocuments()->whereKey($documentId)->firstOrFail();

        if (! DocumentStorageService::deleteDocument($document)) {
            Log::warning('Material de marketing não apagado', [
                'process_id' => $process->id,
                'document_id' => $document->id,
                'path' => $document->path,
            ]);
        }

        return redirect()->back()->with('success', 'Material removido.');
    }

    // ============================================ visitas virtuais (LF-1554)
    //
    // A secção «Visitas virtuais» do cartão de Marketing. Mesmas regras das
    // fotografias do anúncio, neste mesmo cartão: quem edita o marketing do
    // processo (canEdit 'marketing'), só depois do portão RGPD + contrato
    // (assertMarketingUnlocked), e tirar do ar — ocultar ou apagar — nunca é
    // travado. Como as fotografias, aplicam-se logo, também numa casa no ar:
    // a aprovação da Gestão de Imóveis (pending_changes) cobre os campos de
    // texto da casa e não os ficheiros do anúncio (LF-100365, opção A por
    // decidir). Atrás da flag REAL_ESTATE_VIRTUAL_TOURS_ENABLED (404 sem ela).

    private function virtualToursPayload(?House $house): ?array
    {
        if (! Features::virtualTours()) {
            return null;
        }

        if (! $house) {
            return [];
        }

        return $house->virtualTours()->with('scenes')->get()->map(fn (HouseVirtualTour $tour) => [
            'id' => $tour->id,
            'name' => $tour->name,
            'type' => $tour->type,
            'type_label' => HouseVirtualTour::TYPE_LABELS[$tour->type] ?? $tour->type,
            'external_url' => $tour->external_url,
            'is_published' => $tour->is_published,
            'has_content' => $tour->hasContent(),
            'has_cover' => (bool) $tour->cover_path,
            'cover_url' => $tour->coverUrl(),
            'scenes' => $tour->scenes->map(fn (HouseVirtualTourScene $scene) => [
                'id' => $scene->id,
                'name' => $scene->name,
                'thumb_url' => $scene->url('thumb'),
                'viewer_url' => $scene->url('viewer'),
            ])->values(),
        ])->values()->all();
    }

    /** A casa do processo, para quem edita o marketing. */
    private function virtualTourHouse(RealEstateProcess $process, bool $mayEdit): House
    {
        $house = $process->resolvedHouse();

        if (! $mayEdit || ! $house) {
            abort(403, 'Não tem permissão para gerir as visitas virtuais deste imóvel.');
        }

        return $house;
    }

    private function findVirtualTour(House $house, $tourId): HouseVirtualTour
    {
        return HouseVirtualTour::where('house_id', $house->id)->whereKey($tourId)->firstOrFail();
    }

    private static function virtualTourMessages(): array
    {
        return [
            'name.required' => 'Indique o nome da visita.',
            'name.max' => 'O nome não pode exceder 120 caracteres.',
            'type.required' => 'Escolha o tipo da visita.',
            'type.in' => 'Tipo de visita desconhecido.',
            'external_url.required_if' => 'Indique o link da visita.',
            'cover.image' => 'A capa tem de ser uma imagem (JPG, PNG ou WEBP).',
            'cover.mimes' => 'A capa tem de ser uma imagem (JPG, PNG ou WEBP).',
            'cover.max' => 'A capa não pode exceder 16MB.',
        ];
    }

    /** O link reescrito a partir das partes lidas (o que se guarda), ou 422. */
    private function allowedExternalUrl(?string $url): string
    {
        $normalised = HouseVirtualTour::normaliseExternalUrl($url);

        if ($normalised === null) {
            throw ValidationException::withMessages([
                'external_url' => 'O link tem de começar por https:// e ser de um destes serviços: '
                    . implode(', ', HouseVirtualTour::EXTERNAL_HOSTS) . '.',
            ]);
        }

        return $normalised;
    }

    /** As dimensões da capa vêm do cabeçalho e são recusadas antes de descomprimir. */
    private function assertCoverAcceptable(Request $request, HouseVirtualTourImages $images): void
    {
        if ($request->hasFile('cover') && ($problem = $images->coverProblem($request->file('cover')))) {
            throw ValidationException::withMessages(['cover' => $problem]);
        }
    }

    private function storeCoverOrFail(HouseVirtualTourImages $images, HouseVirtualTour $tour, $file): string
    {
        try {
            return $images->storeCover($tour, $file);
        } catch (\RuntimeException $e) {
            Log::warning('Capa de visita virtual não tratada', ['tour_id' => $tour->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['cover' => 'Não foi possível ler a imagem de capa. Experimente outro ficheiro.']);
        }
    }

    public function storeVirtualTour(Request $request, $id, HouseVirtualTourImages $images)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $this->assertMarketingUnlocked($process);

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'type' => 'required|in:' . implode(',', array_keys(HouseVirtualTour::TYPE_LABELS)),
            'external_url' => 'required_if:type,' . HouseVirtualTour::TYPE_EXTERNAL . '|nullable|string|max:500',
            'cover' => 'nullable|image|mimes:' . self::HOUSE_IMAGE_MIMES . '|max:' . HouseVirtualTourImages::COVER_MAX_KB,
        ], self::virtualTourMessages());

        if (! in_array($validated['type'], HouseVirtualTour::ACCEPTED_TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => 'As visitas em modelo 3D ainda não estão disponíveis.',
            ]);
        }

        $external = $validated['type'] === HouseVirtualTour::TYPE_EXTERNAL;
        $externalUrl = $external ? $this->allowedExternalUrl($validated['external_url'] ?? null) : null;
        $this->assertCoverAcceptable($request, $images);

        $tour = HouseVirtualTour::create([
            'house_id' => $house->id,
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'external_url' => $externalUrl,
            'disk' => HouseImage::DISK,
            // Nasce oculta: publica-se depois de a rever.
            'is_published' => false,
            'order' => (int) ($house->virtualTours()->max('order') ?? -1) + 1,
            'created_by' => Auth::id(),
        ]);

        if ($request->hasFile('cover')) {
            try {
                $tour->update(['cover_path' => $this->storeCoverOrFail($images, $tour, $request->file('cover'))]);
            } catch (ValidationException $e) {
                // Sem meia visita criada: ou fica com a capa, ou não fica.
                $tour->deleteWithFiles();
                throw $e;
            }
        }

        return redirect()->back()->with('success', 'Visita virtual criada. Fica oculta até a publicar.');
    }

    public function updateVirtualTour(Request $request, $id, $tourId, HouseVirtualTourImages $images)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $tour = $this->findVirtualTour($house, $tourId);

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'external_url' => 'nullable|string|max:500',
            'cover' => 'nullable|image|mimes:' . self::HOUSE_IMAGE_MIMES . '|max:' . HouseVirtualTourImages::COVER_MAX_KB,
            'remove_cover' => 'nullable|boolean',
        ], self::virtualTourMessages());

        $isExternal = $tour->type === HouseVirtualTour::TYPE_EXTERNAL;

        // Tirar a capa é tirar do ar: nunca travado. O resto é escrever.
        $writes = $request->hasFile('cover')
            || trim($validated['name']) !== $tour->name
            || ($isExternal && ($validated['external_url'] ?? null) !== $tour->external_url);
        if ($writes) {
            $this->assertMarketingUnlocked($process);
        }

        $updates = ['name' => trim($validated['name'])];

        if ($isExternal) {
            $updates['external_url'] = $this->allowedExternalUrl($validated['external_url'] ?? null);
        }

        $this->assertCoverAcceptable($request, $images);

        $oldCover = $tour->cover_path;

        if ($request->hasFile('cover')) {
            $updates['cover_path'] = $this->storeCoverOrFail($images, $tour, $request->file('cover'));
        } elseif ($request->boolean('remove_cover')) {
            $updates['cover_path'] = null;
        }

        $tour->update($updates);

        if ($oldCover && array_key_exists('cover_path', $updates) && ! HouseVirtualTour::deleteFile($tour->disk, $oldCover)) {
            return redirect()->back()->with('warning', 'Visita guardada, mas a capa anterior não foi apagada do disco; ficou registado para a equipa técnica.');
        }

        return redirect()->back()->with('success', 'Visita virtual guardada.');
    }

    public function publishVirtualTour(Request $request, $id, $tourId)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $tour = $this->findVirtualTour($house, $tourId);

        $validated = $request->validate(['is_published' => 'required|boolean']);
        $publish = (bool) $validated['is_published'];

        // Ocultar nunca é travado; publicar é pôr no anúncio.
        if ($publish) {
            $this->assertMarketingUnlocked($process);

            if (! $tour->hasContent()) {
                throw ValidationException::withMessages([
                    'is_published' => $tour->type === HouseVirtualTour::TYPE_PANORAMA
                        ? 'Carregue pelo menos uma imagem 360° antes de publicar a visita.'
                        : 'O link desta visita não é de um serviço aceite; corrija-o antes de publicar.',
                ]);
            }
        }

        $tour->update(['is_published' => $publish]);

        return redirect()->back()->with('success', $publish
            ? ($house->isPubliclyAdvertised()
                ? 'Visita publicada: já está visível na página pública do imóvel.'
                : 'Visita publicada: fica visível quando o imóvel for anunciado.')
            : 'Visita ocultada da página pública.');
    }

    public function deleteVirtualTour(Request $request, $id, $tourId)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $tour = $this->findVirtualTour($house, $tourId);

        $left = $tour->deleteWithFiles();

        return $left
            ? redirect()->back()->with('warning', 'Visita removida, mas ' . count($left) . ' ficheiro(s) não foram apagados do disco; ficou registado para a equipa técnica.')
            : redirect()->back()->with('success', 'Visita virtual removida.');
    }

    public function reorderVirtualTours(Request $request, $id)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $this->assertMarketingUnlocked($process);

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $this->applyOrder(
            $house->virtualTours()->pluck('id')->all(),
            $validated['ids'],
            fn (int $itemId) => HouseVirtualTour::where('house_id', $house->id)->whereKey($itemId)
        );

        return redirect()->back()->with('success', 'Ordem das visitas guardada.');
    }

    public function uploadVirtualTourScenes(Request $request, $id, $tourId, HouseVirtualTourImages $images)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $this->assertMarketingUnlocked($process);
        $tour = $this->findVirtualTour($house, $tourId);

        if ($tour->type !== HouseVirtualTour::TYPE_PANORAMA) {
            throw ValidationException::withMessages(['panoramas' => 'Só as visitas de panorama 360° têm imagens.']);
        }

        $request->validate([
            'panoramas' => 'required|array|min:1|max:10',
            'panoramas.*' => 'file|mimes:jpg,jpeg|max:' . HouseVirtualTourImages::SCENE_MAX_KB,
            'names' => 'nullable|array',
            'names.*' => 'nullable|string|max:120',
        ], [
            'panoramas.required' => 'Escolha pelo menos uma imagem 360°.',
            'panoramas.max' => 'Carregue no máximo 10 imagens de cada vez.',
            'panoramas.*.mimes' => 'A imagem 360° tem de ser um ficheiro JPG.',
            'panoramas.*.max' => 'Cada imagem 360° não pode exceder 40MB.',
            'names.*.max' => 'O nome da divisão não pode exceder 120 caracteres.',
        ]);

        // Todas validadas antes de guardar a primeira: um lote com uma imagem
        // fora do rácio não fica meio carregado.
        $files = $request->file('panoramas');
        $problems = [];
        foreach ($files as $index => $file) {
            if ($problem = $images->panoramaProblem($file)) {
                $problems['panoramas.' . $index] = $file->getClientOriginalName() . ': ' . $problem;
            }
        }
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }

        $names = $request->input('names', []);
        $order = (int) ($tour->scenes()->max('order') ?? -1);
        $count = $tour->scenes()->count();

        // O cabeçalho pode estar bem e o corpo não (ficheiro truncado ou
        // corrompido): só se sabe ao descomprimir. Nesse caso as divisões já
        // guardadas deste lote saem, e a resposta é um 422 com o nome do
        // ficheiro, não um 500 com meio lote carregado.
        $stored = [];
        foreach ($files as $index => $file) {
            $name = trim((string) ($names[$index] ?? ''));
            $position = ++$count;

            try {
                $stored[] = $images->storeScene($tour, $file, $name !== '' ? $name : 'Divisão ' . $position, ++$order);
            } catch (\RuntimeException $e) {
                foreach ($stored as $scene) {
                    $scene->deleteWithFiles();
                }
                Log::warning('Imagem 360° não tratada', ['tour_id' => $tour->id, 'file' => $file->getClientOriginalName(), 'error' => $e->getMessage()]);

                throw ValidationException::withMessages([
                    'panoramas.' . $index => $file->getClientOriginalName() . ': não foi possível ler a imagem (ficheiro danificado?). Nenhuma imagem deste envio foi guardada.',
                ]);
            }
        }

        // A capa por omissão é a primeira divisão: o `v=` do URL muda com isto.
        $tour->touch();

        return redirect()->back()->with('success', count($files) === 1 ? 'Imagem 360° adicionada.' : 'Imagens 360° adicionadas.');
    }

    public function renameVirtualTourScene(Request $request, $id, $tourId, $sceneId)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $this->assertMarketingUnlocked($process);
        $scene = $this->findVirtualTour($house, $tourId)->scenes()->whereKey($sceneId)->firstOrFail();

        $validated = $request->validate(['name' => 'required|string|max:120'], [
            'name.required' => 'Indique o nome da divisão.',
            'name.max' => 'O nome da divisão não pode exceder 120 caracteres.',
        ]);

        $scene->update(['name' => trim($validated['name'])]);

        return redirect()->back()->with('success', 'Divisão guardada.');
    }

    public function deleteVirtualTourScene(Request $request, $id, $tourId, $sceneId)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $scene = $this->findVirtualTour($house, $tourId)->scenes()->whereKey($sceneId)->firstOrFail();

        $left = $scene->deleteWithFiles();

        return $left
            ? redirect()->back()->with('warning', 'Divisão removida, mas os ficheiros não foram apagados do disco; ficou registado para a equipa técnica.')
            : redirect()->back()->with('success', 'Divisão removida.');
    }

    public function reorderVirtualTourScenes(Request $request, $id, $tourId)
    {
        abort_unless(Features::virtualTours(), 404);
        $this->checkAccess();
        $process = $this->findVisible($id);
        $house = $this->virtualTourHouse($process, $this->canEdit($process, 'marketing'));
        $this->assertMarketingUnlocked($process);
        $tour = $this->findVirtualTour($house, $tourId);

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $this->applyOrder(
            $tour->scenes()->pluck('id')->all(),
            $validated['ids'],
            fn (int $itemId) => HouseVirtualTourScene::where('house_virtual_tour_id', $tour->id)->whereKey($itemId)
        );

        return redirect()->back()->with('success', 'Ordem das divisões guardada.');
    }

    /**
     * Grava a ordem pedida. Tem de ser exactamente o conjunto que existe: um id
     * de outra casa, ou uma lista desactualizada (alguém removeu entretanto),
     * é recusado em vez de deixar ordens repetidas.
     */
    private function applyOrder(array $existing, array $requested, \Closure $row): void
    {
        $requested = array_map('intval', $requested);
        $sortedExisting = array_map('intval', $existing);
        $sortedRequested = $requested;
        sort($sortedExisting);
        sort($sortedRequested);

        if ($sortedExisting !== $sortedRequested) {
            throw ValidationException::withMessages([
                'ids' => 'A lista mudou entretanto. Recarregue a página e tente outra vez.',
            ]);
        }

        DB::transaction(function () use ($requested, $row) {
            foreach ($requested as $position => $itemId) {
                $row($itemId)->update(['order' => $position]);
            }
        });
    }

    // ============================================ anúncio do imóvel (LF-100243)

    /**
     * Estado da publicação no site público.
     *
     * **Tudo aqui é derivado.** Não há coluna «publicado»: a etapa do processo
     * e o interruptor da Gestão de Imóveis são a única fonte, lidos pela mesma
     * função que serve o site (`House::isPubliclyAdvertised`) e a mesma que
     * serve as fotografias. O ecrã não pode dizer «publicado» sobre um imóvel
     * que o site não mostra, porque é a mesma pergunta.
     *
     * `public_url` só existe quando o imóvel está mesmo publicado — um «Ver no
     * site» que abrisse um 404 seria o «Ver» sem destino da F3 outra vez.
     */
    /**
     * Porque é que ESTE bloco está fechado, nas palavras dele.
     *
     * Todos derivam do mesmo portão — é por isso que passam a estar abertos no
     * mesmo instante, e é isso que se deve reutilizar. O que não se reutiliza é
     * a frase escrita para outra pergunta: o cartão de etapa fala de avançar no
     * funil, e colar essa frase ao cartão de campanhas dava duas metades sobre
     * assuntos diferentes, gramaticais, que ninguém escreveu juntas.
     *
     * A causa entra **ligada** («… : falta X»), não justaposta, e a moldura —
     * a parte antes dos dois pontos — não depende de qual das condições do
     * portão falhou: a regra das campanhas não muda quando o processo avança,
     * por isso a frase sobre as campanhas também não deve mudar de assunto.
     *
     * @param string $lead o sujeito e o verbo, já concordados
     *                     («As campanhas deste imóvel só abrem»)
     */
    private function gateLockedReason(RealEstateProcess $process, string $lead): ?string
    {
        $missing = $process->gateMissingItem();

        if ($missing === null) {
            return null;
        }

        // «a L&F ter autorização» e não «o proprietário autorizar»: a causa
        // que se encaixa a seguir já nomeia o proprietário, e as duas juntas
        // davam a mesma palavra duas vezes na mesma frase.
        return $lead . ' depois de a L&F ter autorização para anunciar o imóvel: falta ' . $missing . '.';
    }

    private function advertisingPayload(RealEstateProcess $process): array
    {
        $house = $process->resolvedHouse();
        $state = $house
            ? $house->publicationState()
            : ['published' => false, 'reason' => null, 'advertising_process' => null];

        $published = $state['published'];
        $thisOne = $process->advertises();

        // O imóvel está no site por causa de OUTRO processo deste imóvel.
        //
        // Acontece a sério: assim que um processo deixa de estar activo, o
        // imóvel volta a poder ser ligado a um processo novo (re-angariação),
        // e passam a existir dois. Antes, o cartão lia só o estado do IMÓVEL e
        // mostrava a faixa verde «O imóvel está publicado no site público» com
        // link, aberta a partir de um processo **escriturado**. Verdade sobre o
        // imóvel, e falsa sobre o processo que se estava a ver.
        $otherProcess = null;
        if ($published && ! $thisOne && $state['advertising_process']) {
            $other = $state['advertising_process'];
            $otherProcess = ['number' => $other->number, 'stage' => $other->stage];
        }

        $since = null;
        if ($published && $thisOne && ($entered = $process->advertisingStartedAt())) {
            $since = ['at' => $entered, 'kind' => 'entered_stage'];
            $resumed = RealEstateProcessNote::where('real_estate_process_id', $process->id)
                ->where('note', self::ADVERTISING_RESUMED_NOTE)
                ->where('created_at', '>=', $entered)
                ->latest('id')
                ->value('created_at');
            if ($resumed) {
                $since = ['at' => \Illuminate\Support\Carbon::parse($resumed), 'kind' => 'resumed'];
            }
        }

        return [
            'advertising_stage' => RealEstateProcess::ADVERTISING_STAGE,
            'advertised_stages' => RealEstateProcess::ADVERTISED_STAGES,
            'exit_reasons' => RealEstateProcess::ADVERTISING_EXIT_REASONS,
            // A etapa DESTE processo manda publicar?
            'stage_advertises' => $thisOne,
            // O imóvel está no site (por este processo ou por outro)?
            'published' => $published,
            // É ESTE processo que o lá põe. É esta a chave que o cartão lê
            // antes de dizer «publicado».
            'published_by_this_process' => $published && $thisOne,
            'published_by_other_process' => $otherProcess,
            'property_missing' => $process->propertyMissing(),
            'blocked_reason' => $this->propertyReason($process) ?? $state['reason'],
            'since_formatted' => $since ? $since['at']->format('d-m-Y H:i') : null,
            // «entered_stage» or «resumed»: a resumed ad has NOT been on the site
            // since the stage began, and the card must not say it was.
            'since_kind' => $since['kind'] ?? null,
            'public_url' => $published && $house ? route('property-details', ['id' => $house->id]) : null,
            'photo_count' => $house ? $house->images->count() : 0,
            'has_listing_text' => (bool) $process->marketing_listing_text,
            // A palavra com que saiu (vendido / reservado / cancelado), quando já saiu.
            'exit_reason' => $process->advertisingExitReason(),
            // Suspend / resume without changing the stage (Ricardo, 25/09).
            // Only the process that is putting the house on the site can take
            // it off; only a process in an advertising stage can put it back.
            'can_suspend' => $published && $thisOne,
            // LF-100650: only what THIS process suspended (or a house nobody
            // reviewed yet, which the stage approves). A house management
            // switched off or rejected goes back on in Gestão de Imóveis.
            'can_resume' => $resumable = ($thisOne && $house && ! $house->is_active
                && ($house->resumableByProcess($process) || $house->awaitsFirstApproval())),
            // …and when it is not, the sentence that says whose it is.
            'resume_refusal' => $thisOne && $house && ! $house->is_active && ! $resumable
                ? $this->resumeRefusal($house, $process)
                : null,
            // What entering the advertising stage will do to the site, for the
            // confirmation before the move (see Detail.jsx saveStage).
            'house_vetoed' => (bool) ($house && ! $house->is_active && ! $house->awaitsFirstApproval()),
            // …and whether this process can put it back later (LF-100650).
            'house_veto_resumable' => (bool) ($house && $house->resumableByProcess($process)),
            // …and when it cannot, whose it is: the same sentence the resume
            // refusal uses (rejected / management / another process).
            'house_veto_reason' => $house && ! $house->is_active && ! $house->awaitsFirstApproval()
                && ! $house->resumableByProcess($process)
                ? $this->resumeRefusal($house, $process)
                : null,
        ];
    }

    /**
     * Take the house off the public site without leaving the advertising stage
     * (owner asked for a pause, price or photos about to change, legal hold).
     *
     * It flips the same switch as Gestão de Imóveis — `is_active`, the veto
     * `House::publicationState()` already honours — so there is one rule, not
     * a second «suspended» flag to keep in sync. The reason goes to the
     * process notes, which is where the team reads what happened and when.
     */
    public function suspendAdvertising(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para gerir o anúncio deste processo.');
        }

        $validated = $request->validate(
            ['reason' => 'required|string|max:500'],
            ['reason.required' => 'Diz porque é que o anúncio fica suspenso.']
        );

        $house = $process->resolvedHouse();
        $state = $house?->publicationState();
        if (! $house || ! $process->advertises() || ! $state['published']
            || (int) $state['advertising_process']?->id !== (int) $process->id) {
            throw ValidationException::withMessages([
                'reason' => 'Este processo não tem o imóvel publicado no site, por isso não há anúncio para suspender.',
            ]);
        }

        DB::transaction(function () use ($process, $house, $validated) {
            // LF-100650: recorded as THIS process's suspension, the only
            // switch-off its «Voltar a publicar» may undo.
            $house->deactivate(House::DEACTIVATED_BY_PROCESS, (int) $process->id);
            RealEstateProcessNote::create([
                'real_estate_process_id' => $process->id,
                'user_id' => Auth::id(),
                'note' => 'Anúncio suspenso — o imóvel saiu do site público. Motivo: ' . $validated['reason'],
            ]);
        });

        return redirect()->back()->with('success', 'Anúncio suspenso. O imóvel saiu do site público.');
    }

    /** The note «Voltar a publicar» writes; the card's «Desde …» reads it back. */
    public const ADVERTISING_RESUMED_NOTE = 'Anúncio retomado — o imóvel voltou ao site público.';

    /** Put a suspended advertisement back on the site (same switch). */
    public function resumeAdvertising(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para gerir o anúncio deste processo.');
        }

        $house = $process->resolvedHouse();
        if (! $house || ! $process->advertises() || $house->is_active) {
            throw ValidationException::withMessages([
                'reason' => 'Só se volta a publicar um anúncio suspenso de um processo em «' . RealEstateProcess::ADVERTISING_STAGE . '».',
            ]);
        }

        // LF-100650: the process only undoes its own «Suspender anúncio». A
        // house management switched off or rejected is management's to put
        // back; a house nobody reviewed yet is approved on the way, like
        // entering the stage does.
        $neverReviewed = $house->awaitsFirstApproval();
        if (! $neverReviewed && ! $house->resumableByProcess($process)) {
            throw ValidationException::withMessages(['reason' => $this->resumeRefusal($house, $process)]);
        }

        // LF-1502: voltar ao site é passar a publicada — o mesmo certificado.
        if (! $house->mayBePublished()) {
            throw ValidationException::withMessages(['reason' => House::ENERGY_CERTIFICATE_STAGE_REFUSAL]);
        }

        DB::transaction(function () use ($process, $house, $neverReviewed) {
            if ($neverReviewed) {
                $house->approveForAdvertising();
            } else {
                $house->update(['is_active' => true]);
            }
            RealEstateProcessNote::create([
                'real_estate_process_id' => $process->id,
                'user_id' => Auth::id(),
                'note' => self::ADVERTISING_RESUMED_NOTE,
            ]);
        });

        return redirect()->back()->with('success', 'Anúncio retomado. O imóvel voltou ao site público.');
    }

    /** Why «Voltar a publicar» is not this process's to press (LF-100650). */
    private function resumeRefusal(House $house, RealEstateProcess $process): string
    {
        if ($house->status === 'rejected' || $house->deactivated_by === House::DEACTIVATED_BY_REJECTION) {
            return 'O imóvel foi rejeitado em Gestão de Imóveis. Só a gestão o pode aprovar e voltar a pôr no site.';
        }

        if ($house->deactivated_by === House::DEACTIVATED_BY_PROCESS
            && (int) $house->deactivated_by_process_id !== (int) $process->id) {
            // LF-100650 (validation): a house has one active process at a time,
            // so the one that suspended it is usually closed (or deleted) and can
            // no longer resume it; then only management can.
            $suspender = RealEstateProcess::find($house->deactivated_by_process_id);

            return $suspender && $suspender->advertises()
                ? 'O anúncio foi suspenso por outro processo deste imóvel; só esse processo o pode retomar.'
                : 'O anúncio foi suspenso por um processo anterior deste imóvel, que já não está ativo. Só a gestão o pode voltar a ativar, em Gestão de Imóveis.';
        }

        return 'O imóvel está desativado em Gestão de Imóveis. Só a gestão o pode voltar a ativar.';
    }

    /**
     * «Não há imóvel» tem duas causas e elas não são a mesma coisa: o processo
     * nunca teve imóvel, ou tinha e ele foi apagado. Dizer a segunda com a
     * frase da primeira é afirmar um passado que não aconteceu.
     */
    private function propertyReason(RealEstateProcess $process): ?string
    {
        if ($process->propertyMissing()) {
            return 'O imóvel deste processo foi apagado na Gestão de Imóveis, '
                . 'por isso não há nada publicado nem nada para publicar.';
        }

        if (! $process->house_id) {
            return 'O processo não tem imóvel associado, por isso não há nada para publicar.';
        }

        return null;
    }

    // ================================================ campanhas (LF-100243)

    /** `leads.capture_channel` das leads registadas a partir de uma campanha. */
    public const CAMPAIGN_LEAD_CHANNEL = 'campanha_imobiliario';

    /**
     * Quantas leads desta campanha é que QUEM ESTÁ A OLHAR vê no Centro de
     * Leads — a única contagem que o módulo mostra.
     *
     * Uma função só, usada pelo cartão e pela frase do apagar: era assim que
     * as duas deixavam de poder discordar.
     */
    private function visibleLeadCount(RealEstateCampaign $campaign): int
    {
        return $campaign->leads()->visibleTo(Auth::user())->count();
    }

    private function campaignsPayload(RealEstateProcess $process): array
    {
        // A MESMA regra de visibilidade do Centro de Leads (Lead::visibleTo).
        // Sem isto o cartão mostrava leads que o Centro de Leads esconde ao
        // mesmo utilizador — medido: Gestor(a) de Imobiliário via 1 aqui e 0
        // lá. Dois ecrãs a discordar sobre o que um papel pode ver é como se
        // contorna uma regra de visibilidade sem ninguém dar por isso, e é
        // também o que fazia o «Analisar leads» levar de uma lista com gente
        // para uma faixa a dizer «(0)».
        $scopeIds = Lead::visibleScopeIds(Auth::user());

        return $process->campaigns->map(function (RealEstateCampaign $c) use ($scopeIds) {
            $leads = $c->leads()->visibleToScopeIds($scopeIds)->get();

            return [
                'id' => $c->id,
                'name' => $c->name,
                'channel' => $c->channel,
                'channel_label' => $c->channelLabel(),
                'investment' => $c->investment !== null ? (float) $c->investment : null,
                'investment_formatted' => $c->investment !== null
                    ? number_format((float) $c->investment, 2, ',', '.') . ' €'
                    : null,
                'starts_at' => $c->starts_at?->toDateString(),
                'ends_at' => $c->ends_at?->toDateString(),
                'starts_at_formatted' => $c->starts_at?->format('d-m-Y'),
                'ends_at_formatted' => $c->ends_at?->format('d-m-Y'),
                'notes' => $c->notes,
                // Estado e contagem DERIVADOS — ver RealEstateCampaign.
                'status' => $c->status(),
                'status_label' => $c->statusLabel(),
                'created_by' => $c->creator?->name,
                'created_at_formatted' => $c->created_at?->format('d-m-Y H:i'),
                'leads' => $leads->map(fn (Lead $l) => [
                    'id' => $l->id,
                    'name' => $l->name,
                    'status' => $l->status,
                    'status_label' => Lead::statusLabel($l->status),
                    'created_at_formatted' => $l->created_at?->format('d-m-Y'),
                ])->values(),
                'leads_count' => $leads->count(),
                'leads_url' => route('leads.index', ['campanha' => $c->id]),
            ];
        })->values()->all();
    }

    /** Regista uma campanha à mão — sem integração nenhuma (André, 06/09). */
    public function storeCampaign(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para gerir campanhas neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $process->campaigns()->create($this->validateCampaign($request, $process) + ['created_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Campanha registada.');
    }

    public function updateCampaign(Request $request, $id, $campaignId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para gerir campanhas neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $campaign = $process->campaigns()->whereKey($campaignId)->firstOrFail();
        $campaign->update($this->validateCampaign($request, $process));

        return redirect()->back()->with('success', 'Campanha actualizada.');
    }

    public function deleteCampaign(Request $request, $id, $campaignId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para gerir campanhas neste processo.');
        }

        $campaign = $process->campaigns()->whereKey($campaignId)->firstOrFail();
        // Apagar a campanha NUNCA apaga leads (nullOnDelete): uma lead é uma
        // pessoa que pediu contacto e não desaparece porque o registo da
        // campanha foi corrigido.
        //
        // A contagem é a MESMA que o cartão mostrou — `visibleLeadCount()`, com
        // o escopo do Centro de Leads. A caixa de confirmação do browser usa o
        // `leads_count` do payload, que já era escopado desde o M4, e esta
        // frase contava sem escopo: a mesma frase, duas aritméticas. Medido
        // com um Gestor(a) de Imobiliário, a caixa não dizia nada sobre leads e
        // o flash a seguir dizia «A lead que tinha fica no Centro de Leads».
        //
        // Escopado e não o total, porque é o número que quem está a ler pode
        // verificar: mandá-lo procurar uma lead que o Centro de Leads lhe
        // esconde seria um beco sem saída, e é a regra do M4 outra vez.
        $leads = $this->visibleLeadCount($campaign);
        $campaign->delete();

        return redirect()->back()->with('success', 'Campanha removida.' . match (true) {
            $leads === 0 => '',
            $leads === 1 => ' A lead que tinha fica no Centro de Leads, sem campanha associada.',
            default => ' As ' . $leads . ' leads que tinha ficam no Centro de Leads, sem campanha associada.',
        });
    }

    /**
     * The earliest date a campaign of this process can carry: the day the
     * process was created (Ricardo, 25/09). A campaign for this house cannot
     * predate the process that took the house on — but it CAN predate today,
     * because campaigns are registered by hand and often after they start.
     */
    private function campaignMinDate(RealEstateProcess $process): string
    {
        return $process->created_at->toDateString();
    }

    private function validateCampaign(Request $request, RealEstateProcess $process): array
    {
        $min = $this->campaignMinDate($process);
        $minLabel = $process->created_at->format('d-m-Y');

        return $request->validate([
            'name' => 'required|string|max:160',
            'channel' => 'required|in:' . implode(',', RealEstateCampaign::CHANNELS),
            'investment' => 'nullable|numeric|min:0|max:9999999.99',
            'starts_at' => 'nullable|date|after_or_equal:' . $min,
            'ends_at' => 'nullable|date|after_or_equal:' . $min . '|after_or_equal:starts_at',
            'notes' => 'nullable|string|max:2000',
        ], [
            'name.required' => 'Dá um nome à campanha.',
            'channel.required' => 'Escolhe o canal da campanha.',
            'channel.in' => 'Canal desconhecido.',
            'investment.numeric' => 'O investimento tem de ser um número.',
            'starts_at.after_or_equal' => 'O início não pode ser anterior à abertura do processo (' . $minLabel . ').',
            'ends_at.after_or_equal' => 'A data de fim não pode ser anterior à de início nem à abertura do processo (' . $minLabel . ').',
            'notes.max' => 'As notas não podem exceder 2000 caracteres.',
        ]);
    }

    /**
     * Uma lead que chegou por esta campanha.
     *
     * **Vai para o Centro de Leads** (LF-311) e não para uma tabela nova — é o
     * que o cartão pede. Fica uma `leads` como qualquer outra, com o mesmo
     * funil, a mesma visibilidade e o mesmo histórico; a campanha é só a
     * origem (`real_estate_campaign_id`).
     */
    public function storeCampaignLead(Request $request, $id, $campaignId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para registar leads neste processo.');
        }

        // Registar uma lead é uma ESCRITA no marketing do imóvel, e segue o
        // mesmo portão que registar a campanha: sem RGPD e contrato não se
        // trabalha o anúncio deste imóvel. (Apagar continua isento, como no
        // resto do cartão — tirar do ar tem de funcionar sempre.)
        $this->assertMarketingUnlocked($process);

        $campaign = $process->campaigns()->whereKey($campaignId)->firstOrFail();

        $validated = $request->validate([
            'name' => 'required|string|max:160',
            'email' => 'nullable|email|max:190',
            // A Portuguese number: 9 digits once spaces and a 00351 / +351
            // prefix are removed (Ricardo, 25/09 — an 8-digit number went in
            // and was stored as «+91111111»).
            'phone' => ['nullable', 'string', 'max:40', function ($attribute, $value, $fail) {
                $digits = Lead::normalisePhone($value);
                if ($digits !== null && ! preg_match('/^\d{9}$/', $digits)) {
                    $fail('O telefone tem de ter 9 dígitos (ex.: 912 345 678).');
                }
            }],
            'notes' => 'nullable|string|max:2000',
        ], [
            'name.required' => 'Escreve o nome da pessoa.',
            'email.email' => 'O email não parece válido.',
        ]);

        if (! ($validated['email'] ?? null) && ! ($validated['phone'] ?? null)) {
            throw ValidationException::withMessages([
                'email' => 'Dá pelo menos um contacto — email ou telefone —, senão a lead não é contactável.',
            ]);
        }

        $consultant = $process->responsibleConsultant();

        $lead = Lead::create([
            'source' => 'pessoal',
            'capture_channel' => self::CAMPAIGN_LEAD_CHANNEL,
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'phone_normalized' => Lead::normalisePhone($validated['phone'] ?? null),
            'interest' => 'imobiliario',
            'status' => 'novo',
            'owner_id' => $consultant?->id,
            'assigned_consultant_id' => $consultant?->id,
            'created_by_id' => Auth::id(),
            'notes' => $validated['notes'] ?? null,
            'real_estate_campaign_id' => $campaign->id,
        ]);

        // The lead is the consultant's now; if someone else registered it,
        // the consultant would otherwise only find it by chance.
        if ($consultant && (int) $consultant->id !== (int) Auth::id()) {
            $consultant->notify(new \App\Notifications\RealEstateCampaignLeadNotification([
                'lead_id' => $lead->id,
                'lead_name' => $lead->name,
                'campaign_name' => $campaign->name,
                'process_number' => $process->number,
            ], $lead));
        }

        return redirect()->back()->with('success', 'Lead registada no Centro de Leads.');
    }

    // =================================================== flyers (LF-100243)

    private function flyersPayload(RealEstateProcess $process): array
    {
        $house = $process->resolvedHouse();
        $missing = $process->propertyMissing();

        return $process->flyers->map(function (RealEstateFlyer $f) use ($process, $house, $missing) {
            $hero = $f->heroImage;

            return [
                'id' => $f->id,
                'template' => $f->template,
                'template_label' => RealEstateFlyer::TEMPLATE_LABELS[$f->template] ?? $f->template,
                'fields' => $f->fields,
                'hero_house_image_id' => $f->hero_house_image_id,
                'hero_src' => $hero?->url,
                // Porque é que o flyer não tem fotografia, quando não tem.
                // NÃO se diz «a fotografia escolhida foi removida»: apagar uma
                // fotografia põe esta coluna a null (nullOnDelete) e o flyer
                // deixa de ter maneira de saber se alguma vez teve uma. Seria
                // uma frase que não se consegue sustentar. O que se diz é o que
                // se sabe — não há fotografia — e o que fazer a seguir.
                'hero_status' => $hero
                    ? 'ok'
                    : (($house && $house->images->isNotEmpty()) ? 'none_chosen' : 'no_photos'),
                // O que mudou no imóvel desde que este flyer foi gravado.
                // Vazio = está de acordo. Nunca se AFIRMA que está.
                'changes' => $f->changesSinceSnapshot($house),
                // E «não há imóvel» não é «mudou tudo»: o ecrã diz que o
                // imóvel foi apagado, em vez de listar sete campos a «—».
                'property_missing' => $missing,
                'created_by' => $f->creator?->name,
                'updated_by' => $f->editor?->name,
                'updated_at_formatted' => $f->updated_at?->format('d-m-Y H:i'),
                'print_url' => route('real-estate.process.print-flyer', ['id' => $process->id, 'flyerId' => $f->id]),
            ];
        })->values()->all();
    }

    public function storeFlyer(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para criar flyers neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $validated = $request->validate([
            'template' => 'required|in:' . implode(',', RealEstateFlyer::TEMPLATES),
        ], ['template.in' => 'Modelo de flyer desconhecido.']);

        $house = $process->resolvedHouse();

        if (! $house) {
            throw ValidationException::withMessages([
                'template' => 'O processo não tem imóvel associado, por isso não há dados para preencher o flyer.',
            ]);
        }

        // O flyer nasce PREENCHIDO a partir do imóvel (decisão do André,
        // 22/09) — o consultor edita o criativo por cima, não começa em branco.
        $flyer = $process->flyers()->create([
            'template' => $validated['template'],
            'fields' => RealEstateFlyer::defaultFields($process, $house),
            'source_snapshot' => RealEstateFlyer::snapshotOf($house),
            'hero_house_image_id' => $house->images->first()?->id,
            'created_by' => Auth::id(),
            // No `updated_by` yet: the card reads it as «Editado por», and a
            // flyer nobody has edited must say «Criado por».
        ]);

        return redirect()->back()->with('success',
            'Flyer «' . (RealEstateFlyer::TEMPLATE_LABELS[$flyer->template] ?? $flyer->template)
            . '» criado com os dados do imóvel. Edita o criativo à vontade.');
    }

    public function updateFlyer(Request $request, $id, $flyerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar flyers neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $flyer = $process->flyers()->whereKey($flyerId)->firstOrFail();
        $house = $process->resolvedHouse();

        $rules = [
            'template' => 'required|in:' . implode(',', RealEstateFlyer::TEMPLATES),
            'hero_house_image_id' => 'nullable|integer',
            'specs' => 'nullable|array|max:' . RealEstateFlyer::MAX_SPECS,
            'specs.*.label' => 'nullable|string|max:40',
            'specs.*.value' => 'nullable|string|max:40',
        ];
        foreach (RealEstateFlyer::FIELD_MAX as $field => $max) {
            $rules[$field] = 'nullable|string|max:' . $max;
        }

        $validated = $request->validate($rules, [
            'template.in' => 'Modelo de flyer desconhecido.',
            'specs.max' => 'O flyer leva no máximo ' . RealEstateFlyer::MAX_SPECS . ' características.',
        ]);

        $heroId = $validated['hero_house_image_id'] ?? null;
        if ($heroId !== null) {
            // A fotografia tem de ser DESTE imóvel — senão um id qualquer punha
            // a fotografia de outra casa no flyer.
            $belongs = $house && $house->images->contains(fn ($i) => (int) $i->id === (int) $heroId);
            if (! $belongs) {
                throw ValidationException::withMessages([
                    'hero_house_image_id' => 'Essa fotografia não é deste imóvel.',
                ]);
            }
        }

        $fields = [];
        foreach (array_keys(RealEstateFlyer::FIELD_MAX) as $field) {
            $fields[$field] = (string) ($validated[$field] ?? '');
        }
        $fields['specs'] = collect($validated['specs'] ?? [])
            ->map(fn ($s) => ['label' => trim((string) ($s['label'] ?? '')), 'value' => trim((string) ($s['value'] ?? ''))])
            ->filter(fn ($s) => $s['label'] !== '' || $s['value'] !== '')
            ->values()
            ->all();

        $flyer->update([
            'template' => $validated['template'],
            'fields' => $fields,
            // A fotografia dos dados é refeita ao gravar: o consultor acabou de
            // olhar para o imóvel e decidir. É a MESMA função que a comparação
            // usa (RealEstateFlyer::snapshotOf) — duas seriam o H2 da F3.
            'source_snapshot' => RealEstateFlyer::snapshotOf($house),
            'hero_house_image_id' => $heroId,
            'updated_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Flyer guardado.');
    }

    public function deleteFlyer(Request $request, $id, $flyerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para apagar flyers neste processo.');
        }

        $process->flyers()->whereKey($flyerId)->firstOrFail()->delete();

        return redirect()->back()->with('success', 'Flyer removido.');
    }

    // ============================== publicações para redes sociais (LF-100460)

    private function socialPostsPayload(RealEstateProcess $process): array
    {
        $house = $process->resolvedHouse();
        $missing = $process->propertyMissing();

        return $process->socialPosts->map(function (RealEstateSocialPost $p) use ($house, $missing) {
            $hero = $p->heroImage;
            [$width, $height] = RealEstateSocialPost::FORMATS[$p->format] ?? RealEstateSocialPost::FORMATS['square'];

            return [
                'id' => $p->id,
                'format' => $p->format,
                'format_label' => RealEstateSocialPost::FORMAT_LABELS[$p->format] ?? $p->format,
                'width' => $width,
                'height' => $height,
                'fields' => $p->fields,
                'caption' => (string) $p->caption,
                'hero_house_image_id' => $hero?->id,
                'hero_src' => $hero?->url,
                // A mesma frase dos flyers: diz o que se sabe.
                'hero_status' => $hero
                    ? 'ok'
                    : (($house && $house->images->isNotEmpty()) ? 'none_chosen' : 'no_photos'),
                'changes' => $p->changesSinceSnapshot($house),
                'property_missing' => $missing,
                'created_by' => $p->creator?->name,
                'updated_by' => $p->editor?->name,
                'updated_at_formatted' => $p->updated_at?->format('d-m-Y H:i'),
            ];
        })->values()->all();
    }

    public function storeSocialPost(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para criar publicações neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $validated = $request->validate([
            'format' => 'required|in:' . implode(',', array_keys(RealEstateSocialPost::FORMATS)),
        ], ['format.in' => 'Formato de publicação desconhecido.']);

        $house = $process->resolvedHouse();
        if (! $house) {
            throw ValidationException::withMessages([
                'format' => 'O processo não tem imóvel associado, por isso não há dados para preencher a publicação.',
            ]);
        }

        $process->socialPosts()->create([
            'format' => $validated['format'],
            'fields' => RealEstateSocialPost::defaultFields($process, $house),
            'caption' => RealEstateSocialPost::defaultCaption($process, $house),
            'source_snapshot' => RealEstateFlyer::snapshotOf($house),
            'hero_house_image_id' => $house->images->first()?->id,
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success',
            'Publicação «' . RealEstateSocialPost::FORMAT_LABELS[$validated['format']] . '» criada com os dados do imóvel. Edita a imagem e a legenda à vontade.');
    }

    public function updateSocialPost(Request $request, $id, $postId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para editar publicações neste processo.');
        }
        $this->assertMarketingUnlocked($process);

        $post = $process->socialPosts()->whereKey($postId)->firstOrFail();
        $house = $process->resolvedHouse();

        $rules = [
            'format' => 'required|in:' . implode(',', array_keys(RealEstateSocialPost::FORMATS)),
            'hero_house_image_id' => 'nullable|integer',
            'caption' => 'nullable|string|max:' . RealEstateSocialPost::CAPTION_MAX,
        ];
        foreach (RealEstateSocialPost::FIELD_MAX as $field => $max) {
            $rules[$field] = 'nullable|string|max:' . $max;
        }
        $validated = $request->validate($rules, [
            'format.in' => 'Formato de publicação desconhecido.',
            'caption.max' => 'A legenda passa dos ' . RealEstateSocialPost::CAPTION_MAX . ' caracteres que o Instagram aceita.',
        ]);

        $heroId = $validated['hero_house_image_id'] ?? null;
        if ($heroId !== null) {
            // A fotografia tem de ser DESTE imóvel (a mesma regra dos flyers).
            $belongs = $house && $house->images->contains(fn ($i) => (int) $i->id === (int) $heroId);
            if (! $belongs) {
                throw ValidationException::withMessages([
                    'hero_house_image_id' => 'Essa fotografia não é deste imóvel.',
                ]);
            }
        }

        $fields = [];
        foreach (array_keys(RealEstateSocialPost::FIELD_MAX) as $field) {
            $fields[$field] = (string) ($validated[$field] ?? '');
        }

        $post->update([
            'format' => $validated['format'],
            'fields' => $fields,
            'caption' => (string) ($validated['caption'] ?? ''),
            'source_snapshot' => RealEstateFlyer::snapshotOf($house),
            'hero_house_image_id' => $heroId,
            'updated_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Publicação guardada.');
    }

    public function deleteSocialPost(Request $request, $id, $postId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'marketing')) {
            abort(403, 'Não tens permissão para apagar publicações neste processo.');
        }

        $process->socialPosts()->whereKey($postId)->firstOrFail()->delete();

        return redirect()->back()->with('success', 'Publicação removida.');
    }

    /**
     * A página do flyer, sozinha e pronta a imprimir.
     *
     * O «formato à escolha do consultor» (Margarida, 09/09) é, nesta fatia, o
     * que o browser já sabe fazer: imprimir ou guardar como PDF. Não há
     * gerador de imagem do lado do servidor, e não se finge que há.
     */
    public function printFlyer(Request $request, $id, $flyerId): Response
    {
        $this->checkAccess();
        $process = $this->scopedQuery()->with(['house.images'])->findOrFail($id);
        $flyer = $process->flyers()->whereKey($flyerId)->firstOrFail();
        $house = $process->resolvedHouse();
        $hero = $flyer->heroImage;

        return Inertia::render('RealEstateProcesses/FlyerPrint', [
            'flyer' => [
                'id' => $flyer->id,
                'template' => $flyer->template,
                'template_label' => RealEstateFlyer::TEMPLATE_LABELS[$flyer->template] ?? $flyer->template,
                'fields' => $flyer->fields,
                'hero_src' => $hero?->url,
                'hero_status' => $hero
                    ? 'ok'
                    : (($house && $house->images->isNotEmpty()) ? 'none_chosen' : 'no_photos'),
                'changes' => $flyer->changesSinceSnapshot($house),
                'property_missing' => $process->propertyMissing(),
            ],
            'photos' => $house ? $house->images->map(fn ($i) => ['id' => $i->id, 'src' => $i->url])->values() : [],
            'process' => ['id' => $process->id, 'number' => $process->number],
        ]);
    }

    /**
     * The whole CPCV — generated part plus the consultant's clauses — alone on
     * a page to print or save as PDF, the same way the flyers are printed.
     */
    public function printCpcv($id): Response
    {
        $this->checkAccess();
        $process = $this->scopedQuery()->findOrFail($id);
        $deal = $process->dealOffer();
        $cpcv = $process->cpcv;

        return Inertia::render('RealEstateProcesses/CpcvPrint', [
            'process' => ['id' => $process->id, 'number' => $process->number],
            'sections' => RealEstateCpcv::generatedSections($process, $deal, $cpcv),
            'clauses' => $cpcv?->clauseList() ?: [],
            'deal_is_live' => $deal ? $deal->isLive() : null,
            'deal_status_label' => $deal?->statusLabel(),
            'changes_since_snapshot' => $cpcv ? $cpcv->changesSinceSnapshot($process, $deal) : [],
            'viewer_is_validator' => Auth::user()->hasRole('CEO'),
        ]);
    }

    // ============================================ propostas de compra (F5, LF-100244)

    /**
     * As propostas deste processo, para o ecrã.
     *
     * **A diferença face ao preço pedido é calculada aqui, ao vivo**, contra o
     * preço que o imóvel tem agora. Não há coluna `diferenca` e não pode
     * haver: um preço revisto tornaria todas as diferenças guardadas falsas no
     * mesmo instante, e continuariam a ser mostradas como verdadeiras.
     */
    private function offersPayload(RealEstateProcess $process): array
    {
        $house = $process->resolvedHouse();
        $asking = $house?->askingPrice();
        $choice = $process->activeOfferChoiceRequest();
        $chosenId = $choice?->chosen_offer_id;
        $sentIds = array_map('intval', array_column((array) ($choice?->offers_snapshot ?: []), 'id'));
        $link = RealEstateOfferLink::activeFor($process);

        $offers = $process->offers->map(function (RealEstateOffer $offer) use ($asking, $chosenId, $sentIds) {
            $diff = $offer->differenceAgainst($asking);
            $priceChange = $offer->askingPriceChange($asking);

            return [
                'id' => $offer->id,
                'buyer_name' => $offer->buyer_name,
                'buyer_email' => $offer->buyer_email,
                'buyer_phone' => $offer->buyer_phone,
                'buyer_nif' => $offer->buyer_nif,
                'amount' => (float) $offer->amount,
                'amount_formatted' => number_format((float) $offer->amount, 2, ',', ' ') . ' €',
                'source' => $offer->source,
                'source_label' => RealEstateOffer::SOURCE_LABELS[$offer->source] ?? $offer->source,
                'wants_our_credit' => $offer->wants_our_credit,
                'message' => $offer->message,
                'consultant_notes' => $offer->consultant_notes,
                'received_at_formatted' => $offer->received_at?->format('d-m-Y H:i'),
                'status' => $offer->status(),
                'status_label' => $offer->statusLabel(),
                'awaits_registration' => $offer->awaitsRegistration(),
                'registered_at_formatted' => $offer->registered_at?->format('d-m-Y H:i'),
                'registered_by' => $offer->registrar?->name,
                'rejection_reason' => $offer->rejection_reason,
                'withdrawal_reason' => $offer->withdrawal_reason,
                'accepted_at_formatted' => $offer->accepted_at?->format('d-m-Y H:i'),
                // Diferença face ao preço PEDIDO, agora. Null quando não há preço.
                'difference' => $diff,
                'difference_formatted' => $diff
                    ? (($diff['amount'] >= 0 ? '+' : '−') . number_format(abs($diff['amount']), 2, ',', ' ') . ' € ('
                        . ($diff['pct'] >= 0 ? '+' : '−') . number_format(abs($diff['pct']), 2, ',', ' ') . '%)')
                    : null,
                // O preço pedido mudou desde que esta proposta entrou?
                'asking_price_change' => $priceChange,
                'chosen_by_owner' => (int) $chosenId === (int) $offer->id,
                'sent_to_owner' => in_array((int) $offer->id, $sentIds, true),
            ];
        })->values()->all();

        return [
            'asking_price' => $asking,
            'asking_price_formatted' => $asking !== null ? number_format($asking, 2, ',', ' ') . ' €' : null,
            'items' => $offers,
            'awaiting_registration' => $process->offers->filter(fn (RealEstateOffer $o) => $o->awaitsRegistration())->count(),
            'live_count' => $process->offers->filter(fn (RealEstateOffer $o) => $o->isLive())->count(),
            'register_url' => route('real-estate.process.offer-register', ['id' => $process->id]),
            // Same sentence the refused actions return: the card hides the
            // create/send buttons instead of offering a click that fails.
            'locked_reason' => $process->offersBlockReason(),
            // LF-100385 — «CPCV» stays manual; the card suggests it after an
            // accepted offer, while the property is still advertised.
            'still_advertised' => $process->advertises(),
            'link' => $link ? [
                'id' => $link->id,
                'url' => $link->publicUrl(),
                'created_at_formatted' => $link->created_at?->format('d-m-Y H:i'),
                'created_by' => $link->creator?->name,
                // O link só recolhe propostas enquanto o imóvel estiver
                // anunciado: a página pública fecha-se sozinha fora disso, e
                // dizê-lo aqui evita o consultor partilhar um link morto.
                'collecting' => $process->advertises(),
            ] : null,
            'choice' => $choice ? [
                'id' => $choice->id,
                'url' => $choice->publicUrl(),
                'sent_at_formatted' => $choice->sent_at?->format('d-m-Y H:i'),
                'email_sent' => $choice->sent_at !== null,
                'offers_count' => count((array) ($choice->offers_snapshot ?: [])),
                'chosen_offer_id' => $choice->chosen_offer_id,
                'chosen_at_formatted' => $choice->chosen_at?->format('d-m-Y H:i'),
                'awaits_acknowledgement' => $choice->awaitsAcknowledgement(),
                'acknowledged_at_formatted' => $choice->acknowledged_at?->format('d-m-Y H:i'),
                // Propostas registadas que NÃO foram nesta lista: é isto que
                // diz ao consultor que a lista do proprietário está velha.
                'not_sent_count' => $process->offers
                    ->filter(fn (RealEstateOffer $o) => $o->isLive() && ! in_array((int) $o->id, $sentIds, true))
                    ->count(),
            ] : null,
        ];
    }

    /** Guarda de etapa: as propostas só se trabalham depois de o imóvel ser anunciado. */
    private function assertOffersUnlocked(RealEstateProcess $process): void
    {
        if ($reason = $process->offersBlockReason()) {
            throw ValidationException::withMessages(['offers' => $reason]);
        }
    }

    private function findOffer(RealEstateProcess $process, $offerId): RealEstateOffer
    {
        return $process->offers()->whereKey($offerId)->firstOrFail();
    }

    /** A entrada manual: a outra via da Q5. Nasce REGISTADA — quem a escreveu foi o consultor. */
    public function storeOffer(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }
        $this->assertOffersUnlocked($process);

        $validated = $this->validateOffer($request);
        $house = $process->resolvedHouse();

        $process->offers()->create($validated + [
            'source' => RealEstateOffer::SOURCE_CONSULTANT,
            'asking_price_snapshot' => $house?->askingPrice(),
            'received_at' => $validated['received_at'] ?? now(),
            'registered_at' => now(),
            'registered_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Proposta registada.');
    }

    public function updateOffer(Request $request, $id, $offerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }

        $offer = $this->findOffer($process, $offerId);

        // Uma proposta fechada não se edita: aceite, recusada ou retirada, o
        // que está escrito é o que aconteceu.
        if (in_array($offer->status(), ['aceite', 'recusada', 'retirada'], true)) {
            throw ValidationException::withMessages([
                'offers' => 'Esta proposta já está ' . mb_strtolower($offer->statusLabel()) . ' e não se altera.',
            ]);
        }

        $offer->update($this->validateOffer($request));

        return redirect()->back()->with('success', 'Proposta actualizada.');
    }

    /**
     * O acto que transforma «recebida» em «registada».
     *
     * É o coração da regra desta fatia. Uma proposta que chegou pelo link
     * público não conta para nada até um consultor, autenticado, carregar
     * aqui — antes disso não vai ao proprietário, não pode ser aceite e não
     * dá origem a CPCV nenhum.
     */
    public function registerOffer(Request $request, $id, $offerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }
        $this->assertOffersUnlocked($process);

        $offer = $this->findOffer($process, $offerId);

        if (! $offer->awaitsRegistration()) {
            throw ValidationException::withMessages([
                'offers' => 'Esta proposta já não está à espera de registo (' . mb_strtolower($offer->statusLabel()) . ').',
            ]);
        }

        // LF-100384 — the NIF typed here goes into the CPCV, so it follows the
        // app's NIF rule (NifInput): 9 digits, or 5–20 letters/digits when the
        // consultant marks it as foreign.
        $foreign = $request->boolean('buyer_nif_foreign');
        $validated = $request->validate([
            'consultant_notes' => 'nullable|string|max:2000',
            'buyer_nif_foreign' => 'nullable|boolean',
            'buyer_nif' => $foreign
                ? ['nullable', 'string', 'regex:/^[A-Za-z0-9]{5,20}$/']
                : ['nullable', 'string', 'regex:/^\d{9}$/'],
        ], [
            'buyer_nif.regex' => $foreign
                ? 'O NIF estrangeiro deve ter entre 5 e 20 letras ou números.'
                : 'O NIF deve ter exatamente 9 dígitos.',
        ]);

        $offer->update([
            'registered_at' => now(),
            'registered_by' => Auth::id(),
            // The registration dialog shows the current values: a field that
            // is sent replaces them (empty clears), one left out keeps them.
            'consultant_notes' => $request->has('consultant_notes') ? ($validated['consultant_notes'] ?? null) : $offer->consultant_notes,
            'buyer_nif' => $request->has('buyer_nif') ? ($validated['buyer_nif'] ?? null) : $offer->buyer_nif,
        ]);

        return redirect()->back()->with('success', 'Proposta registada. Já pode ir ao proprietário.');
    }

    /** O consultor descarta uma proposta (spam, valor irrealista, duplicada). */
    public function rejectOffer(Request $request, $id, $offerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }

        $offer = $this->findOffer($process, $offerId);

        if (in_array($offer->status(), ['recusada', 'retirada'], true)) {
            throw ValidationException::withMessages(['offers' => 'Esta proposta já está fechada.']);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ], ['reason.required' => 'Escreve porque é que recusas esta proposta — fica no registo.']);

        $offer->update([
            'rejected_at' => now(),
            'rejected_by' => Auth::id(),
            'rejection_reason' => $validated['reason'],
        ]);

        return redirect()->back()->with('success', 'Proposta recusada.');
    }

    /** O comprador desistiu: regista-se, não se apaga. */
    public function withdrawOffer(Request $request, $id, $offerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }

        $offer = $this->findOffer($process, $offerId);

        if (in_array($offer->status(), ['recusada', 'retirada'], true)) {
            throw ValidationException::withMessages(['offers' => 'Esta proposta já está fechada.']);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $offer->update([
            'withdrawn_at' => now(),
            'withdrawn_by' => Auth::id(),
            'withdrawal_reason' => $validated['reason'] ?? null,
        ]);

        return redirect()->back()->with('success', 'Proposta marcada como retirada.');
    }

    /**
     * O consultor regista a aceitação.
     *
     * Normalmente depois de o proprietário escolher — mas não obrigatoriamente
     * (uma decisão tomada ao telefone é igualmente válida, e travá-la aqui
     * obrigaria a fabricar uma escolha por link que não aconteceu). O que o
     * ecrã faz é avisar quando se aceita uma proposta diferente da escolhida.
     */
    public function acceptOffer(Request $request, $id, $offerId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }
        $this->assertOffersUnlocked($process);

        $offer = $this->findOffer($process, $offerId);

        if (! $offer->isLive()) {
            throw ValidationException::withMessages([
                'offers' => 'Só se aceita uma proposta registada e em vigor.',
            ]);
        }

        // M1 — aceitar OUTRA proposta depois de o crédito estar aberto deixava
        // duas verdades no mesmo ecrã: o cartão mostrava o comprador B e o
        // processo de crédito tinha o A como titular. E o `open()` é
        // idempotente, por isso não havia como corrigir pela aplicação. Aceitar
        // de novo a MESMA proposta continua a passar.
        $this->assertNoOpenCreditProcess($process, 'offers', (int) $offer->id);

        DB::transaction(function () use ($process, $offer) {
            // Uma aceitação nova desfaz a anterior: só há um negócio.
            $process->offers()
                ->whereNotNull('accepted_at')
                ->where('id', '!=', $offer->id)
                ->update(['accepted_at' => null, 'accepted_by' => null]);

            $offer->update(['accepted_at' => now(), 'accepted_by' => Auth::id()]);

            // A escolha do proprietário fica registada como vista: é este o
            // acto do consultor que fecha o circuito aberto na página pública.
            $choice = $process->activeOfferChoiceRequest();
            if ($choice && $choice->awaitsAcknowledgement()) {
                $choice->update(['acknowledged_at' => now(), 'acknowledged_by' => Auth::id()]);
            }
        });

        return redirect()->back()->with('success', 'Proposta aceite. O CPCV pode ser redigido sobre ela.');
    }

    /** Abre (ou reabre) o link público onde os compradores enviam propostas. */
    public function createOfferLink(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }
        $this->assertOffersUnlocked($process);

        if (RealEstateOfferLink::activeFor($process)) {
            return redirect()->back()->with('success', 'O link de propostas já está aberto.');
        }

        RealEstateOfferLink::create([
            'real_estate_process_id' => $process->id,
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Link de propostas criado.');
    }

    /** Fecha a porta. As propostas que já entraram ficam onde estão. */
    public function revokeOfferLink(Request $request, $id, $linkId)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }

        $link = $process->offerLinks()->whereKey($linkId)->firstOrFail();

        if ($link->isOpen()) {
            $link->update(['revoked_at' => now(), 'revoked_by' => Auth::id()]);
        }

        return redirect()->back()->with('success', 'Link de propostas revogado. Deixa de aceitar propostas novas.');
    }

    /**
     * «Enviar a proprietário» (XD 53), sobre as propostas seleccionadas.
     *
     * Só entram propostas REGISTADAS: mandar ao proprietário uma proposta que
     * ninguém confirmou era deixar o link público decidir o que ele vê.
     */
    public function sendOfferChoice(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }
        $this->assertOffersUnlocked($process);

        $validated = $request->validate([
            'offer_ids' => 'required|array|min:1',
            'offer_ids.*' => 'integer',
        ], [
            'offer_ids.required' => 'Escolhe pelo menos uma proposta para enviar ao proprietário.',
        ]);

        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'owner_email' => 'O proprietário não tem um email válido — preenche-o nos Detalhes do Proprietário antes de lhe enviar as propostas.',
            ]);
        }

        $offers = $process->offers()
            ->live()
            ->whereIn('id', $validated['offer_ids'])
            ->reorder('received_at')
            ->orderBy('id')
            ->get();

        if ($offers->count() !== count(array_unique($validated['offer_ids']))) {
            throw ValidationException::withMessages([
                'offer_ids' => 'Só se enviam propostas registadas e em vigor. Regista-as primeiro.',
            ]);
        }

        $choice = RealEstateOfferChoiceRequest::dispatchForProcess($process, $offers, Auth::id());

        // LF-100385 — offers reaching the owner move «Anúncio do Imóvel» to
        // «Propostas Recebidas». Only once the email left (sent_at).
        $moved = $choice->sent_at ? RealEstateStageAutoAdvance::evaluate($process->fresh()) : [];

        return redirect()->back()->with(
            $choice->sent_at ? 'success' : 'error',
            $choice->sent_at
                ? 'Propostas enviadas ao proprietário (' . $offers->count() . ').'
                    . ($moved ? ' O processo avançou para «' . end($moved) . '».' : '')
                : 'O email não saiu, por isso nada mudou para o proprietário (a lista que ele já tinha continua válida). Confirma o email do proprietário e o tipo «Imobiliário — Escolha de Proposta pelo Proprietário» nas Definições de Email e tenta de novo.'
        );
    }

    /**
     * O consultor toma conhecimento da escolha sem a aceitar já.
     *
     * Existe porque «vi» e «aceito» não são a mesma coisa: pode haver uma
     * conversa a ter antes de fechar o negócio, e obrigar a aceitar para
     * calar o aviso faria aceitar por engano.
     */
    public function acknowledgeOfferChoice(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'offers')) {
            abort(403, 'Não tens permissão para gerir propostas neste processo.');
        }

        $choice = $process->activeOfferChoiceRequest();

        if (! $choice || ! $choice->awaitsAcknowledgement()) {
            throw ValidationException::withMessages(['offers' => 'Não há escolha do proprietário por registar.']);
        }

        $choice->update(['acknowledged_at' => now(), 'acknowledged_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Escolha do proprietário registada.');
    }

    /** O registo de propostas, do lado de dentro (mesmo gerador do lado do proprietário). */
    public function downloadOfferRegister($id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);

        return RealEstateOfferRegister::download($process, RealEstateOfferRegister::AUDIENCE_STAFF);
    }

    /** @return array<string, mixed> */
    private function validateOffer(Request $request): array
    {
        return $request->validate([
            'buyer_name' => 'required|string|max:255',
            'buyer_email' => 'nullable|email|max:255',
            'buyer_phone' => 'nullable|string|max:40',
            'buyer_nif' => 'nullable|string|max:20',
            'amount' => 'required|numeric|min:1|max:99999999',
            'wants_our_credit' => 'nullable|boolean',
            'message' => 'nullable|string|max:2000',
            'consultant_notes' => 'nullable|string|max:2000',
            'received_at' => 'nullable|date',
        ], [
            'buyer_name.required' => 'Indica o nome do comprador.',
            'amount.required' => 'Indica o valor da proposta.',
            'amount.min' => 'O valor da proposta tem de ser maior do que zero.',
        ]);
    }

    // ============================================================ CPCV (F5)

    private function cpcvPayload(RealEstateProcess $process): array
    {
        $cpcv = $process->cpcv;
        $deal = $process->dealOffer();
        $signatureRequest = RealEstateCpcvSignatureRequest::activeFor($process);
        $pending = RealEstateCpcvSignatureRequest::where('real_estate_process_id', $process->id)
            ->whereNull('superseded_at')
            ->whereNull('validated_at')
            ->whereNotNull('document_id')
            ->latest('id')
            ->first();

        return [
            'exists' => (bool) $cpcv,
            'clauses' => $cpcv?->clauseList() ?: [],
            'clauses_updated_at_formatted' => $cpcv?->clauses_updated_at?->format('d-m-Y H:i'),
            'clauses_updated_by' => $cpcv?->author?->name,
            // O negócio sobre o qual as cláusulas foram escritas, e o que
            // mudou desde então. Lista vazia com `clauses_updated_at` = nada
            // mudou; lista vazia SEM ele = nunca foi gravado.
            'changes_since_snapshot' => $cpcv ? $cpcv->changesSinceSnapshot($process, $deal) : [],
            'deal' => $deal ? [
                'id' => $deal->id,
                'buyer_name' => $deal->buyer_name,
                'buyer_email' => $deal->buyer_email,
                'amount' => (float) $deal->amount,
                'amount_formatted' => number_format((float) $deal->amount, 2, ',', ' ') . ' €',
                'status' => $deal->status(),
                'status_label' => $deal->statusLabel(),
                'accepted' => $deal->accepted_at !== null,
                // Com o crédito aberto o negócio fica preso à proposta sobre a
                // qual ele foi aberto — mesmo que ela seja recusada depois. O
                // ecrã tem de o dizer, não de esconder.
                'is_live' => $deal->isLive(),
                'pinned_by_credit' => $process->dealIsPinnedByCredit(),
            ] : null,
            'signed' => $cpcv?->signedDocument ? [
                'id' => $cpcv->signedDocument->id,
                'name' => $cpcv->signedDocument->name,
                'url' => route('documents.view', ['id' => $cpcv->signedDocument->id]),
                'registered_at_formatted' => $cpcv->signed_registered_at?->format('d-m-Y H:i'),
                'registered_by' => $cpcv->signedRegistrar?->name,
            ] : null,
            'signature_request' => $signatureRequest ? [
                'id' => $signatureRequest->id,
                'url' => $signatureRequest->publicUrl(),
                'recipient_name' => $signatureRequest->recipient_name,
                'recipient_email' => $signatureRequest->recipient_email,
                'sent_at_formatted' => $signatureRequest->sent_at?->format('d-m-Y H:i'),
                'email_sent' => $signatureRequest->sent_at !== null,
            ] : null,
            // Chegou de fora e ainda ninguém validou. É isto que o ecrã
            // destaca, e é o que NÃO conta como CPCV assinado.
            'awaiting_validation' => $pending ? [
                'id' => $pending->id,
                'document_name' => $pending->document?->name,
                'document_url' => $pending->document_id ? route('documents.view', ['id' => $pending->document_id]) : null,
                'uploaded_at_formatted' => $pending->uploaded_at?->format('d-m-Y H:i'),
            ] : null,
            // The part generated from the process data (24/09 meeting), derived
            // live — see RealEstateCpcv::generatedSections().
            'generated' => RealEstateCpcv::generatedSections($process, $deal, $cpcv),
            'previous_buyer' => $cpcv?->previousBuyerName($deal),
            // Francisco Barbosa validates the draft; he is not told to wait for himself.
            'viewer_is_validator' => Auth::user()->hasRole('CEO'),
            'particular_placeholders' => RealEstateCpcv::PARTICULAR_PLACEHOLDERS,
            'particular_max' => RealEstateCpcv::PARTICULAR_MAX,
            'print_url' => route('real-estate.process.print-cpcv', ['id' => $process->id]),
            'brief_min' => RealEstateCpcvClauseWriter::BRIEF_MIN,
            'brief_max' => RealEstateCpcvClauseWriter::BRIEF_MAX,
            'max_clauses' => RealEstateCpcv::MAX_CLAUSES,
            'accepted_formats' => RealEstateCpcvSignatureController::UPLOAD_MIMES,
        ];
    }

    private function cpcvFor(RealEstateProcess $process): RealEstateCpcv
    {
        return $process->cpcv ?: $process->cpcv()->create([]);
    }

    private function assertCpcvUnlocked(RealEstateProcess $process): void
    {
        if ($reason = $process->gateBlockReason()) {
            throw ValidationException::withMessages([
                'cpcv' => $reason . ' O CPCV abre depois disso.',
            ]);
        }
    }

    /**
     * As cláusulas, escritas pelo consultor.
     *
     * Substitui a lista inteira: é uma lista ordenada e o ecrã manda-a toda.
     * Grava também o snapshot do negócio — é contra ele que se compara depois.
     */
    public function saveCpcvClauses(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $validated = $request->validate([
            'clauses' => 'present|array|max:' . RealEstateCpcv::MAX_CLAUSES,
            'clauses.*.title' => 'nullable|string|max:' . RealEstateCpcv::CLAUSE_TITLE_MAX,
            'clauses.*.body' => 'nullable|string|max:' . RealEstateCpcv::CLAUSE_BODY_MAX,
        ], [
            'clauses.max' => 'Não podes ter mais de ' . RealEstateCpcv::MAX_CLAUSES . ' cláusulas.',
            'clauses.*.body.max' => 'Uma cláusula não pode exceder ' . RealEstateCpcv::CLAUSE_BODY_MAX . ' caracteres.',
        ]);

        $clauses = array_values(array_filter(
            array_map(fn ($c) => [
                'title' => trim((string) ($c['title'] ?? '')),
                'body' => trim((string) ($c['body'] ?? '')),
            ], $validated['clauses']),
            fn ($c) => $c['title'] !== '' || $c['body'] !== ''
        ));

        $cpcv = $this->cpcvFor($process);
        $deal = $process->dealOffer();

        $cpcv->update([
            'clauses' => $clauses,
            'real_estate_offer_id' => $deal?->id,
            'clauses_updated_at' => now(),
            'clauses_updated_by' => Auth::id(),
            // O que era verdade agora. É contra isto que se compara depois.
            'source_snapshot' => RealEstateCpcv::snapshotOf($process, $deal),
        ]);

        return redirect()->back()->with('success', 'Cláusulas do CPCV guardadas.');
    }

    /**
     * LF-100386 — the CPCV elements the process cannot know (addresses,
     * identity documents, marital status, land registry, use licence, place
     * and date). The whole set comes from the card at once; a blank clears it.
     * The buyer's NIF belongs to the deal offer and is written there, so the
     * offers list and the register export show it too.
     */
    public function saveCpcvParticulars(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $rules = ['buyer_nif' => 'nullable|string|max:20', 'signing_date' => 'nullable|date_format:Y-m-d'];
        foreach (array_keys(RealEstateCpcv::PARTICULARS) as $key) {
            $rules[$key] ??= 'nullable|string|max:' . RealEstateCpcv::PARTICULAR_MAX;
        }
        $validated = $request->validate($rules, [
            'buyer_nif.max' => 'O NIF do comprador não pode ter mais de 20 caracteres.',
            'signing_date.date_format' => 'A data do contrato não é válida.',
            '*.max' => 'Cada elemento pode ter até ' . RealEstateCpcv::PARTICULAR_MAX . ' caracteres.',
        ]);

        $deal = $process->dealOffer();
        $buyerNif = trim((string) ($validated['buyer_nif'] ?? ''));
        if ($buyerNif !== '' && ! $deal) {
            throw ValidationException::withMessages([
                'buyer_nif' => 'Ainda não há proposta aceite nem escolhida: o NIF do comprador fica na proposta.',
            ]);
        }

        $particulars = [];
        foreach (array_keys(RealEstateCpcv::PARTICULARS) as $key) {
            $value = trim((string) ($validated[$key] ?? ''));
            if ($value !== '') {
                $particulars[$key] = $value;
            }
        }
        // The buyer's elements are this buyer's: remembered with the offer so
        // they stop printing if the deal moves to someone else.
        if ($deal && array_intersect_key($particulars, array_flip(RealEstateCpcv::BUYER_PARTICULARS))) {
            $particulars['buyer_offer_id'] = $deal->id;
        }

        DB::transaction(function () use ($process, $deal, $particulars, $request, $buyerNif) {
            $this->cpcvFor($process)->update(['particulars' => $particulars ?: null]);

            // Only when the card sent the field: without a deal it is not shown.
            if ($deal && $request->has('buyer_nif')) {
                $deal->update(['buyer_nif' => $buyerNif !== '' ? $buyerNif : null]);
            }
        });

        return redirect()->back()->with('success', 'Elementos do CPCV guardados.');
    }

    /**
     * «A Mida ajuda-te a redigir»: devolve um RASCUNHO de UMA cláusula.
     *
     * Devolve, não guarda — como no texto do anúncio. E precisa da instrução
     * do consultor: sem ela não há rascunho, porque as cláusulas são dele.
     */
    public function draftCpcvClause(Request $request, $id, RealEstateCpcvClauseWriter $writer)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $validated = $request->validate([
            'brief' => 'required|string|min:' . RealEstateCpcvClauseWriter::BRIEF_MIN . '|max:' . RealEstateCpcvClauseWriter::BRIEF_MAX,
        ], [
            'brief.required' => 'Escreve por palavras tuas o que a cláusula tem de dizer.',
            'brief.min' => 'Escreve um pouco mais sobre o que a cláusula tem de dizer.',
        ]);

        try {
            $draft = $writer->draftClause($process, $validated['brief'], $process->dealOffer());
        } catch (\Throwable $e) {
            Log::warning('Rascunho de cláusula do CPCV não gerado', [
                'process_id' => $process->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'brief' => $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'A Mida não conseguiu redigir a cláusula agora. Tenta novamente daqui a pouco.',
            ]);
        }

        return response()->json(['success' => true, 'draft' => $draft]);
    }

    /** O consultor carrega o CPCV assinado directamente: fica registado de imediato. */
    public function uploadSignedCpcv(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $request->validate([
            // Um CPCV assinado é um DOCUMENTO. Nada de SVG, nada de disco
            // público: mesma lista do contrato de angariação (LF-1422).
            'file' => 'required|file|mimes:' . RealEstateCpcvSignatureController::UPLOAD_MIMES . '|max:' . self::CONTRACT_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do CPCV assinado.',
            'file.mimes' => 'O CPCV tem de ser um PDF ou uma fotografia (JPG ou PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $cpcv = $this->cpcvFor($process);
        $file = $request->file('file');

        $path = DocumentStorageService::storePersonalFile(
            $file,
            'real-estate-processes/' . $process->id . '/cpcv'
        );

        try {
            $old = DB::transaction(function () use ($file, $path, $process, $cpcv) {
                $document = Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => 'cpcv_signed',
                    'real_estate_process_id' => $process->id,
                    'created_by' => Auth::id(),
                ]);

                $old = $cpcv->signedDocument;

                $cpcv->update([
                    'signed_document_id' => $document->id,
                    'signed_registered_at' => now(),
                    'signed_registered_by' => Auth::id(),
                ]);

                return $old;
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        if ($old && ! DocumentStorageService::deleteDocument($old)) {
            Log::warning('CPCV assinado anterior não apagado', [
                'process_id' => $process->id,
                'document_id' => $old->id,
            ]);
        }

        return redirect()->back()->with('success', 'CPCV assinado registado.');
    }

    /** Pede o CPCV assinado por link, a quem tem de assinar. */
    public function sendCpcvSignatureLink(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $validated = $request->validate([
            'recipient_name' => 'required|string|max:255',
            'recipient_email' => 'required|email|max:255',
        ], [
            'recipient_name.required' => 'Indica o nome de quem vai enviar o CPCV assinado.',
            'recipient_email.required' => 'Indica o email de quem vai enviar o CPCV assinado.',
            'recipient_email.email' => 'O email não parece válido.',
        ]);

        $cpcv = $this->cpcvFor($process);

        $signatureRequest = RealEstateCpcvSignatureRequest::dispatchForProcess(
            $process,
            $cpcv,
            $validated['recipient_name'],
            $validated['recipient_email'],
            Auth::id()
        );

        return redirect()->back()->with(
            $signatureRequest->sent_at ? 'success' : 'error',
            $signatureRequest->sent_at
                ? 'Pedido do CPCV assinado enviado.'
                : 'O pedido foi criado mas o email não saiu. Confirma o email e tenta de novo.'
        );
    }

    /**
     * O consultor valida o CPCV que chegou de fora.
     *
     * É AQUI, e só aqui, que o ficheiro passa a ser o CPCV assinado do
     * processo — o irmão exacto do `validateListingContract`, pela mesma
     * razão: quem assina pode enganar-se no ficheiro.
     */
    public function validateCpcvSignature(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'cpcv')) {
            abort(403, 'Não tens permissão para editar o CPCV deste processo.');
        }

        $this->assertCpcvUnlocked($process);

        $signatureRequest = RealEstateCpcvSignatureRequest::activeFor($process);

        if (! $signatureRequest || ! $signatureRequest->awaitsValidation()) {
            throw ValidationException::withMessages([
                'cpcv' => 'Não há CPCV enviado à espera de validação.',
            ]);
        }

        $cpcv = $this->cpcvFor($process);

        $old = DB::transaction(function () use ($cpcv, $signatureRequest) {
            $old = $cpcv->signedDocument;

            $cpcv->update([
                'signed_document_id' => $signatureRequest->document_id,
                'signed_registered_at' => now(),
                'signed_registered_by' => Auth::id(),
            ]);

            $signatureRequest->update([
                'validated_at' => now(),
                'validated_by' => Auth::id(),
            ]);

            return $old;
        });

        if ($old && $old->id !== $signatureRequest->document_id
            && ! DocumentStorageService::deleteDocument($old)) {
            Log::warning('CPCV assinado anterior não apagado', [
                'process_id' => $process->id,
                'document_id' => $old->id,
            ]);
        }

        return redirect()->back()->with('success', 'CPCV assinado validado e registado.');
    }

    // ================================== ligação à análise de crédito (F5)

    /**
     * O estado da análise de crédito — derivado, nunca copiado.
     *
     * `can_open_module` é o que impede o «Ver» sem destino da F3: o link para
     * o processo de crédito só aparece a quem o módulo de Financiamentos
     * deixa entrar. Um Agente Imobiliário não entra lá hoje (ver
     * ProcessManagementAccess::ROLES), por isso a ele mostra-se o
     * resumo e diz-se com quem falar, em vez de um botão que dava 404.
     */
    private function creditPayload(RealEstateProcess $process): array
    {
        $document = $process->creditApprovalDocument;

        return [
            'stage' => RealEstateProcess::CREDIT_STAGE,
            'mode' => $process->credit_mode,
            'mode_labels' => RealEstateProcess::CREDIT_MODE_LABELS,
            'modes' => RealEstateProcess::CREDIT_MODES,
            'is_at_stage' => $process->stage === RealEstateProcess::CREDIT_STAGE,
            'open_hint' => RealEstateStageAutoAdvance::creditOpenHint($process),
            'handoff_at_formatted' => $process->credit_handoff_at?->format('d-m-Y H:i'),
            'handoff_by' => $process->creditHandoffBy?->name,
            'proposal' => RealEstateCreditHandoff::snapshot($process),
            // Não basta o papel entrar no módulo: um Consultor abre
            // /processos e ainda assim leva 404 num processo que não é dele.
            // A pergunta é feita ao módulo de crédito, com a MESMA consulta
            // que serve o detalhe de lá.
            'can_open_module' => ProcessManagementController::userSeesProposal($process->credit_proposal_id),
            'deal' => ($deal = $process->dealOffer()) ? [
                'id' => $deal->id,
                'buyer_name' => $deal->buyer_name,
                'buyer_email' => $deal->buyer_email,
                'buyer_phone' => $deal->buyer_phone,
                'amount' => (float) $deal->amount,
                'amount_formatted' => number_format((float) $deal->amount, 2, ',', ' ') . ' €',
                'wants_our_credit' => $deal->wants_our_credit,
                'accepted' => $deal->accepted_at !== null,
                'status' => $deal->status(),
                'status_label' => $deal->statusLabel(),
                'is_live' => $deal->isLive(),
                'pinned_by_credit' => $process->dealIsPinnedByCredit(),
            ] : null,
            'approval_document' => $document ? [
                'id' => $document->id,
                'name' => $document->name,
                'url' => route('documents.view', ['id' => $document->id]),
                'registered_at_formatted' => $process->credit_approval_registered_at?->format('d-m-Y H:i'),
            ] : null,
            'accepted_formats' => RealEstateCpcvSignatureController::UPLOAD_MIMES,
        ];
    }

    /**
     * Já há um processo de crédito aberto sobre este negócio?
     *
     * A guarda vive aqui, e não copiada em cada endpoint, porque foi
     * exactamente assim que ela falhou: o `updateCreditMode` recusava mudar de
     * via com um processo aberto, e o `uploadCreditApproval` — o botão do lado,
     * no mesmo cartão — escrevia `credit_mode = externa` sem perguntar nada,
     * deixando lá uma `proposals` do sector 2 com Gestora atribuída e RGPD
     * disparado que o imobiliário deixava de olhar.
     *
     * Uma guarda que existe numa porta e não na vizinha é pior do que guarda
     * nenhuma: o caminho testado ensina toda a gente que a regra é cumprida.
     *
     * @param  int|null  $allowedOfferId  a proposta sobre a qual o crédito já
     *                                    foi aberto continua a poder ser aceite
     *                                    (é o mesmo negócio, não uma troca).
     */
    private function assertNoOpenCreditProcess(RealEstateProcess $process, string $field, ?int $allowedOfferId = null): void
    {
        if (! $process->credit_proposal_id) {
            return;
        }

        if ($allowedOfferId !== null && (int) $process->credit_offer_id === $allowedOfferId) {
            return;
        }

        throw ValidationException::withMessages([
            $field => 'Já existe um processo de crédito aberto para este negócio. Fala com a Gestora de Crédito antes de o mudar — o processo de crédito não se fecha a partir daqui.',
        ]);
    }

    /** Dentro ou fora da empresa — os dois ecrãs (55 e 56). */
    public function updateCreditMode(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'credit')) {
            abort(403, 'Não tens permissão para gerir a análise de crédito deste processo.');
        }

        $validated = $request->validate([
            'credit_mode' => 'nullable|in:' . implode(',', RealEstateProcess::CREDIT_MODES),
        ]);

        $mode = $validated['credit_mode'] ?? null;

        // Voltar a «fora da empresa» com um processo de crédito já aberto seria
        // deixar o processo do lado do crédito órfão e sem ninguém avisado.
        if ($mode !== RealEstateProcess::CREDIT_MODE_INTERNAL) {
            $this->assertNoOpenCreditProcess($process, 'credit_mode');
        }

        $process->credit_mode = $mode;
        $process->save();

        return redirect()->back()->with('success', 'Via da análise de crédito actualizada.');
    }

    /**
     * «O trabalho passa para a Gestora de Crédito» (Q7).
     *
     * Abre um processo de crédito de verdade no módulo de Financiamentos e
     * guarda a ligação. O trabalho de análise é feito lá — aqui só se sabe
     * onde ele está.
     */
    public function openCreditAnalysis(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'credit')) {
            abort(403, 'Não tens permissão para gerir a análise de crédito deste processo.');
        }
        $this->assertCpcvUnlocked($process);

        $validated = $request->validate([
            'requested_capital' => 'nullable|numeric|min:1|max:99999999',
        ]);

        $deal = $process->dealOffer();

        if (! $deal) {
            throw ValidationException::withMessages([
                'credit' => 'Ainda não há proposta aceite (nem escolhida pelo proprietário). A análise de crédito é sobre o comprador de uma proposta.',
            ]);
        }

        try {
            $proposal = RealEstateCreditHandoff::open(
                $process,
                $deal,
                Auth::user(),
                isset($validated['requested_capital']) ? (float) $validated['requested_capital'] : null
            );
        } catch (\App\Exceptions\RealEstateCreditHandoffException $e) {
            throw ValidationException::withMessages(['credit' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::error('Imobiliário → crédito: não foi possível abrir o processo', [
                'process_id' => $process->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'credit' => 'Não foi possível abrir o processo de crédito. Tenta novamente.',
            ]);
        }

        // LF-100385 — from «CPCV», the credit handed off moves the process to
        // «Processo em Análise de Crédito»; opened earlier, it waits for «CPCV».
        $moved = RealEstateStageAutoAdvance::evaluate($process->fresh());

        return redirect()->back()->with(
            'success',
            'Processo de crédito ' . ($proposal->number ?: ('#' . $proposal->id)) . ' aberto e entregue à Gestora de Crédito.'
                . ($moved ? ' O processo avançou para «' . end($moved) . '».' : '')
        );
    }

    /** O ecrã 55: o comprador traz o crédito aprovado de fora. */
    public function uploadCreditApproval(Request $request, $id)
    {
        $this->checkAccess();
        $process = $this->findVisible($id);
        if (! $this->canEdit($process, 'credit')) {
            abort(403, 'Não tens permissão para gerir a análise de crédito deste processo.');
        }
        $this->assertCpcvUnlocked($process);
        // H1 — este upload escreve `credit_mode = externa`. Sem esta linha
        // fazia-o com um processo de crédito nosso ainda aberto.
        $this->assertNoOpenCreditProcess($process, 'file');

        $request->validate([
            'file' => 'required|file|mimes:' . RealEstateCpcvSignatureController::UPLOAD_MIMES . '|max:' . self::CONTRACT_MAX_KB,
        ], [
            'file.required' => 'Escolhe o documento de crédito aprovado.',
            'file.mimes' => 'O documento tem de ser um PDF ou uma fotografia (JPG ou PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $file = $request->file('file');
        $path = DocumentStorageService::storePersonalFile(
            $file,
            'real-estate-processes/' . $process->id . '/credit'
        );

        try {
            $old = DB::transaction(function () use ($file, $path, $process) {
                $document = Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => 'credit_approval',
                    'real_estate_process_id' => $process->id,
                    'created_by' => Auth::id(),
                ]);

                $old = $process->creditApprovalDocument;

                $process->credit_mode = RealEstateProcess::CREDIT_MODE_EXTERNAL;
                $process->credit_approval_document_id = $document->id;
                $process->credit_approval_registered_at = now();
                $process->credit_approval_registered_by = Auth::id();
                $process->save();

                return $old;
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        if ($old && ! DocumentStorageService::deleteDocument($old)) {
            Log::warning('Documento de crédito aprovado anterior não apagado', [
                'process_id' => $process->id,
                'document_id' => $old->id,
            ]);
        }

        return redirect()->back()->with('success', 'Documento de crédito aprovado registado.');
    }
}
