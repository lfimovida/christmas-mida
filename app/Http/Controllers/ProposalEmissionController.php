<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureInsuranceStepPrerequisites;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Models\BusinessSector;
use App\Models\ProposalDraft;
use App\Models\User;
use Illuminate\Validation\Rule;


class ProposalEmissionController extends Controller
{
    /**
     * The sectors this wizard can actually emit: insurance and credit. The
     * business_sectors table also holds Imobiliário (id 3), which has its own
     * module; offering it here sent the user into the CREDIT wizard with
     * sector 3 in the session, and the emission crashed at the very end
     * (the credit status row does not exist for sector 3) after the whole
     * form had been filled in.
     */
    public const WIZARD_SECTORS = [1, 2];

    public function businessSector(Request $request): Response
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isCoordinator = in_array($userRole, ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
        
        // Only clear proposal session if we're starting fresh
        $proposal = session()->get('proposal', []);
        if (!empty($proposal) && !isset($proposal['creator_id']) && !session()->has('proposal.creator_id')) {
            session()->forget('proposal');
            $proposal = [];
        }

        // Get creator_id from session or proposal array, fallback to current user
        $creatorId = $proposal['creator_id'] ?? session()->get('proposal.creator_id');
        $finalCreatorId = $creatorId ?? Auth::id();

        // LF-100312 — a lead convertida (startFromLead) só acompanha o
        // assistente quando se chega aqui pelo «Anterior» da escolha do tipo
        // de seguro. Qualquer outra entrada (o cartão «Emitir Propostas» da
        // homepage, um link) é uma proposta nova: os contactos da lead X não
        // podem preencher a proposta do cliente Y, nem X ficar ligada a ela.
        $refererPath = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
        $cameBackFromInsuranceType = $refererPath === parse_url(route('proposal.insurance-type'), PHP_URL_PATH);
        $cameBackFromFirstHolder = $refererPath === parse_url(route('proposal.first-holder'), PHP_URL_PATH);

        $resumeKey = EnsureInsuranceStepPrerequisites::RESUME_FUNDING_AT_SECTOR_CHOOSER;
        if (($cameBackFromFirstHolder || $request->session()->get($resumeKey))
            && (int) ($proposal['steps']['proposal.business-sector']['business_sector'] ?? 0) === 2) {
            // A reload of the chooser still belongs to the same funding proposal.
            $request->session()->flash($resumeKey, true);
            $proposal['current_route'] = Route::currentRouteName();
            unset($proposal['lead_id'], $proposal['lead_prefill']);
        } else {
            $proposal = [
                'steps' => $proposal['steps'] ?? [],
                'current_route' => Route::currentRouteName(),
                'previous_route' => $proposal['previous_route'] ?? null,
                'creator_id' => $finalCreatorId,
            ] + ($cameBackFromInsuranceType ? array_filter([
                'lead_id' => $proposal['lead_id'] ?? null,
                'lead_prefill' => $proposal['lead_prefill'] ?? null,
            ]) : []);
        }
        session()->put('proposal', $proposal);
        
        // Ensure creator_id is also stored in nested session key for consistency
        if (!session()->has('proposal.creator_id')) {
            session()->put('proposal.creator_id', $finalCreatorId);
        }

        // For coordinators, get list of users they can create proposals for
        $users = null;
        if ($isCoordinator) {
            $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])
                ->where('id', '!=', $user->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email']);
        }

        return Inertia::render('Proposal/BusinessSector', [
            'sectors' => BusinessSector::whereIn('id', self::WIZARD_SECTORS)->get(),
            'isCoordinator' => $isCoordinator,
            'users' => $users,
            'selectedCreatorId' => $finalCreatorId !== $user->id ? $finalCreatorId : null
        ]);
    }
    
    /**
     * Start a funding proposal straight away, skipping the business-sector step.
     *
     * The credit roles (Gestor(a) de Crédito and Super Gestor(a)) never emit
     * insurance, so making them pick a sector first is pure friction — and the
     * insurance "Emitir Propostas" shortcut hides itself from credit-only users,
     * leaving them without any visible way in. This seeds the same session the
     * sector step would have produced (see businessSector/businessSectorPost) so
     * EnsureProposalSessionExists lets the wizard through.
     */
    public function startFunding()
    {
        $creatorId = session()->get('proposal.creator_id', Auth::id());

        session()->put('proposal', [
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
            ],
            'current_route'  => 'proposal.business-sector',
            'previous_route' => null,
            'creator_id'     => $creatorId,
            // Marks the wizard as entered through the shortcut, so the first
            // step sends "Anterior" back to the homepage instead of the sector
            // chooser the user deliberately skipped.
            'skipped_sector' => true,
        ]);
        session()->put('proposal.creator_id', $creatorId);

        return redirect()->route('proposal.first-holder');
    }

    /**
     * Quem pode emitir uma proposta EM NOME DE outra pessoa.
     *
     * Revisão adversarial do LF-100159 (06/09) — a mesma forma do LF-100158,
     * dois passos irmãos que escrevem a MESMA chave e só um a proteger:
     * `businessSectorPost()` só aceita `creator_id` a um cargo de coordenação,
     * mas o antigo `selectCreatorPost()` (removido no LF-100357) aceitava-o de qualquer
     * utilizador autenticado, para qualquer id que existisse em `users`. A chave
     * `proposal.creator_id` é lida por
     * FundingProposalEmissionController::emitPost e
     * InsuranceProposalEmissionController ao criar a proposta
     * (`$proposalDB->creator_id = session()->get('proposal.creator_id', …)`),
     * ou seja decide a AUTORIA da proposta — e com ela a comissão.
     *
     * Deny-by-default, na forma de StaffController::assertCanManageRoleFor:
     * cada ramo que autoriza faz `return`, a função acaba em `abort()`.
     *
     * hasAnyRole() e não `getRoleNames()->first()`: quem acumule o cargo de
     * coordenação não pode perder a permissão por causa da ordem de seed
     * (LF-100140). O ramo "sou eu próprio" mantém o passo utilizável por
     * qualquer perfil que o alcance sem alargar nada.
     */
    public static function assertCanIssueAs(int $creatorId): void
    {
        $user = Auth::user();

        if ($user && (int) $user->id === $creatorId) {
            return;
        }

        if ($user?->hasAnyRole(['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])) {
            return;
        }

        abort(403, 'Não tem permissão para emitir uma proposta em nome de outra pessoa.');
    }

    public function businessSectorPost(Request $request)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isCoordinator = in_array($userRole, ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
        
        $validated = $request->validate([
            'business_sector' => ['required', 'integer', Rule::in(self::WIZARD_SECTORS), 'exists:business_sectors,id'],
            'creator_id' => $isCoordinator ? 'nullable|integer|exists:users,id' : 'nullable',
        ], [
            'business_sector.in' => 'Este tipo de proposta não se emite aqui. Escolha Seguros ou Financiamentos; o Imobiliário tem o seu próprio módulo.',
        ]);

        // If coordinator selected a creator, save it to session
        if ($isCoordinator && isset($validated['creator_id']) && $validated['creator_id']) {
            session()->put('proposal.creator_id', $validated['creator_id']);
            $proposal = session()->get('proposal', []);
            $proposal['creator_id'] = $validated['creator_id'];
            session()->put('proposal', $proposal);
        }

        $business_sector_id = $request->input('business_sector');
        $nextRoute = $business_sector_id == 1 ? 'proposal.insurance-type' : 'proposal.first-holder';

        $proposal = session()->get('proposal');

        // The sector page deliberately keeps the steps already filled in, so a
        // user who goes back does not lose their work. That only makes sense
        // while the sector stays the same: switching it leaves the previous
        // sector's steps behind, and each wizard then reads answers that were
        // never given for the proposal it is about to emit.
        $previousSector = $proposal['steps']['proposal.business-sector']['business_sector'] ?? null;
        if ($previousSector !== null && (int) $previousSector !== (int) $business_sector_id) {
            $proposal['steps'] = [];
            // Identity documents are keyed by titular type/index, which mean
            // different people in each wizard — they belong to the abandoned
            // proposal, not to this one.
            unset(
                $proposal['cc_documents'],
                $proposal['cc_first'],
                $proposal['important_document'],
                $proposal['skipped_sector'],
                $proposal[ProposalDraft::SESSION_KEY],
            );
        }

        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        return redirect()->intended(route($nextRoute));
    }

    public function resetProposalAndRedirect()
    {
        session()->forget([
            'proposal',
            EnsureInsuranceStepPrerequisites::RESUME_FUNDING_AT_SECTOR_CHOOSER,
        ]);

        // Redirect to business sector selection page to start a new proposal
        return redirect()->route('proposal.business-sector');
    }

    /**
     * LF-324 — os rascunhos vivem na conta de quem os gravou (proposal_drafts),
     * não no browser: a lista mostra só os do próprio e só os que não
     * expiraram. Nunca manda o payload para a página, só o que a tabela mostra.
     */
    public function drafts(): Response
    {
        $drafts = ProposalDraft::query()
            ->ownedBy((int) Auth::id())
            ->live()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ProposalDraft $draft) => [
                'id' => $draft->id,
                'name' => $draft->name,
                'client' => $draft->clientLabel(),
                'business_sector_id' => $draft->business_sector_id,
                'updated_at' => $draft->updated_at?->toIso8601String(),
                'expires_at' => $draft->expires_at?->toIso8601String(),
            ])
            ->values();

        return Inertia::render('Proposal/Drafts', [
            'drafts' => $drafts,
            'retentionDays' => ProposalDraft::RETENTION_DAYS,
        ]);
    }

    /** Os passos em que o assistente oferece «Guardar Rascunho». */
    private const DRAFT_STEP_KEYS = [
        'proposal.business-sector',
        'proposal.insurance-type',
        'proposal.policyholder-question',
        'proposal.policyholder',
        'proposal.first-insured-person',
        'proposal.second-insured-person',
        'proposal.third-insured-person',
        'proposal.fourth-insured-person',
        'proposal.health-hospitalization-insurance-step-1',
        'proposal.health-hospitalization-insurance-step-2',
        'proposal.home-life-insurance-step-1',
        'proposal.personal-accidents-insurance-step-1',
        'proposal.full-life-insurance-step-1',
        'proposal.insurance-cc-upload',
        'proposal.first-holder',
        'proposal.second-holder',
        'proposal.funding-details',
        'proposal.funding-cc-upload',
        'proposal.funding-emit',
    ];

    /**
     * LF-324 — grava a sessão do assistente na conta do utilizador.
     *
     * O rascunho é a sessão do SERVIDOR (não o corpo do pedido), mais, se vier,
     * o formulário do passo em que a pessoa está e que ainda não submeteu
     * (`step_key` + `form_data`, como fazia o saveDraftFromSession). Sem
     * ficheiros: ProposalDraft::sanitize tira o CC, o documento importante e
     * todos os temp_path. Continuar o mesmo rascunho atualiza-o.
     */
    public function storeDraft(Request $request)
    {
        $validated = $request->validate([
            'step_key' => ['nullable', 'string', Rule::in(self::DRAFT_STEP_KEYS)],
            'form_data' => ['nullable', 'array'],
        ]);

        $proposal = session()->get('proposal', []);
        if (! empty($validated['step_key']) && isset($validated['form_data'])) {
            $proposal['steps'] = ($proposal['steps'] ?? []);
            $proposal['steps'][$validated['step_key']] = $validated['form_data'];
        }

        $draft = $this->persistDraft($proposal, $proposal[ProposalDraft::SESSION_KEY] ?? null);

        // Gravar outra vez continua a atualizar este rascunho.
        session()->put('proposal.'.ProposalDraft::SESSION_KEY, $draft->id);

        return response()->json(['id' => $draft->id, 'name' => $draft->name]);
    }

    /**
     * LF-324 — passagem única de um rascunho que ainda está no localStorage
     * deste browser (anterior ao LF-324) para a conta. O rascunho vem do
     * cliente: passa pela mesma regra de autoria do restoreDraft e pelo mesmo
     * filtro de ficheiros antes de ser gravado.
     */
    public function importDraft(Request $request)
    {
        $draftData = $request->input('draft_data');
        if (! is_array($draftData) || ! isset($draftData['steps']) || ! is_array($draftData['steps'])) {
            abort(422, 'Dados do rascunho inválidos.');
        }

        $draftData = $this->normalisedCreator($draftData);
        $draft = $this->persistDraft($draftData, null);

        return response()->json(['id' => $draft->id, 'name' => $draft->name]);
    }

    /** LF-324 — o próprio apaga um rascunho seu; o de outra pessoa é um 404. */
    public function destroyDraft(int $draft)
    {
        $this->findOwnDraft($draft)->delete();

        return redirect()->route('proposal.drafts')->with('success', 'Rascunho eliminado.');
    }

    /**
     * Um rascunho do utilizador autenticado, ainda válido. O de outra pessoa,
     * ou um id que não existe, dá o mesmo 404: não se fica a saber se existe.
     */
    private function findOwnDraft(int $draftId): ProposalDraft
    {
        return ProposalDraft::query()
            ->ownedBy((int) Auth::id())
            ->live()
            ->whereKey($draftId)
            ->firstOrFail();
    }

    private function persistDraft(array $payload, mixed $draftId): ProposalDraft
    {
        $payload = ProposalDraft::sanitize($payload);
        if (strlen(json_encode($payload) ?: '') > ProposalDraft::MAX_PAYLOAD_BYTES) {
            abort(422, 'O rascunho é demasiado grande para ser guardado.');
        }

        $draftId = filter_var($draftId, FILTER_VALIDATE_INT) ?: null;

        return ProposalDraft::saveFor((int) Auth::id(), $payload, $draftId);
    }

    /**
     * LF-100159 (revisão dupla do merge-train) — o `creator_id` do rascunho
     * decide a autoria (e a comissão) tal como no antigo selectCreatorPost(),
     * por isso passa pela mesma regra. Um rascunho do próprio passa sempre.
     * Normaliza ANTES de verificar e grava o valor normalizado: um "5.9"
     * passava o (int) como 5 e o MySQL gravava-o como 6 (revisão 3).
     * LF-324: corre ao importar (o rascunho vem do browser) e outra vez ao
     * retomar (o cargo de quem retoma pode ter mudado entretanto).
     */
    private function normalisedCreator(array $draftData): array
    {
        if (isset($draftData['creator_id']) && $draftData['creator_id'] !== '') {
            $creatorId = filter_var($draftData['creator_id'], FILTER_VALIDATE_INT);
            if ($creatorId === false) {
                abort(422, 'Rascunho com autor inválido.');
            }
            self::assertCanIssueAs($creatorId);
            $draftData['creator_id'] = $creatorId;
        }

        return $draftData;
    }

    /**
     * LF-324 — retoma um rascunho da própria conta, pelo id. O servidor lê o
     * seu próprio payload; o pedido não traz dados nenhuns.
     */
    public function restoreDraft(int $draft)
    {
        $saved = $this->findOwnDraft($draft);
        try {
            $draftData = $saved->payload;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            // APP_KEY rodada sem APP_PREVIOUS_KEYS: o rascunho já não se lê.
            $draftData = null;
        }

        if (! is_array($draftData) || ! isset($draftData['steps']) || ! is_array($draftData['steps'])) {
            return redirect()->route('proposal.drafts')->withErrors(['error' => 'Dados do rascunho inválidos.']);
        }

        $draftData = $this->normalisedCreator($draftData);

        // Restore proposal session from draft data
        // Ensure current_route and previous_route are set properly
        $steps = $draftData['steps'];
        $businessSectorId = $steps['proposal.business-sector']['business_sector'] ?? null;

        // Determine the last completed step to set as current_route
        $lastStep = null;
        $stepOrder = [];

        if ($businessSectorId == 1) {
            // Insurance proposal step order
            $stepOrder = [
                'proposal.business-sector',
                'proposal.insurance-type',
                'proposal.policyholder-question',
                'proposal.policyholder',
                'proposal.first-insured-person',
                'proposal.second-insured-person',
                'proposal.third-insured-person',
                'proposal.fourth-insured-person',
                'proposal.health-hospitalization-insurance-step-1',
                'proposal.health-hospitalization-insurance-step-2',
                'proposal.home-life-insurance-step-1',
                'proposal.personal-accidents-insurance-step-1',
                'proposal.full-life-insurance-step-1',
                'proposal.insurance-cc-upload',
            ];
        } else if ($businessSectorId == 2) {
            // Funding proposal step order
            $stepOrder = [
                'proposal.business-sector',
                'proposal.first-holder',
                'proposal.second-holder',
                'proposal.funding-details',
                'proposal.funding-cc-upload',
                'proposal.funding-emit',
            ];
        }

        // Find the last completed step
        foreach (array_reverse($stepOrder) as $step) {
            if (isset($steps[$step])) {
                $lastStep = $step;
                break;
            }
        }

        // Set current_route to the last completed step
        $draftData['current_route'] = $lastStep ?? 'proposal.business-sector';

        // Set previous_route if not set
        if (!isset($draftData['previous_route']) && $lastStep) {
            $lastStepIndex = array_search($lastStep, $stepOrder);
            if ($lastStepIndex > 0) {
                $draftData['previous_route'] = $stepOrder[$lastStepIndex - 1];
            }
        }

        // LF-100554 hotfix — a draft never brings file paths into the session:
        // the delete and submit endpoints act on the temp_path they find there.
        // Files are uploaded again (LF-324: also on the device where it was saved).
        $draftData = ProposalDraft::sanitize($draftData);
        // LF-1556 — the CC read in the first step (cc_first) lives only in the
        // session it was read in: a restored draft asks for the card again.
        unset($draftData['cc_first']);
        // LF-100376: uma entrada sem ficheiro sai da sessão, para o passo de
        // upload voltar a pedi-la em vez de a emissão seguir sem ela.
        $draftData = \App\Support\WizardTempUpload::withoutMissingFiles($draftData);

        // Gravar outra vez atualiza este rascunho; emitir apaga-o.
        $draftData[ProposalDraft::SESSION_KEY] = $saved->id;

        // Restore proposal session
        session()->put('proposal', $draftData);
        if (isset($draftData['creator_id'])) {
            session()->put('proposal.creator_id', $draftData['creator_id']);
        }

        // Determine which route to redirect to (redirect to last step with data so user can see their info)
        if ($lastStep && $lastStep !== 'proposal.business-sector') {
            // Redirect to the last step that has data so user can see and continue from there
            return redirect()->route($lastStep);
        }

        // Default redirects based on business sector
        if ($businessSectorId == 1) {
            return redirect()->route('proposal.insurance-type');
        } else if ($businessSectorId == 2) {
            return redirect()->route('proposal.first-holder');
        }

        // Default to business sector selection
        return redirect()->route('proposal.business-sector');
    }
}
