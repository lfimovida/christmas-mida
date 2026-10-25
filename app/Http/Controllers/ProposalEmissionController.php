<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Models\BusinessSector;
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
        $cameBackFromInsuranceType = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH)
            === parse_url(route('proposal.insurance-type'), PHP_URL_PATH);

        $proposal = [
            'steps' => $proposal['steps'] ?? [],
            'current_route' => Route::currentRouteName(),
            'previous_route' => $proposal['previous_route'] ?? null,
            'creator_id' => $finalCreatorId,
        ] + ($cameBackFromInsuranceType ? array_filter([
            'lead_id' => $proposal['lead_id'] ?? null,
            'lead_prefill' => $proposal['lead_prefill'] ?? null,
        ]) : []);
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

    public function selectCreatorPost(Request $request)
    {
        $validated = $request->validate([
            'creator_id' => 'required|integer|exists:users,id',
        ]);

        $this->assertCanIssueAs((int) $validated['creator_id']);

        // Store creator_id in session
        session()->put('proposal.creator_id', $validated['creator_id']);
        session()->save(); // Ensure session is saved
        
        // Clear any existing proposal session
        if (session()->has('proposal')) {
            session()->forget('proposal');
        }
        
        // Initialize proposal session
        $proposal = [
            'steps' => [],
            'current_route' => 'proposal.business-sector',
            'previous_route' => null,
            'creator_id' => $validated['creator_id']
        ];
        session()->put('proposal', $proposal);
        session()->save(); // Ensure session is saved
        
        // Use Inertia location redirect to force full page reload and ensure session is read
        if ($request->header('X-Inertia')) {
            return Inertia::location(route('proposal.business-sector'));
        }
        
        // Redirect to business sector selection
        return redirect()->route('proposal.business-sector');
    }

    /**
     * Quem pode emitir uma proposta EM NOME DE outra pessoa.
     *
     * Revisão adversarial do LF-100159 (06/09) — a mesma forma do LF-100158,
     * dois passos irmãos que escrevem a MESMA chave e só um a proteger:
     * `businessSectorPost()` só aceita `creator_id` a um cargo de coordenação,
     * mas `selectCreatorPost()` aceitava-o de qualquer utilizador autenticado,
     * para qualquer id que existisse em `users`. A chave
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
    private function assertCanIssueAs(int $creatorId): void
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
            unset($proposal['cc_documents']);
        }

        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        return redirect()->intended(route($nextRoute));
    }

    public function resetProposalAndRedirect()
    {
        // Clear the proposal session and creator_id
        session()->forget('proposal');
        session()->forget('proposal.creator_id');

        // Redirect to business sector selection page to start a new proposal
        return redirect()->route('proposal.business-sector');
    }

    public function drafts(): Response
    {
        // Drafts are now stored in localStorage, this page just renders the component
        return Inertia::render('Proposal/Drafts');
    }

    public function getSessionData(Request $request)
    {
        // Return current proposal session data for client-side draft saving
        $proposal = session()->get('proposal', []);
        return response()->json($proposal);
    }

    public function restoreDraft(Request $request)
    {
        $draftData = $request->input('draft_data');
        
        if (!$draftData || !isset($draftData['steps'])) {
            return redirect()->back()->withErrors(['error' => 'Dados do rascunho inválidos.']);
        }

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

        // LF-100159 (revisão dupla do merge-train) — o rascunho vem do
        // localStorage do browser, logo do cliente: o `creator_id` que traz
        // decide a autoria (e a comissão) tal como no selectCreatorPost(), por
        // isso passa pela mesma regra. Um rascunho do próprio passa sempre.
        // Normaliza ANTES de verificar e grava o valor normalizado: um "5.9"
        // passava o (int) como 5 e o MySQL gravava-o como 6 (revisão 3).
        if (isset($draftData['creator_id']) && $draftData['creator_id'] !== '') {
            $creatorId = filter_var($draftData['creator_id'], FILTER_VALIDATE_INT);
            if ($creatorId === false) {
                abort(422, 'Rascunho com autor inválido.');
            }
            $this->assertCanIssueAs($creatorId);
            $draftData['creator_id'] = $creatorId;
        }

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
