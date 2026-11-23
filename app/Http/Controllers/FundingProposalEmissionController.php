<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\ProcessAssignmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Enums\IdentityDocumentTypeEnum;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\MockModeService;
use App\Support\EmissionCitizenCard;




class FundingProposalEmissionController extends Controller
{
    /**
     * The wizard steps that actually hold an account holder's data.
     *
     * Matching these by substring ("does the key contain 'holder'?") also picks
     * up the insurance steps 'proposal.policyholder-question' and
     * 'proposal.policyholder', which survive in the session when a user starts
     * an insurance proposal, goes back to the sector chooser and emits a funding
     * one instead. The question step carries no name/email/phone at all, so the
     * submission blew up with `Undefined array key "name"`.
     */
    private const HOLDER_STEPS = ['proposal.first-holder', 'proposal.second-holder'];

    private function getStepStoredData()
    {
        $proposal = session()->get('proposal');
        if (!isset($proposal['steps']))
            abort(404);

        $stepData = isset($proposal['steps']) && array_key_exists(Route::currentRouteName(), $proposal['steps'])
            ? $proposal['steps'][Route::currentRouteName()]
            : null;

        return $stepData;
    }

    private function fillFieldsForAccountHolder($holder, $data)
    {
        $holder->name = $data['name'];
        $holder->birth_date = $data['birth_date'];
        $holder->email = $data['email'];
        $holder->phone_number = $data['phone_number'];
    }

    private function createAccountHolderObject($data): AccountHolder
    {
        $holder = new AccountHolder();
        $this->fillFieldsForAccountHolder($holder, $data);
        return $holder;
    }

    private function getPreviousRouteBasedOnHolders()
    {
        $proposal = session()->get('proposal');
        if (!isset($proposal['steps']))
            abort(404);

        if (isset($proposal['steps']['proposal.second-holder']))
            return 'proposal.second-holder';
        else if (isset($proposal['steps']['proposal.first-holder']))
            return 'proposal.first-holder';
        else
            abort(404);
    }

    private function cleanupSecondHolderIfExists()
    {
        $proposal = session()->get('proposal');

        // LF-1556 — o CC carregado no passo do 2.º titular que deixou de existir.
        if (isset($proposal['cc_first']['proposal.second-holder'])) {
            session()->put('proposal', $proposal = EmissionCitizenCard::discard($proposal, 'proposal.second-holder'));
        }

        if (isset($proposal['steps']['proposal.second-holder'])) {
            // Remove the specific step
            unset($proposal['steps']['proposal.second-holder']);

            // Update the session with cleaned steps
            session()->put('proposal', $proposal);
        }
    }


    /** LF-1556 — ver PersonRequest::after(): uma leitura do CC não segue sem o consultor a ver. */
    private function requireCitizenCardReview(Request $request): void
    {
        $step = session()->get('proposal')['current_route'] ?? null;
        if (EmissionCitizenCard::needsReview(is_string($step) ? $step : null) && ! $request->boolean('cc_read_reviewed')) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cc_read_reviewed' => EmissionCitizenCard::REVIEW_MESSAGE]);
        }
    }

    public function firstHolder(): Response
    {
        $proposal = session()->get('proposal');
        // Entered through the funding shortcut? Then the sector step never
        // happened and going "back" to it would drop the user on the very
        // screen the shortcut exists to skip.
        $proposal['previous_route'] = !empty($proposal['skipped_sector'])
            ? 'homepage'
            : 'proposal.business-sector';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Funding/FirstHolder', ['stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], 'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal)]);
    }

    public function firstHolderPost(Request $request)
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            "name" => 'required|string|max:255',
            "birth_date" => ['required', 'date', 'before_or_equal:today'],
            "email" => 'required|string|email|max:255',
            "phone_number" => ['required', 'regex:/^[0-9+\s-]{7,20}$/'],
            "add_next_holder" => 'required|boolean',
        ], [
            'name.required' => 'O nome é obrigatório.',
            'name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'birth_date.required' => 'A data de nascimento é obrigatória.',
            'birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'birth_date.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'O email deve ser um endereço de email válido.',
            'email.max' => 'O email não pode ter mais de 255 caracteres.',
            'phone_number.required' => 'O número de telefone é obrigatório.',
            'phone_number.regex' => 'O número de telefone deve ter entre 7 e 20 caracteres e conter apenas números, espaços, hífens e o símbolo +.',
            'add_next_holder.required' => 'É necessário indicar se deseja adicionar outro titular.',
            'add_next_holder.boolean' => 'O valor para adicionar outro titular é inválido.',
        ]);

        $this->requireCitizenCardReview($request);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);

        if ($request->input('add_next_holder')) {
            return redirect()->intended(route('proposal.second-holder'));
        }

        $this->cleanupSecondHolderIfExists();
        return redirect()->intended(route('proposal.funding-details'));
    }

    public function secondHolder(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.first-holder';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);
        return Inertia::render('Proposal/Funding/SecondHolder', ['stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], 'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal)]);
    }

    public function secondHolderPost(Request $request)
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            "name" => 'required|string|max:255',
            "birth_date" => ['required', 'date', 'before_or_equal:today'],
            "email" => [
                'required',
                'string',
                'email',
                'max:255',
                function ($attribute, $value, $fail) {
                    // LF-101112 — the step key has a dot («proposal.first-holder»): data_get split it
                    // and always read null, so this check never refused anything.
                    $firstHolderEmail = session()->get('proposal')['steps']['proposal.first-holder']['email'] ?? null;
                    if ($firstHolderEmail && strcasecmp($firstHolderEmail, $value) === 0) {
                        $fail('O email do 2º titular deve ser diferente do 1º titular.');
                    }
                }
            ],
            "phone_number" => ['required', 'regex:/^[0-9+\s-]{7,20}$/'],
        ], [
            'name.required' => 'O nome é obrigatório.',
            'name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'birth_date.required' => 'A data de nascimento é obrigatória.',
            'birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'birth_date.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'O email deve ser um endereço de email válido.',
            'email.max' => 'O email não pode ter mais de 255 caracteres.',
            'phone_number.required' => 'O número de telefone é obrigatório.',
            'phone_number.regex' => 'O número de telefone deve ter entre 7 e 20 caracteres e conter apenas números, espaços, hífens e o símbolo +.',
        ]);

        $this->requireCitizenCardReview($request);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);

        // Convert POST route to GET route for back button (if applicable)
        $currentRoute = $proposal['current_route'];
        $previousRoute = str_replace('-post', '', $currentRoute);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return redirect()->intended(route('proposal.funding-details'));
    }

    public function fundingDetails(): Response
    {
        $proposal = session()->get('proposal');
        if (!$proposal || !isset($proposal['steps']['proposal.first-holder'])) {
            abort(404);
        }
        $proposal['current_route'] = Route::currentRouteName();
        $proposal['previous_route'] = isset($proposal['steps']['proposal.second-holder'])
            ? 'proposal.second-holder'
            : 'proposal.first-holder';
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Funding/FundingDetails', [
            'stepData' => $this->getStepStoredData(),
            'previousRoute' => $proposal['previous_route'],
        ]);
    }

    public function fundingDetailsPost(Request $request)
    {
        $validated = $request->validate([
            'requested_capital' => ['required', 'numeric', 'min:0.01', 'max:999999999999.99'],
            // LF-1494: the company type is back office only; the wizard has no
            // company data nor managing partners to collect.
            'financing_type' => ['nullable', 'string', 'max:255', \Illuminate\Validation\Rule::notIn(\App\Support\FinancingType::BACK_OFFICE_ONLY)],
            'down_payment' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'acquisition_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'notes' => ['nullable', 'string'],
        ], [
            'financing_type.not_in' => 'Este tipo de financiamento só pode ser criado pela gestão de crédito.',
            'requested_capital.required' => 'O capital solicitado é obrigatório.',
            'requested_capital.numeric' => 'O capital solicitado deve ser um número.',
            'requested_capital.min' => 'O capital solicitado deve ser pelo menos 0,01.',
            'requested_capital.max' => 'O capital solicitado não pode exceder 999.999.999.999,99.',
        ]);

        $validated['financing_type'] = !empty($validated['financing_type']) ? $validated['financing_type'] : null;
        $validated['down_payment'] = isset($validated['down_payment']) && $validated['down_payment'] !== '' ? (float) $validated['down_payment'] : null;
        $validated['acquisition_value'] = isset($validated['acquisition_value']) && $validated['acquisition_value'] !== '' ? (float) $validated['acquisition_value'] : null;
        $validated['notes'] = !empty(trim($validated['notes'] ?? '')) ? trim($validated['notes']) : null;

        $proposal = session()->get('proposal');
        // LF-101113 (t44 LOW) — holder 1 edited to holder 2's email after holder 2
        // was posted: back to the 2nd holder step with the message on its email.
        if (self::holdersShareEmail($proposal['steps'] ?? [])) {
            return redirect()->route('proposal.second-holder')
                ->withErrors(['email' => \App\Http\Controllers\ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE]);
        }
        $proposal['steps']['proposal.funding-details'] = $validated;
        $proposal['current_route'] = 'proposal.funding-details';
        session()->put('proposal', $proposal);

        return redirect()->intended(route('proposal.funding-cc-upload'));
    }

    public function emit(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = $this->getPreviousRouteBasedOnHolders();
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        Carbon::setLocale('pt');
        $currentMonth = ucfirst(Carbon::now()->translatedFormat('F'));
        return Inertia::render('Proposal/Funding/Emit', ['previousRoute' => $proposal['previous_route'], 'month' => $currentMonth]);
    }

    /** LF-101113 — both holder steps carry the same email (any case, spaces). */
    private static function holdersShareEmail(array $steps): bool
    {
        $first = trim((string) ($steps['proposal.first-holder']['email'] ?? ''));
        $second = trim((string) ($steps['proposal.second-holder']['email'] ?? ''));

        return $first !== '' && strcasecmp($first, $second) === 0;
    }

    public function emitPost(Request $request)
    {
        $proposal = session()->get('proposal');
        if (!$proposal || !isset($proposal['steps'])) {
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'general' => 'Sessão de proposta não encontrada. Por favor, recomece o processo.'
                ]);
            }
            abort(404);
        }

        // Check if mock mode is enabled
        if (MockModeService::isMockModeEnabled()) {
            return $this->handleMockFundingProposalSubmission($request, $proposal);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        $steps = $proposal['steps'];

        // This endpoint emits CREDIT proposals only. A session left with another
        // sector (a draft started as Imobiliário, or any stale step) used to die
        // at the status lookup below with a 500 after the whole form was filled
        // in; say what happened instead and keep the user's session intact.
        if ((int) ($steps['proposal.business-sector']['business_sector'] ?? 0) !== \App\Services\ProcessAssignmentService::SECTOR_CREDIT) {
            $message = 'Esta proposta foi iniciada noutro tipo de negócio e não pode ser emitida como financiamento. Volte ao início, escolha «Financiamentos» e preencha de novo.';
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }

        // LF-100554 — the mandatory check below counts session entries: drop
        // the ones whose file this session did not upload, and say so.
        [$proposal, $discarded, $unconfirmed, $duplicated] = CCDocumentController::reconcileFundingSessionDocuments($proposal);
        session()->put('proposal', $proposal);
        if (!empty($discarded)) {
            $message = CCDocumentController::discardedIdentityDocumentsMessage($discarded);
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message, 'cc_documents' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }
        // LF-1591 — both holders the same person (halfway through a swap):
        // nothing is filed until they differ again.
        if ($duplicated) {
            $message = CCDocumentController::DUPLICATED_HOLDERS_MESSAGE;
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message, 'cc_documents' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }
        // LF-1591 — a file whose holder changed too much to tell is neither
        // filed nor deleted until the consultant answers on the CC page.
        if (!empty($unconfirmed)) {
            $message = CCDocumentController::unconfirmedIdentityDocumentsMessage(array_column($unconfirmed, 'uploaded_for'));
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message, 'cc_documents' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }

        // LF-101113 — secondHolderPost only checks when the 2nd holder step is
        // posted: holder 1 edited afterwards to holder 2's email, then a jump to
        // funding-details, reached here with one email for both RGPD requests. Runs after the
        // LF-1591 checks: a full duplicate (a swap seen halfway) keeps its own message.
        if (self::holdersShareEmail($steps)) {
            $message = \App\Http\Controllers\ProcessManagementController::SAME_HOLDER_EMAIL_MESSAGE;
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }

        [$proposal, $importantDropped] = CCDocumentController::reconcileImportantDocument($proposal);
        session()->put('proposal', $proposal);
        if ($importantDropped) {
            $message = CCDocumentController::IMPORTANT_DOCUMENT_DISCARDED_MESSAGE;
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['general' => $message]);
            }
            return response()->json(['error' => $message], 422);
        }

        // Validate CC document uploads when mandatory (funding-specific flag).
        if (\App\Models\GeneralSetting::isCCUploadMandatoryFunding()) {
            // LF-100376: conta o ficheiro, não só a chave — um rascunho restaurado
            // pode trazer o caminho de um ficheiro que a limpeza diária já apagou.
            $ccDocuments = \App\Support\WizardTempUpload::usableCcDocuments($proposal['cc_documents'] ?? []);
            $missingDocs = [];

            foreach ($steps as $stepKey => $step) {
                if (!in_array($stepKey, self::HOLDER_STEPS, true)) continue;

                $titularType = 'account_holder';
                $titularIndex = $stepKey === 'proposal.first-holder' ? 0 : 1;
                $titularName = $step['name'] ?? 'Titular ' . ($titularIndex + 1);

                // The document type is whatever the consultant picked on the upload
                // page — it lives in the cc_documents entries, not the holder step
                // (the holder form never captures it). Fall back to the step / 'cc'.
                $titularDoc = collect($ccDocuments)->first(fn ($d) =>
                    ($d['titular_type'] ?? 'account_holder') === $titularType
                    && (int)($d['titular_index'] ?? 0) === $titularIndex
                );
                $docTypeStr = $titularDoc['document_type'] ?? ($step['identity_document_type'] ?? 'cc');

                try {
                    $docType = IdentityDocumentTypeEnum::from($docTypeStr);
                } catch (\ValueError $e) {
                    $docType = IdentityDocumentTypeEnum::CC;
                    $docTypeStr = 'cc';
                }

                if ($docType->requiresTwoSides()) {
                    if (!isset($ccDocuments["{$titularType}_{$titularIndex}_{$docTypeStr}_front"])) {
                        $missingDocs[] = "Frente do documento de {$titularName}";
                    }
                    if (!isset($ccDocuments["{$titularType}_{$titularIndex}_{$docTypeStr}_back"])) {
                        $missingDocs[] = "Verso do documento de {$titularName}";
                    }
                } else {
                    if (!isset($ccDocuments["{$titularType}_{$titularIndex}_{$docTypeStr}_single"])) {
                        $missingDocs[] = "Documento de identificação de {$titularName}";
                    }
                }
            }

            if (!empty($missingDocs)) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'cc_documents' => 'Documentos de identificação em falta: ' . implode(', ', $missingDocs) . '.',
                    ]);
                }
                return response()->json(['error' => 'Documentos de identificação em falta'], 422);
            }
        }

        try {
            DB::beginTransaction();

            $proposalDB = new Proposal();
            $proposalDB->business_sector_id = $steps['proposal.business-sector']['business_sector'];
            // Use creator_id from session if set (for Coordinator creating on behalf), otherwise use current user
            $proposalDB->creator_id = session()->get('proposal.creator_id', Auth::user()->id);
            // Credit only (LF-148) — this wizard also emits proposals for other
            // business sectors, and those keep their previous behaviour untouched.
            // Same two rules as ProcessManagementController::store(), the other
            // in-app entry point for creating a credit process:
            //  - the responsible follows the associated agent;
            //  - only a credit manager keeps the process she creates; everyone
            //    else leaves it unassigned for someone to triage.
            if ((int) $proposalDB->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT) {
                $proposalDB->assigned_id = $proposalDB->creator_id;
                $proposalDB->credit_manager_id = ProcessAssignmentService::creditManagerOnCreate(
                    User::find($proposalDB->creator_id)
                );
            }
            $proposalDB->proposal_status_id = ProposalStatus::where('business_sector_id', $proposalDB->business_sector_id)->where('slug', 'funding-pending-validation')->first()->id;
            $proposalDB->save();
            $proposalDB->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $proposalDB->proposal_status_id,
                'user_id' => $proposalDB->creator_id,
                'description' => "Submetido para validação"
            ]));
            $proposalDB->save();
            $firstHolder = $steps['proposal.first-holder'];
            $fundingDetails = $steps['proposal.funding-details'] ?? [];
            if (empty($fundingDetails) && (isset($firstHolder['requested_capital']) || isset($firstHolder['financing_type']) || isset($firstHolder['down_payment']))) {
                $fundingDetails = [
                    'requested_capital' => $firstHolder['requested_capital'] ?? null,
                    'financing_type' => $firstHolder['financing_type'] ?? null,
                    'down_payment' => $firstHolder['down_payment'] ?? null,
                    'acquisition_value' => $firstHolder['acquisition_value'] ?? null,
                    'notes' => $firstHolder['notes'] ?? null,
                ];
            }
            $requestedCapital = (float) ($fundingDetails['requested_capital'] ?? $firstHolder['requested_capital'] ?? 0);
            $downPayment = isset($fundingDetails['down_payment']) && $fundingDetails['down_payment'] !== '' && $fundingDetails['down_payment'] !== null
                ? (float) $fundingDetails['down_payment']
                : 0;
            $acquisitionValue = isset($fundingDetails['acquisition_value']) && $fundingDetails['acquisition_value'] !== '' && $fundingDetails['acquisition_value'] !== null
                ? (float) $fundingDetails['acquisition_value']
                : null;

            $fundingProposal = new FundingProposal();
            $fundingProposal->requested_capital = $requestedCapital;
            $fundingProposal->financing_type = $fundingDetails['financing_type'] ?? null;
            $fundingProposal->down_payment = $downPayment > 0 ? $downPayment : null;
            // Valor de Aquisição — guarda tanto o valor atual como o valor submetido
            // (imutável), tal como na criação de processo.
            $fundingProposal->acquisition_value = $acquisitionValue;
            $fundingProposal->acquisition_value_submitted = $acquisitionValue;
            $fundingProposal->notes = $fundingDetails['notes'] ?? null;
            // LF-1588: o «Capital requisitado» é o empréstimo; a entrada não se subtrai.
            $fundingProposal->loan_capital = $requestedCapital;
            $proposalDB->proposalDetails()->save($fundingProposal);


            foreach ($steps as $key => $step) {
                if (in_array($key, self::HOLDER_STEPS, true)) {
                    $person = $this->createAccountHolderObject($steps[$key]);
                    if ($key == 'proposal.first-holder') {
                        $person->first_holder = true;
                    }
                    $fundingProposal->accountHolders()->save($person);
                }
            }
            $proposalDB->proposalDetails()->save($fundingProposal);
            $proposalDB->save();

            // Process CC documents from session
            $this->processCCDocumentsFromSession($proposalDB, $proposal);

            // LF-249 — anexar o "Documento Importante" da emissão ao processo.
            CCDocumentController::persistImportantDocumentFromSession($proposalDB, $proposal);

            DB::commit();

            // Dispatch notification (best-effort — never block the flow)
            try {
                $firstHolderName = $steps['proposal.first-holder']['name'] ?? null;

                EmailNotificationService::send(
                    'new_funding_proposal',
                    [
                        'proposal_id' => $proposalDB->id,
                        'proposal_number' => $proposalDB->number,
                        'client_name' => $firstHolderName,
                        'requested_capital' => $requestedCapital,
                        // Name of whoever submitted the process (may be a consultant or
                        // any other role, e.g. a coordinator creating on someone's behalf).
                        'submitted_by' => $proposalDB->creator?->name ?? 'N/A',
                    ],
                    $proposalDB,
                    null,
                    Auth::id()
                );

                // Nobody was assigned on creation → tell everyone who can assign one:
                // CEO, Super Gestor(a) and the DDJ of this structure. Recipients that
                // do not resolve (e.g. no DDJ above it) are simply skipped.
                if (!$proposalDB->credit_manager_id) {
                    EmailNotificationService::send(
                        'gc_process_unassigned',
                        [
                            'proposal_id' => $proposalDB->id,
                            'proposal_number' => $proposalDB->number,
                            'client_name' => $firstHolderName,
                            'submitted_by_name' => $proposalDB->creator?->name,
                            'detail_url' => url("/processos/detalhe/{$proposalDB->detailKey()}"),
                        ],
                        $proposalDB->fresh(),
                        null,
                        Auth::id()
                    );
                }
            } catch (\Exception $e) {
                Log::warning('Failed to send new funding proposal notification: ' . $e->getMessage());
            }

            // Assigned on creation through the creator's default-GC field →
            // audit it and tell the GC. No-op when unassigned or self-kept
            // (and for the non-credit sectors this wizard also serves, where
            // credit_manager_id is never set).
            ProcessAssignmentService::recordDefaultGcAssignment($proposalDB, $firstHolderName ?? null);

            // RGPD consent request — one per account holder. Each data subject
            // must give their own consent (Art. 6/7 RGPD). Centralised in the
            // model so the public + staff creation flows stay in lockstep.
            // Um dispatch que não envia nada deixava o processo a viver sem um
            // único consentimento registado; o próprio dispatchForProposal
            // regista agora esse no-op com o motivo.
            try {
                ProposalRgpdConsent::dispatchForProposal($proposalDB, 'funding emission');
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch RGPD consent requests: ' . $e->getMessage(), [
                    'proposal_id' => $proposalDB->id,
                ]);
            }

            // LF-324 — the draft this session continued is now a proposal.
            \App\Models\ProposalDraft::forgetSessionDraft(Auth::id(), session()->get('proposal', []));

            // Clear session after successful submission
            session()->forget('proposal');

            // LF-1756 — straight to the stage the new process sits in («RGPD
            // enviado», or «Novo» when the consent email could not go). Not
            // back(): that is the CC-upload page, whose wizard session was just
            // cleared, so it answered «A sessão da proposta expirou» and the
            // global flash toast (LF-1622) showed that instead of the success.
            if ($request->header('X-Inertia')) {
                session()->flash('proposal_submitted', true);
                session()->flash('proposal_id', $proposalDB->id);
                session()->flash('success', 'Proposta de financiamento emitida com sucesso!');

                return redirect()->route('process.stage', ['stage' => $proposalDB->fresh()->stage ?: 'Novo']);
            }

            // For non-Inertia requests, redirect normally
            return redirect()->route('proposal.business-sector')->with('success', 'Proposta de financiamento emitida com sucesso!');
        } catch (\Exception $e) {
            // Rollback the transaction on failure
            DB::rollBack();

            $message = $e->getMessage();

            \Log::error('Funding proposal submission error: ' . $message, ['exception' => $e]);

            // The raw driver message carries the SQL and its bound values, so it
            // never goes to the user — only a message they can act on.
            $userMessage = 'Ocorreu um erro ao submeter a proposta. Por favor, tente novamente.';
            if (str_contains($message, 'Out of range') || str_contains($message, 'out of range') || str_contains($message, '22003')) {
                $userMessage = 'Um dos valores monetários excede o limite permitido. Utilize valores até 999.999.999.999,99 €.';
            }

            // Handle the exception with proper error response
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'general' => $userMessage
                ]);
            }

            throw $e;
        }
    }

    /**
     * Handle mock funding proposal submission (session-based, no database)
     */
    private function handleMockFundingProposalSubmission(Request $request, array $proposal)
    {
        $steps = $proposal['steps'];

        $firstHolder = $steps['proposal.first-holder'] ?? [];
        $fundingDetails = $steps['proposal.funding-details'] ?? [];
        if (empty($fundingDetails) && (isset($firstHolder['requested_capital']) || isset($firstHolder['financing_type']) || isset($firstHolder['down_payment']))) {
            $fundingDetails = [
                'requested_capital' => $firstHolder['requested_capital'] ?? null,
                'financing_type' => $firstHolder['financing_type'] ?? null,
                'down_payment' => $firstHolder['down_payment'] ?? null,
                'acquisition_value' => $firstHolder['acquisition_value'] ?? null,
                'notes' => $firstHolder['notes'] ?? null,
            ];
        }
        $requestedCapital = isset($fundingDetails['requested_capital']) ? (float) $fundingDetails['requested_capital'] : (isset($firstHolder['requested_capital']) ? (float) $firstHolder['requested_capital'] : 0);
        $downPayment = isset($fundingDetails['down_payment']) && $fundingDetails['down_payment'] !== '' && $fundingDetails['down_payment'] !== null
            ? (float) $fundingDetails['down_payment']
            : 0;
        $acquisitionValue = isset($fundingDetails['acquisition_value']) && $fundingDetails['acquisition_value'] !== '' && $fundingDetails['acquisition_value'] !== null
            ? (float) $fundingDetails['acquisition_value']
            : null;
        $loanCapital = $requestedCapital; // LF-1588: sem subtrair a entrada

        // Build mock proposal structure
        $mockProposal = [
            'business_sector_id' => 2, // Funding
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->first()?->id ?? 1,
            'creator_id' => Auth::id(),
            'steps' => $steps,
            'proposal_details' => [
                'requested_capital' => $requestedCapital ?: null,
                'financing_type' => $fundingDetails['financing_type'] ?? null,
                'down_payment' => $downPayment > 0 ? $downPayment : null,
                'acquisition_value' => $acquisitionValue,
                'acquisition_value_submitted' => $acquisitionValue,
                'loan_capital' => $loanCapital,
                'notes' => $fundingDetails['notes'] ?? null,
                'account_holders' => [],
            ],
        ];

        // Add account holders
        foreach ($steps as $key => $step) {
            if (in_array($key, self::HOLDER_STEPS, true)) {
                $holder = $step;
                if ($key == 'proposal.first-holder') {
                    $holder['first_holder'] = true;
                }
                $mockProposal['proposal_details']['account_holders'][] = $holder;
            }
        }

        // Store in session
        $mockId = MockModeService::storeMockProposal($mockProposal);

        // Also create a mock process so it appears in credit processes page
        // LF-1756 — the stage a real process reaches once the consent email
        // goes («RGPD enviado»), where the trainee is taken next; at «Novo»
        // the list they land on was empty.
        $mockProcess = [
            'business_sector_id' => 2, // Funding
            'creator_id' => Auth::id(),
            'stage' => 'RGPD enviado',
            'priority' => 'media',
            'pending_side' => 'Cliente',
            'proposal_status_id' => $mockProposal['proposal_status_id'],
            'proposal_details' => $mockProposal['proposal_details'],
        ];
        MockModeService::storeMockProcess($mockProcess);

        // Clear session proposal data
        session()->forget('proposal');

        // LF-1756 — see the real path: never back() to the cleared wizard.
        if ($request->header('X-Inertia')) {
            session()->flash('proposal_submitted', true);
            session()->flash('proposal_id', $mockId);
            session()->flash('success', 'Proposta de financiamento (Modo de Treino) emitida com sucesso!');
            session()->flash('is_mock', true);

            return redirect()->route('process.stage', ['stage' => $mockProcess['stage']]);
        }

        // For non-Inertia requests, redirect normally
        return redirect()->route('proposal.business-sector')->with('success', 'Proposta de financiamento (Modo de Treino) emitida com sucesso!');
    }

    /**
     * Show CC upload page for funding proposals
     */
    public function fundingCCUpload(): Response
    {
        $proposal = session()->get('proposal');
        if (!$proposal || !isset($proposal['steps'])) {
            abort(404);
        }

        // Previous step is always funding-details (dados do financiamento) when that step exists
        $previousRoute = isset($proposal['steps']['proposal.funding-details'])
            ? 'proposal.funding-details'
            : (($currentRoute = $proposal['current_route'] ?? null) ? str_replace('-post', '', $currentRoute) : null);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        // Extract titulars information for display
        $titulars = [];
        $steps = $proposal['steps'] ?? [];

        if (isset($steps['proposal.first-holder'])) {
            $titulars[] = [
                'name' => $steps['proposal.first-holder']['name'] ?? 'Titular 1',
                'type' => 'account_holder',
                'index' => 0,
                'identity_document_type' => $steps['proposal.first-holder']['identity_document_type'] ?? 'cc',
            ];
        }

        if (isset($steps['proposal.second-holder'])) {
            $titulars[] = [
                'name' => $steps['proposal.second-holder']['name'] ?? 'Titular 2',
                'type' => 'account_holder',
                'index' => 1,
                'identity_document_type' => $steps['proposal.second-holder']['identity_document_type'] ?? 'cc',
            ];
        }

        // LF-100556 — the upload posts this back; a page left open while the
        // holder was replaced in another tab is refused instead of misfiling.
        foreach ($titulars as &$titular) {
            $titularStep = CCDocumentController::fundingTitularStep($titular['index']);
            $titular['token'] = CCDocumentController::fundingTitularToken($titularStep, $steps[$titularStep]);
        }
        unset($titular);

        // LF-100554 — never show as uploaded a file this session did not upload.
        // LF-100556 — nor one uploaded for a holder the step no longer names.
        // LF-1591 — nor one whose holder changed too much to tell: asked instead.
        [$proposal, $discardedIdentityDocuments, $unconfirmedIdentityDocuments, $duplicatedHolders] = CCDocumentController::reconcileFundingSessionDocuments($proposal);
        session()->put('proposal', $proposal);
        // LF-100376 (depois da reconciliação acima): só o que a emissão vai
        // contar (o ficheiro ainda existe) — a página não pode mostrar como
        // carregado um CC que a limpeza já apagou.
        $proposal = \App\Support\WizardTempUpload::withoutMissingFiles($proposal);

        $existingDocuments = collect($proposal['cc_documents'] ?? [])->reject(fn ($doc) => !empty($doc['unconfirmed']) || !empty($doc['held']))->map(fn($doc) => [
            'titular_type' => $doc['titular_type'],
            'titular_index' => $doc['titular_index'],
            'document_type' => $doc['document_type'],
            'side' => $doc['side'],
            'name' => $doc['original_name'],
            'size' => $doc['size'],
        ])->values()->toArray();

        // LF-249 — o "Documento Importante" já carregado nesta sessão (single slot),
        // só se foi esta sessão a carregá-lo (LF-100554).
        [$proposal, $discardedImportantDocument] = CCDocumentController::reconcileImportantDocument($proposal);
        session()->put('proposal', $proposal);
        $importantDocument = isset($proposal['important_document'])
            ? ['name' => $proposal['important_document']['original_name'] ?? 'Documento', 'size' => $proposal['important_document']['size'] ?? null]
            : null;

        return Inertia::render('Proposal/Funding/CCUpload', [
            'previousRoute' => $proposal['previous_route'],
            'titulars' => $titulars,
            'ccUploadMandatory' => \App\Models\GeneralSetting::isCCUploadMandatoryFunding(),
            'existingDocuments' => $existingDocuments,
            'importantDocument' => $importantDocument,
            'discardedIdentityDocuments' => $discardedIdentityDocuments,
            'unconfirmedIdentityDocuments' => $unconfirmedIdentityDocuments,
            'duplicatedHolders' => $duplicatedHolders,
            'discardedImportantDocument' => $discardedImportantDocument,
        ]);
    }

    /**
     * Process identity documents from session and store them properly
     */
    private function processCCDocumentsFromSession(Proposal $proposalDB, array $proposalSession)
    {
        // Skip file processing for Trainee users in mock mode - files are not stored
        if (MockModeService::isMockModeEnabled()) {
            return;
        }

        if (!isset($proposalSession['cc_documents']) || empty($proposalSession['cc_documents'])) {
            return;
        }

        $fundingProposal = $proposalDB->proposalDetails;

        foreach ($proposalSession['cc_documents'] as $key => $ccData) {
            try {
                // Use data from ccData array instead of parsing key (key parsing fails when titular_type contains underscore)
                // The ccData array contains: titular_type, titular_index, document_type, side
                // LF-1591 — never file a document still waiting for an answer.
                if (!empty($ccData['unconfirmed']) || !empty($ccData['held'])) {
                    continue;
                }

                $titularType = $ccData['titular_type'] ?? 'account_holder';
                $titularIndex = (int)($ccData['titular_index'] ?? 0);
                $documentType = $ccData['document_type'] ?? 'cc';
                $side = $ccData['side'] ?? 'front';

                // Get account holder from database
                $accountHolders = $fundingProposal->accountHolders;
                $titular = $accountHolders->get($titularIndex);

                if (!$titular) {
                    continue; // Skip if titular not found
                }

                // Get file from temp storage
                // LF-100554 — temp_path is client-controllable (restoreDraft):
                // only a file in this session's own temp folder is copied.
                $tempPath = CCDocumentController::ownedTempPath($ccData['temp_path'] ?? null, CCDocumentController::CC_TEMP_DIR, 'funding-submit');
                if ($tempPath === null || !Storage::disk('local')->exists($tempPath)) {
                    continue; // Skip if file not found
                }

                // Create UploadedFile instance from stored file
                $filePath = Storage::disk('local')->path($tempPath);
                $uploadedFile = new \Illuminate\Http\UploadedFile(
                    $filePath,
                    $ccData['original_name'],
                    $ccData['mime_type'],
                    null,
                    true
                );

                // Store identity document using service
                DocumentStorageService::storeIdentityDocument(
                    $uploadedFile,
                    $proposalDB,
                    $titular,
                    'account_holder',
                    $documentType,
                    $side
                );

                // Delete temp file
                CCDocumentController::deleteOwnedTemp($tempPath, 'funding-submit');

            } catch (\Exception $e) {
                // Log error but don't fail the entire proposal creation
                \Illuminate\Support\Facades\Log::error('Failed to process CC document: ' . $e->getMessage());
            }
        }
    }
}
