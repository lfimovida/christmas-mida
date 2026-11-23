<?php

namespace App\Http\Controllers;

use App\Models\FamilyRelationship;
use App\Models\Gender;
use App\Models\InsuranceRgpdConsent;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\User;
use App\Models\InsuredPerson;
use App\Models\PaymentSplitting;
use App\Models\Policyholder;
use App\Models\HomeLifeInsuranceType;
use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceRisk;
use App\Models\Proposal;
use App\Support\EmissionCitizenCard;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use App\Http\Requests\PersonRequest;
use App\Models\FullLifeProposal;
use App\Models\HealthHolpitalizationProposal;
use App\Models\HomeLifeProposal;
use App\Models\InsuranceProposal;
use App\Models\PersonalAccidentsProposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Services\DocumentStorageService;
use App\Services\MockModeService;
use App\Enums\IdentityDocumentTypeEnum;


class InsuranceProposalEmissionController extends Controller
{
    /**
     * LF-100312 — o tipo de seguro que a lead já traz, pelo slug de
     * InsuranceType: o simulador público que a criou (Simulation::simulation_type)
     * ou o cartão de seguro do microsite (a chave de MicrositeController::PRODUCTS,
     * escrita como 1.ª linha «Produto: …» das notas). O «Seguro Crédito
     * Habitação» do microsite fica de fora: entra como lead de financiamento.
     */
    private const LEAD_SIMULATION_TYPE_SLUGS = [
        'health' => 'health-hospitalization',
        'vh' => 'home-life',
        'personal-accidents' => 'personal-accidents',
        'vp' => 'full-life',
    ];

    private const LEAD_MICROSITE_PRODUCT_SLUGS = [
        'saude' => 'health-hospitalization',
        'acidentes_pessoais' => 'personal-accidents',
        'vida_pleno' => 'full-life',
    ];

    /**
     * LF-100312 — «Converter em proposta» de uma lead de seguro: semeia a sessão
     * do assistente de emissão (como o startFunding() e a Mida fazem) e devolve
     * o URL do passo seguinte. Com o tipo de seguro conhecido salta para a
     * pergunta do tomador; sem ele, para a escolha do tipo. Os contactos da lead
     * ficam em `lead_prefill` e só preenchem o formulário do tomador (o
     * formulário guardado de um passo ganha sempre). A ligação lead → proposta
     * faz-se na submissão (linkLeadToEmittedProposal).
     */
    public static function startFromLead(Lead $lead, User $user): string
    {
        $type = self::insuranceTypeForLead($lead);

        $name = trim((string) $lead->name);
        $prefill = array_filter([
            'name' => $name === Lead::PLACEHOLDER_NAME ? '' : $name,
            'email' => trim((string) $lead->email),
            'phone_number' => trim((string) $lead->phone),
        ], fn ($value) => $value !== '');

        $steps = ['proposal.business-sector' => ['business_sector' => 1]];
        if ($type) {
            $steps['proposal.insurance-type'] = ['insurance' => $type->id];
        }

        session()->put('proposal', [
            'steps' => $steps,
            'current_route' => $type ? 'proposal.insurance-type' : 'proposal.business-sector',
            'previous_route' => null,
            'creator_id' => $user->id,
            'lead_id' => $lead->id,
            'lead_prefill' => $prefill,
        ]);

        return route($type ? 'proposal.policyholder-question' : 'proposal.insurance-type');
    }

    /** O tipo de seguro da lead, ou null quando ela não o diz. */
    public static function insuranceTypeForLead(Lead $lead): ?InsuranceType
    {
        $slug = null;

        $simulationType = $lead->simulations()->value('simulation_type');
        if ($simulationType !== null) {
            $slug = self::LEAD_SIMULATION_TYPE_SLUGS[$simulationType] ?? null;
        }

        if (! $slug && $lead->source === 'microsite') {
            $firstLine = trim(strtok((string) $lead->notes, "\n") ?: '');
            foreach (self::LEAD_MICROSITE_PRODUCT_SLUGS as $product => $productSlug) {
                if ($firstLine === 'Produto: ' . MicrositeController::PRODUCTS[$product]['label']) {
                    $slug = $productSlug;
                    break;
                }
            }
        }

        return $slug ? InsuranceType::where('slug', $slug)->first() : null;
    }

    /**
     * LF-100312 — liga a lead convertida à proposta de seguro acabada de emitir.
     *
     * A sessão do assistente pode vir de um rascunho do browser
     * (ProposalEmissionController::restoreDraft), por isso o `lead_id` é um dado
     * do cliente: só se liga uma lead de seguro que este utilizador converteu,
     * que ainda pode trabalhar (findOwnedLead, outra vez, agora) e que ainda
     * não tem proposta. Melhor esforço: a proposta já está gravada.
     */
    /**
     * LF-100312 — o tomador emitido é a pessoa da lead: o mesmo email, o mesmo
     * telefone (normalizado) ou o mesmo nome (sem acentos, maiúsculas nem
     * espaços a mais).
     */
    private static function policyholderMatchesLead(array $steps, Lead $lead): bool
    {
        $holder = ! empty($steps['proposal.policyholder-question']['is_first_insured'])
            ? ($steps['proposal.first-insured-person'] ?? [])
            : ($steps['proposal.policyholder'] ?? []);

        $email = fn ($value) => mb_strtolower(trim((string) $value));
        if ($email($lead->email) !== '' && $email($lead->email) === $email($holder['email'] ?? null)) {
            return true;
        }

        $leadPhone = Lead::normalisePhone($lead->phone);
        if ($leadPhone && $leadPhone === Lead::normalisePhone($holder['phone_number'] ?? null)) {
            return true;
        }

        $name = fn ($value) => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii(\Illuminate\Support\Str::squish((string) $value)));
        $leadName = $name($lead->name);

        return $leadName !== '' && $leadName !== $name(Lead::PLACEHOLDER_NAME) && $leadName === $name($holder['name'] ?? null);
    }

    private function linkLeadToEmittedProposal(array $proposalSession, Proposal $proposalDB): void
    {
        $leadId = filter_var($proposalSession['lead_id'] ?? null, FILTER_VALIDATE_INT);
        if (! $leadId) {
            return;
        }

        try {
            $lead = Lead::find($leadId);
            if (! $lead || $lead->interest !== 'seguro') {
                return;
            }
            if (! $lead->activities()->where('event', 'converted')->where('author_id', Auth::id())->exists()) {
                return;
            }
            // E ainda a pode trabalhar hoje: a lead pode ter mudado de
            // estrutura desde a conversão (um rascunho antigo).
            if (! app(LeadController::class)->userMayWorkLead($lead, Auth::user())) {
                return;
            }
            // Um URL guardado ou um segundo separador ainda com a sessão da
            // conversão pode estar a emitir a proposta de outro cliente: só
            // se liga quando o tomador é a pessoa da lead.
            if (! self::policyholderMatchesLead($proposalSession['steps'] ?? [], $lead)) {
                \Log::info('Lead ' . $lead->id . ': not linked to insurance proposal ' . $proposalDB->id . ' (policyholder does not match the lead).');

                return;
            }
            if (! Lead::whereKey($lead->id)->whereNull('proposal_id')->update(['proposal_id' => $proposalDB->id])) {
                return;
            }

            $lead->logActivity('converted', Auth::id(), 'Proposta de seguro ' . ($proposalDB->number ?: ('#' . $proposalDB->id)) . ' emitida a partir da lead.', [
                'proposal_id' => $proposalDB->id,
                'proposal_number' => $proposalDB->number,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Lead ' . $leadId . ': failed to link emitted insurance proposal ' . $proposalDB->id . ': ' . $e->getMessage());
        }
    }

    private function getInsuranceIDFromProposal()
    {
        $proposal = session()->get('proposal');
        $insuranceId = $proposal['steps']['proposal.insurance-type']['insurance'] ?? null;

        // LF-1670: every later page reads the chosen insurance type, but the
        // session can lose it (switching the sector to Financiamentos clears
        // all steps; a bookmark or browser history then reopens a later
        // insurance page). Send the user back to choose it instead of failing;
        // when the session is no longer an insurance proposal, back to the
        // sector chooser, or the type would be picked under the wrong sector
        // and the submission would fail at the end.
        if ($insuranceId === null) {
            $sector = $proposal['steps']['proposal.business-sector']['business_sector'] ?? null;
            $route = (int) $sector === 1 ? 'proposal.insurance-type' : 'proposal.business-sector';

            throw new HttpResponseException(redirect()->route($route));
        }

        return $insuranceId;
    }

    private function fillFieldsForPerson($person, $data)
    {
        $isPolicyholder = $person instanceof Policyholder;
        $entityType = $isPolicyholder ? ($data['entity_type'] ?? 'singular') : 'singular';
        $isCompanyHolder = $isPolicyholder && $entityType === 'company';

        if ($isPolicyholder) {
            $person->entity_type = $entityType;
        }

        $person->name = $data['name'];
        $person->taxpayer_number = $data['taxpayer_number'];
        $person->email = $data['email'] ?? null;
        $person->phone_number = $data['phone_number'];
        $person->address = $data['address'];
        $person->zip_code = $data['zip_code'];
        $person->resides_in_portugal = (bool) ($data['resides_in_portugal'] ?? true);
        $person->residence_country = $person->resides_in_portugal
            ? null
            : ($data['residence_country'] ?? null);

        // Singular-only fields. For a company holder these stay null in the DB
        // (columns were made nullable for policyholders in migration
        // 2026_04_30_155533). Insured persons always go through this branch.
        $person->citizen_card = $isCompanyHolder ? null : ($data['citizen_card'] ?? null);
        $person->citizen_card_expiration = $isCompanyHolder ? null : ($data['citizen_card_expiration'] ?? null);
        if (isset($data['identity_document_type']) && !$isCompanyHolder) {
            $person->identity_document_type = $data['identity_document_type'];
        } elseif ($isCompanyHolder) {
            $person->identity_document_type = null;
        }
        $person->birth_date = $isCompanyHolder ? null : ($data['birth_date'] ?? null);
        $person->place_of_birth = $isCompanyHolder ? null : ($data['place_of_birth'] ?? null);
        $person->citizenship = $isCompanyHolder ? null : ($data['citizenship'] ?? null);
        $person->gender_id = $isCompanyHolder ? null : ($data['gender'] ?? null);
        $person->marital_status = $isCompanyHolder ? null : ($data['marital_status'] ?? null);
        $person->profession = $isCompanyHolder ? null : ($data['profession'] ?? null);

        // weight/height/health_issues remain NOT NULL on insured_people, so we
        // keep '' as default for non-company persons; for company holders we
        // set null (column is nullable on policyholders only).
        $person->weight = $isCompanyHolder ? null : ($data['weight'] ?? '');
        $person->height = $isCompanyHolder ? null : ($data['height'] ?? '');
        $person->health_issues = $isCompanyHolder ? null : ($data['health_issues'] ?? '');
    }
    /**
     * LF-1773 — the consultant's WhatsApp answer on the policyholder's step,
     * as the first history row. No email row: email counts as authorised
     * until the client answers (19/11). A draft saved before LF-1773 has no
     * answer: the proposal then reads «por perguntar». Off with the flag.
     */
    private function recordContactConsent(Policyholder $policyholder, array $data): void
    {
        if (! \App\Models\ClientContactConsent::insuranceEnabled()) {
            return;
        }
        $answer = $data['contact_consent_whatsapp'] ?? null;
        if ($answer === null || $answer === '') {
            return;
        }

        \App\Models\ClientContactConsent::record(
            $policyholder,
            [\App\Models\ClientContactConsent::CHANNEL_WHATSAPP => filter_var($answer, FILTER_VALIDATE_BOOLEAN)],
            \App\Models\ClientContactConsent::SOURCE_CONSULTANT_DECLARED,
            \App\Models\ClientContactConsent::WIZARD_QUESTIONS,
            Auth::user(),
            request()->ip(),
            request()->userAgent(),
        );
    }

    private function createPolicyholderObject($data): Policyholder
    {
        $person = new Policyholder();
        $this->fillFieldsForPerson($person, $data);
        return $person;
    }

    private function createInsuredPersonObject($data): InsuredPerson
    {
        $person = new InsuredPerson();
        $this->fillFieldsForPerson($person, $data);
        $person->family_relationship_id = $data['family_relationship_id'] ?? null;
        return $person;
    }

    private function cleanupInsuredPeopleIfRequired()
    {
        $proposal = session()->get('proposal');
        $currentRoute = $proposal['current_route'];

        if (isset($proposal['steps']) && isset($proposal['steps'][$currentRoute])) {
            $steps = $proposal['steps'];
            $stepKeys = array_keys($steps);
            $currentIndex = array_search($proposal['current_route'], $stepKeys);

            if ($currentIndex !== false) {
                // Remove the insured people after the current one (this person
                // answered «no» to adding another). LF-100561 — only them: the
                // product step (IBAN, splitting, plan…) does not depend on who
                // the insured people are, and wiping it made every return to a
                // person look like the answers were lost. Identity documents
                // follow the person (reconcileInsuranceSessionDocuments).
                $proposal['steps'] = array_filter($steps, function ($key) use ($stepKeys, $currentIndex) {
                    return array_search($key, $stepKeys, true) <= $currentIndex
                        || !str_ends_with($key, '-insured-person');
                }, ARRAY_FILTER_USE_KEY);

                // Update the session with cleaned steps
                session()->put('proposal', $proposal);
            }
        }
    }

    private function choosePageToGoAfterAddingInsuredPeople()
    {
        $this->cleanupInsuredPeopleIfRequired();

        $insurance = InsuranceType::where('id', $this->getInsuranceIDFromProposal())->first()->name;


        switch ($insurance) {
            case "Seguro de Saúde e Hospitalização":
                return redirect()->intended(route('proposal.health-hospitalization-insurance-step-1'));

            case "Seguro de Vida Habitação":
                return redirect()->intended(route('proposal.home-life-insurance-step-1'));

            case "Seguro de Acidentes Pessoais Global":
                return redirect()->intended(route('proposal.personal-accidents-insurance-step-1'));

            case "Seguro de Vida Pleno":
                return redirect()->intended(route('proposal.full-life-insurance-step-1'));

            default:
                abort(404);
                break;
        }
    }

    private function getPreviousRouteBasedOnInsuredPeople()
    {
        $proposal = session()->get('proposal');
        if (!isset($proposal['steps']))
            abort(404);

        if (isset($proposal['steps']['proposal.fourth-insured-person']))
            return 'proposal.fourth-insured-person';
        else if (isset($proposal['steps']['proposal.third-insured-person']))
            return 'proposal.third-insured-person';
        else if (isset($proposal['steps']['proposal.second-insured-person']))
            return 'proposal.second-insured-person';
        else if (isset($proposal['steps']['proposal.first-insured-person']))
            return 'proposal.first-insured-person';
        else
            abort(404);
    }


    /** LF-100312 — os contactos da lead convertida (startFromLead), ou null. */
    private function leadPrefill(?array $proposal): ?array
    {
        $prefill = $proposal['lead_prefill'] ?? null;

        return is_array($prefill) && $prefill !== [] ? $prefill : null;
    }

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

    public function insuranceType(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.business-sector';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/InsuranceType', ['insurances' => InsuranceType::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function insuranceTypePost(Request $request)
    {
        $validated = $request->validate([
            'insurance' => 'required|integer|exists:insurance_types,id',
        ]);

        $proposal = session()->get('proposal');

        // Always store under the correct key regardless of current_route state
        // (browser back button can leave current_route pointing to a later step)
        $proposal['current_route'] = 'proposal.insurance-type';

        // Clear all steps after this one since the insurance type may have changed
        $stepsToKeep = ['proposal.business-sector'];
        $proposal['steps'] = array_intersect_key($proposal['steps'] ?? [], array_flip($stepsToKeep));
        $proposal['steps']['proposal.insurance-type'] = $validated;

        session()->put('proposal', $proposal);

        return redirect()->intended(route("proposal.policyholder-question"));
    }

    public function policyholderQuestion(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.insurance-type';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/PolicyholderQuestion', ['stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function policyholderQuestionPost(Request $request)
    {
        $validated = $request->validate([
            'is_first_insured' => 'required',
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        $nextRoute = $request->input('is_first_insured') ? 'proposal.first-insured-person' : 'proposal.policyholder';
        return redirect()->intended(route($nextRoute));
    }

    public function policyholder(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.policyholder-question';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/PersonForm', [
            'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal),
            'genders' => Gender::all(),
            'isPolicyHolder' => true,
            // LF-1773 — the WhatsApp question on the policyholder's step.
            'asksContactConsent' => \App\Models\ClientContactConsent::insuranceEnabled(),
            'stepData' => $this->getStepStoredData() ?? $this->leadPrefill($proposal),
            'previousRoute' => $proposal['previous_route'],
            'insuranceTypeId' => (int) $this->getInsuranceIDFromProposal(),
        ]);
    }

    public function policyholderPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);

        # Perform validations here
        return redirect()->intended(route('proposal.first-insured-person'));
    }

    public function firstInsuredPerson(): Response|RedirectResponse
    {
        $proposal = session()->get('proposal');

        // LF-1668: this page reads the answer to "o tomador é a 1.ª pessoa
        // segura?". Re-submitting the insurance type clears every later step,
        // so a browser back/forward (or a bookmark) can land here without it:
        // send the user back to the question instead of failing.
        if (! isset($proposal['steps']['proposal.policyholder-question']['is_first_insured'])) {
            return redirect()->route('proposal.policyholder-question');
        }

        $proposal['previous_route'] = $proposal['steps']['proposal.policyholder-question']['is_first_insured'] ? 'proposal.policyholder-question' : 'proposal.policyholder';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $policyHolderIsAnInsuredPerson = $proposal['steps']['proposal.policyholder-question']['is_first_insured'];

        return Inertia::render('Proposal/Insurances/PersonForm', [
            'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal),
            'genders' => Gender::all(),
            // A lead convertida é o tomador: só preenche a 1.ª pessoa segura
            // quando o tomador é essa pessoa.
            'stepData' => $this->getStepStoredData() ?? ($policyHolderIsAnInsuredPerson ? $this->leadPrefill($proposal) : null),
            'previousRoute' => $proposal['previous_route'],
            'currentInsuredPerson' => 1,
            'allowMoreInsuredPersons' => true,
            'policyHolderIsAnInsuredPerson' => $policyHolderIsAnInsuredPerson,
            // LF-1773 — asked here when the policyholder is this person.
            'asksContactConsent' => $policyHolderIsAnInsuredPerson && \App\Models\ClientContactConsent::insuranceEnabled(),
            'policyHolderIsCompany' => ($proposal['steps']['proposal.policyholder']['entity_type'] ?? null) === 'company',
            'familyRelationships' => FamilyRelationship::where('rv_code', '!=', 1)->orderBy('id')->get(),
            'insuranceTypeId' => (int) $this->getInsuranceIDFromProposal(),
        ]);
    }

    public function firstInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');

        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);



        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.second-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function secondInsuredPerson(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.first-insured-person';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $number_of_insured_people_allowed = InsuranceType::where('id', $this->getInsuranceIDFromProposal())->first()->numberOfInsuredPeopleAllowed();

        $can_add_more_people = $number_of_insured_people_allowed > 2;

        return Inertia::render('Proposal/Insurances/PersonForm', [
            'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal),
            'genders' => Gender::all(),
            'stepData' => $this->getStepStoredData(),
            'previousRoute' => $proposal['previous_route'],
            'currentInsuredPerson' => 2,
            'allowMoreInsuredPersons' => $can_add_more_people,
            'policyHolderIsCompany' => ($proposal['steps']['proposal.policyholder']['entity_type'] ?? null) === 'company',
            'familyRelationships' => FamilyRelationship::where('rv_code', '!=', 1)->orderBy('id')->get(),
            'insuranceTypeId' => (int) $this->getInsuranceIDFromProposal(),
        ]);
    }


    public function secondInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');

        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);

        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.third-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function thirdInsuredPerson(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.second-insured-person';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/PersonForm', [
            'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal),
            'genders' => Gender::all(),
            'stepData' => $this->getStepStoredData(),
            'previousRoute' => $proposal['previous_route'],
            'currentInsuredPerson' => 3,
            'allowMoreInsuredPersons' => true,
            'policyHolderIsCompany' => ($proposal['steps']['proposal.policyholder']['entity_type'] ?? null) === 'company',
            'familyRelationships' => FamilyRelationship::where('rv_code', '!=', 1)->orderBy('id')->get(),
            'insuranceTypeId' => (int) $this->getInsuranceIDFromProposal(),
        ]);
    }


    public function thirdInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);

        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.fourth-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function forthInsuredPerson(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.third-insured-person';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/PersonForm', [
            'ccFirst' => EmissionCitizenCard::props(Route::currentRouteName(), $proposal),
            'genders' => Gender::all(),
            'stepData' => $this->getStepStoredData(),
            'previousRoute' => $proposal['previous_route'],
            'currentInsuredPerson' => 4,
            'allowMoreInsuredPersons' => false,
            'policyHolderIsCompany' => ($proposal['steps']['proposal.policyholder']['entity_type'] ?? null) === 'company',
            'familyRelationships' => FamilyRelationship::where('rv_code', '!=', 1)->orderBy('id')->get(),
            'insuranceTypeId' => (int) $this->getInsuranceIDFromProposal(),
        ]);
    }

    public function forthInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        $proposal = EmissionCitizenCard::bindToStep($proposal, $proposal['current_route']);
        session()->put('proposal', $proposal);
        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function healthHospitalizationInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = $this->getPreviousRouteBasedOnInsuredPeople();
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages_plans' => InsurancePlan::where('insurance_type_id', $this->getInsuranceIDFromProposal())->get(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function healthHospitalizationInsuranceStep1Post(Request $request)
    {
        $validated = $request->validate([
            'iban' => 'required',
            'start_date' => 'required|date|after:today',
            'payment_splitting' => 'required|integer|exists:payment_splittings,id',
            'coverages_plan' => 'required|integer|exists:insurance_plans,id',
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        return redirect()->intended(route('proposal.health-hospitalization-insurance-step-2'));
    }

    public function healthHospitalizationInsuranceStep2()
    {
        $proposal = session()->get('proposal');
        $previousRoute = 'proposal.health-hospitalization-insurance-step-1';
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $coverage_plan_id = $proposal['steps'][$previousRoute]['coverages_plan'];
        $coverage_plan_name = InsurancePlan::where('id', $coverage_plan_id)->first()->name;
        $insurance_id = $this->getInsuranceIDFromProposal();

        $coverages = InsuranceCoverage::where('insurance_type_id', $insurance_id)->where('insurance_plan_id', $coverage_plan_id);
        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step2', ['coverage_plan' => $coverage_plan_name, 'coverages' => $coverages->get(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function healthHospitalizationInsuranceStep2Post(Request $request)
    {
        $validated = $request->validate([
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => 'integer|exists:insurance_coverages,id',
            'notes' => 'nullable'
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;

        // Convert POST route to GET route for back button
        $currentRoute = $proposal['current_route'];
        $previousRoute = str_replace('-post', '', $currentRoute);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        // Redirect to CC upload step
        return redirect()->intended(route('proposal.insurance-cc-upload'));
    }

    public function homeLifeInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = $this->getPreviousRouteBasedOnInsuredPeople();
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $coverages = InsuranceCoverage::where('insurance_type_id', $this->getInsuranceIDFromProposal())->get();

        return Inertia::render('Proposal/Insurances/HomeLifeInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages' => $coverages, 'insurance_types' => HomeLifeInsuranceType::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function homeLifeInsuranceStep1Post(Request $request)
    {
        $validated = $request->validate([
            "type" => 'required',
            "loan_deadline" => 'required',
            "payment_splitting" => 'required|exists:payment_splittings,id',
            "credit_amount" => 'required',
            "creditor_bank" => 'required',
            "credits_number" => 'nullable',
            "policies_number" => 'nullable',
            "iban" => 'required',
            'start_date' => 'required|date|after:today',
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => 'integer|exists:insurance_coverages,id',
            'notes' => 'nullable'

        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;

        // Convert POST route to GET route for back button
        $currentRoute = $proposal['current_route'];
        $previousRoute = str_replace('-post', '', $currentRoute);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        // Redirect to CC upload step
        return redirect()->intended(route('proposal.insurance-cc-upload'));
    }

    public function personalAccidentsInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = $this->getPreviousRouteBasedOnInsuredPeople();
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $insurance_id = $this->getInsuranceIDFromProposal();
        $coverages_plans = InsurancePlan::where('insurance_type_id', $insurance_id)->get();

        $coverages = InsuranceCoverage::where('insurance_type_id', $insurance_id)->get();

        $risks = InsuranceRisk::where('insurance_type_id', $insurance_id)->get();

        return Inertia::render('Proposal/Insurances/PersonalAccidentsInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'risks' => $risks, 'coverages_plans' => $coverages_plans, 'coverages' => $coverages, 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function personalAccidentsInsuranceStep1Post(Request $request)
    {

        $validated = $request->validate([
            'risk' => 'required',
            'payment_splitting' => 'required|exists:payment_splittings,id',
            'iban' => 'required',
            'start_date' => 'required|date|after:today',
            'coverages_plan' => 'required|integer|exists:insurance_plans,id',
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => ['integer', 'exists:insurance_coverages,id'],
            'notes' => 'nullable'
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;

        // Convert POST route to GET route for back button
        $currentRoute = $proposal['current_route'];
        $previousRoute = str_replace('-post', '', $currentRoute);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        // Redirect to CC upload step
        return redirect()->intended(route('proposal.insurance-cc-upload'));
    }

    public function fullLifeInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = $this->getPreviousRouteBasedOnInsuredPeople();
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $coverages = InsuranceCoverage::where('insurance_type_id', $this->getInsuranceIDFromProposal())->get();

        return Inertia::render('Proposal/Insurances/FullLifeInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages' => $coverages, 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function fullLifeInsuranceStep1Post(Request $request)
    {
        $validated = $request->validate([
            "insured_amount" => 'required',
            'payment_splitting' => 'required|exists:payment_splittings,id',
            'iban' => 'required',
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => ['integer', 'exists:insurance_coverages,id'],
            'start_date' => 'required|date|after:today',
            'notes' => 'nullable'

        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;

        // Convert POST route to GET route for back button
        $currentRoute = $proposal['current_route'];
        $previousRoute = str_replace('-post', '', $currentRoute);
        $proposal['previous_route'] = $previousRoute;
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        // Redirect to CC upload step
        return redirect()->intended(route('proposal.insurance-cc-upload'));
    }

    private function storeGenericInsuranceInformation($proposalDB, $steps)
    {
        $proposalDB->business_sector_id = $steps['proposal.business-sector']['business_sector'];
        // Use creator_id from session if set (for Coordinator creating on behalf), otherwise use current user
        $proposalDB->creator_id = session()->get('proposal.creator_id', Auth::user()->id);
        $proposalDB->proposal_status_id = ProposalStatus::where('business_sector_id', $proposalDB->business_sector_id)->where('slug', 'insurance-pending-validation')->first()->id;
        $proposalDB->save();
        $proposalDB->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $proposalDB->proposal_status_id,
            'user_id' => $proposalDB->creator_id,
            'description' => "Submetida para validação"
        ]));
        $proposalDB->save();

        $insuranceProposal = new InsuranceProposal();
        $insuranceProposal->insurance_type_id = $steps['proposal.insurance-type']['insurance'];
        $step = null;
        $insuranceProposal->policyholder_first_insured = $steps['proposal.policyholder-question']['is_first_insured'];

        switch ($insuranceProposal->insurance_type_id) {
            case 1:
                $step = $steps['proposal.health-hospitalization-insurance-step-1'];
                // Notes for Health & Hospitalization are submitted on step 2, not step 1
                if (isset($steps['proposal.health-hospitalization-insurance-step-2']['notes'])) {
                    $step['notes'] = $steps['proposal.health-hospitalization-insurance-step-2']['notes'];
                }
                break;
            case 2:
                $step = $steps['proposal.home-life-insurance-step-1'];
                break;
            case 3:
                $step = $steps['proposal.personal-accidents-insurance-step-1'];
                break;
            case 4:
                $step = $steps['proposal.full-life-insurance-step-1'];
                break;
            default:
                abort(404);
        }

        if (isset($step['notes'])) {
            $insuranceProposal->notes = $step['notes'];
        }
        $insuranceProposal->iban = $step['iban'];
        $insuranceProposal->payment_splitting_id = $step['payment_splitting'];
        $insuranceProposal->start_date = $step['start_date'];
        $proposalDB->proposalDetails()->save($insuranceProposal);
        $proposalDB->save();
    }

    private function storeInformationBasedOnInsurance($proposalDB, $steps)
    {
        $insuranceProposal = $proposalDB->proposalDetails;
        $insurance = $insuranceProposal->insurance_type_id;
        switch ($insurance) {
            case 1:
                $step1 = $steps['proposal.health-hospitalization-insurance-step-1'];
                $step2 = $steps['proposal.health-hospitalization-insurance-step-2'];

                $specificProposal = new HealthHolpitalizationProposal([
                    'insurance_plan_id' => $step1['coverages_plan']
                ]);
                $insuranceProposal->insuranceDetails()->save($specificProposal);
                $insuranceProposal->insuranceCoverages()->attach($step2['selected_coverages']);
                break;
            case 2:
                $step = $steps['proposal.home-life-insurance-step-1'];
                $specificProposal = new HomeLifeProposal([
                    'loan_deadline' => $step['loan_deadline'],
                    'credit_amount' => $step['credit_amount'],
                    'creditor_bank' => $step['creditor_bank'],
                    'credits_number' => $step['credits_number'],
                    'policies_number' => $step['policies_number'],
                    'type_id' => $step['type']
                ]);
                $insuranceProposal->insuranceDetails()->save($specificProposal);
                $insuranceProposal->insuranceCoverages()->attach($step['selected_coverages']);
                break;
            case 3:
                $step = $steps['proposal.personal-accidents-insurance-step-1'];
                $specificProposal = new PersonalAccidentsProposal([
                    'insurance_risk_id' => $step['risk'],
                    'insurance_plan_id' => $step['coverages_plan'],
                ]);
                $insuranceProposal->insuranceDetails()->save($specificProposal);
                $insuranceProposal->insuranceCoverages()->attach($step['selected_coverages']);
                break;
            case 4:
                $step = $steps['proposal.full-life-insurance-step-1'];
                $specificProposal = new FullLifeProposal([
                    'insured_amount' => $step['insured_amount'],
                ]);
                $insuranceProposal->insuranceDetails()->save($specificProposal);
                $insuranceProposal->insuranceCoverages()->attach($step['selected_coverages']);
                break;
                break;
            default:
                abort(404);
        }

        $proposalDB->save();
    }


    /** LF-1773 — the insured people the last store created, by wizard step (for the CC reads). */
    private array $storedInsuredPeopleByStep = [];

    private function storeProposalInformationOnDatabase()
    {
        $proposal = session()->get('proposal');
        $steps = $proposal['steps'];
        if (!isset($steps)) {
            abort(404);
        }
        try {
            DB::beginTransaction();

            $proposalDB = new Proposal();
            $this->storeGenericInsuranceInformation($proposalDB, $steps);

            $insuranceProposal = $proposalDB->proposalDetails;

            $isPolicyholderFirstInsured = $steps['proposal.policyholder-question']['is_first_insured'];

            if (!$isPolicyholderFirstInsured) {
                $data = $steps['proposal.policyholder'];
                $policyholder = $this->createPolicyholderObject($data);
                $insuranceProposal->policyHolder()->save($policyholder);
                $this->recordContactConsent($policyholder, $data);
            }

            // The identity documents are linked to these rows by the step they
            // came from, never by their position in insuredPeople (LF-100218).
            $insuredPeopleByStep = [];
            foreach ($steps as $key => $step) {
                if (strpos($key, 'insured-person') !== false) {
                    $data = $steps[$key];
                    if ($key === 'proposal.first-insured-person' && $isPolicyholderFirstInsured) {
                        $policyholder = $this->createPolicyholderObject($data);
                        $insuranceProposal->policyHolder()->save($policyholder);
                        $this->recordContactConsent($policyholder, $data);
                        $data['family_relationship_id'] = 1;
                    }
                    $person = $this->createInsuredPersonObject($data);
                    $insuranceProposal->insuredPeople()->save($person);
                    $insuredPeopleByStep[$key] = $person;
                    $this->storedInsuredPeopleByStep[$key] = $person;
                }
            }


            $insuranceProposal->save();

            $this->storeInformationBasedOnInsurance($proposalDB, $steps);

            // Process CC documents from session
            $this->processCCDocumentsFromSession($proposalDB, $proposal, $insuredPeopleByStep);

            // LF-249 — anexar o "Documento Importante" da emissão ao processo.
            CCDocumentController::persistImportantDocumentFromSession($proposalDB, $proposal);

            // Commit the transaction
            DB::commit();

            // Return the proposal so we can use its ID (before email notification)
            $freshProposal = $proposalDB->fresh();

            // Send email notification asynchronously (best effort - never block the flow)
            try {
                // Safely access insurance type name
                $insuranceTypeName = 'N/A';
                if ($freshProposal->proposalDetails) {
                    // Reload the relationship to ensure it's fresh from database
                    $freshProposal->proposalDetails->load('insuranceType');
                    $insuranceTypeName = $freshProposal->proposalDetails->insuranceType?->name ?? 'N/A';
                }

                // Unload all relationships from the model before passing to notification
                // This prevents serialization issues with dynamic relationships that can return null
                $freshProposal->unsetRelations();

                // Dispatch email notification in background (best effort)
                \App\Services\EmailNotificationService::send(
                    'new_insurance_proposal',
                    [
                        'proposal_id' => $freshProposal->id,
                        'proposal_number' => $freshProposal->number,
                        'insurance_type' => $insuranceTypeName,
                    ],
                    $freshProposal,
                    null,
                    Auth::id()
                );
            } catch (\Exception $e) {
                // Log but don't throw - email notifications are best effort
                \Illuminate\Support\Facades\Log::warning('Failed to send new insurance proposal notification (non-blocking): ' . $e->getMessage());
            }

            return $freshProposal;
        } catch (\Exception $e) {
            // Rollback the transaction on failure
            DB::rollBack();

            // Handle the exception (e.g., log the error, rethrow, etc.)
            throw $e;
        }
    }

    /**
     * Show CC upload page for insurance proposals
     */
    public function insuranceCCUpload(): Response
    {
        $proposal = session()->get('proposal');

        // If session is cleared but we have flash data indicating successful submission,
        // allow access to show the success popup
        if (!$proposal || !isset($proposal['steps'])) {
            // Check if this is a redirect after successful submission
            if (session()->has('proposal_submitted') || session()->has('success')) {
                // Return empty page with flash data - frontend will show popup
                return Inertia::render('Proposal/Insurances/CCUpload', [
                    'auth' => Auth::user(),
                    'previousRoute' => null,
                    'titulars' => [],
                    'proposal_submitted' => session()->get('proposal_submitted', false),
                    'ccUploadMandatory' => \App\Models\GeneralSetting::isCCUploadMandatory(),
                ]);
            }
            abort(404);
        }

        // Only recompute previous_route on the first visit. On revisits
        // (e.g., after a failed submit redirects back here) current_route
        // already equals this page, so keep the previous_route we stored
        // the first time — otherwise the back button would point to itself.
        $thisRoute = Route::currentRouteName();
        $currentRoute = $proposal['current_route'] ?? null;
        if ($currentRoute !== $thisRoute) {
            $proposal['previous_route'] = $currentRoute ? str_replace('-post', '', $currentRoute) : null;
            $proposal['current_route'] = $thisRoute;
            session()->put('proposal', $proposal);
        }

        // LF-100554 — the people may have changed since the files went up
        // (e.g. «o tomador é a primeira pessoa segura» flipped): each file
        // follows its person, or is discarded and the page says whose.
        [$proposal, $discardedIdentityDocuments] = CCDocumentController::reconcileInsuranceSessionDocuments($proposal);
        session()->put('proposal', $proposal);

        // Extract titulars information for display
        $steps = $proposal['steps'] ?? [];
        $titulars = $this->insuranceIdentityTitulars($steps);

        // Re-attach files already uploaded in this session so the user keeps
        // seeing them after navigating Anterior → Seguinte or after a failed
        // submit. Files live in $proposal['cc_documents'] keyed by
        // "{type}_{index}_{document_type}_{side}".
        // LF-100376: só o que a emissão vai contar (o ficheiro ainda existe) —
        // a página não pode mostrar como carregado um CC que a limpeza já apagou.
        $proposal = \App\Support\WizardTempUpload::withoutMissingFiles($proposal);
        $sessionDocs = $proposal['cc_documents'] ?? [];
        foreach ($titulars as &$titular) {
            $base = "{$titular['type']}_{$titular['index']}_{$titular['identity_document_type']}";
            $front = $sessionDocs["{$base}_front"] ?? null;
            $back = $sessionDocs["{$base}_back"] ?? null;
            $single = $sessionDocs["{$base}_single"] ?? null;
            $titular['existingFront'] = $front
                ? ['name' => $front['original_name'] ?? null, 'size' => $front['size'] ?? null]
                : ($single ? ['name' => $single['original_name'] ?? null, 'size' => $single['size'] ?? null] : null);
            $titular['existingBack'] = $back
                ? ['name' => $back['original_name'] ?? null, 'size' => $back['size'] ?? null]
                : null;
            // LF-100554 — the upload posts this back; a page left open while
            // another tab changes the people is refused instead of misfiling.
            $titularStep = CCDocumentController::insuranceTitularStep($titular['type'], $titular['index'], $steps);
            $titular['token'] = $titularStep !== null
                ? CCDocumentController::insuranceTitularToken($titularStep, $steps[$titularStep])
                : null;
        }
        unset($titular);

        // LF-249 — o "Documento Importante" já carregado nesta sessão (single slot),
        // só se foi esta sessão a carregá-lo (LF-100554).
        [$proposal, $discardedImportantDocument] = CCDocumentController::reconcileImportantDocument($proposal);
        session()->put('proposal', $proposal);
        $importantDocument = isset($proposal['important_document'])
            ? ['name' => $proposal['important_document']['original_name'] ?? 'Documento', 'size' => $proposal['important_document']['size'] ?? null]
            : null;

        return Inertia::render('Proposal/Insurances/CCUpload', [
            'previousRoute' => $proposal['previous_route'],
            'titulars' => $titulars,
            'ccUploadMandatory' => \App\Models\GeneralSetting::isCCUploadMandatory(),
            'importantDocument' => $importantDocument,
            'discardedIdentityDocuments' => $discardedIdentityDocuments,
            'discardedImportantDocument' => $discardedImportantDocument,
            // LF-1113 fase 1b — o bloco «Consentimento RGPD» (null com a flag desligada).
            // In training mode nothing is sent (handleMockProposalSubmission): the block says so.
            'rgpdConsent' => InsuranceRgpdConsent::enabled() ? [
                'people' => self::rgpdPeopleFromSteps($steps),
                'mock' => MockModeService::isMockModeEnabled(),
                // LF-1773 — the holder's request also asks how they prefer to be contacted.
                'contact' => \App\Models\ClientContactConsent::insuranceEnabled(),
            ] : null,
            // LF-1773 — a holder without an RGPD request of their own (company,
            // or the RGPD flag off) gets the contact-preferences email on
            // submit; the page says so. Never in training mode (nothing is sent).
            'contactPreferencesNotice' => \App\Models\ClientContactConsent::insuranceEnabled()
                && ! MockModeService::isMockModeEnabled()
                && (! InsuranceRgpdConsent::enabled() || self::holderIsCompany($steps)),
        ]);
    }

    /** LF-1773 — the wizard's holder is a company (it has no RGPD request of its own). */
    private static function holderIsCompany(array $steps): bool
    {
        return ! ($steps['proposal.policyholder-question']['is_first_insured'] ?? false)
            && ($steps['proposal.policyholder']['entity_type'] ?? null) === 'company';
    }

    /**
     * LF-1113 fase 1b — as pessoas DISTINTAS que recebem o pedido de
     * consentimento ao submeter, na ordem em que a emissão as grava (e em que
     * InsuranceRgpdConsent::peopleFor() as devolve): o tomador (que, sendo a
     * 1.ª pessoa segura, aparece uma vez), depois as pessoas seguras; um tomador
     * empresa não tem consentimento pessoal.
     *
     * @return list<array{index: int, name: ?string, role: string, email: ?string, email_valid: bool}>
     */
    public static function rgpdPeopleFromSteps(array $steps): array
    {
        $people = [];
        $push = function (array $step, string $role) use (&$people) {
            $email = trim((string) ($step['email'] ?? ''));
            $people[] = [
                'index' => count($people),
                'name' => $step['name'] ?? null,
                'role' => $role,
                'email' => $email !== '' ? $email : null,
                'email_valid' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            ];
        };

        $isFirstInsured = (bool) ($steps['proposal.policyholder-question']['is_first_insured'] ?? false);
        $insuredKeys = array_values(array_filter(array_keys($steps), fn ($key) => strpos($key, 'insured-person') !== false));

        if ($isFirstInsured) {
            if (isset($steps['proposal.first-insured-person'])) {
                $push($steps['proposal.first-insured-person'], 'Tomador e 1.ª pessoa segura');
            }
            $insuredKeys = array_values(array_filter($insuredKeys, fn ($key) => $key !== 'proposal.first-insured-person'));
            $offset = 2;
        } else {
            if (isset($steps['proposal.policyholder']) && ($steps['proposal.policyholder']['entity_type'] ?? null) !== 'company') {
                $push($steps['proposal.policyholder'], 'Tomador');
            }
            $offset = 1;
        }

        foreach ($insuredKeys as $position => $key) {
            $push($steps[$key], ($position + $offset).'.ª pessoa segura');
        }

        return $people;
    }

    /**
     * Depois de a proposta estar gravada: um pedido por pessoa (as linhas só
     * existem a partir daqui; o assistente vive na sessão). Sai SEMPRE a todas
     * (LF-1773, 19/11: o consultor já não desliga ninguém; um «skip» no pedido
     * é ignorado). Nunca bloqueia a submissão: o que falhar fica no histórico
     * de emails e no cartão da proposta («Reenviar pedido»).
     */
    /**
     * LF-101093 (UX review): returns the warning for the submit toast when a
     * request did not go out (failed, or its type switched off), else null —
     * the submit must not read only «sucesso». Roles, never names.
     */
    private function dispatchRgpdConsents(Proposal $proposal): ?string
    {
        $notSent = [];
        try {
            $proposal->unsetRelations();
            $sent = 0;
            foreach (InsuranceRgpdConsent::peopleFor($proposal) as $person) {
                $consent = InsuranceRgpdConsent::dispatchForPerson($proposal, $person, Auth::id());
                if ($consent->sent_at !== null) {
                    $sent++;
                } elseif (in_array($consent->state(), ['send_failed', 'type_off'], true)) {
                    $notSent[] = $person['role'];
                }
            }
            if ($sent > 0) {
                InsuranceRgpdConsent::logHistory($proposal, Auth::id(), 'Pedidos de consentimento RGPD enviados ('.$sent.')');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pedidos de consentimento RGPD do seguro não enviados (não bloqueia): '.$e->getMessage());
            // LF-101093: never blocks the submit, but the error tracker hears of it.
            report($e);
        }

        return match (count($notSent)) {
            0 => null,
            1 => 'O pedido de consentimento RGPD NÃO foi enviado ('.$notSent[0].'). Abra a proposta para ver o motivo e reenviar.',
            default => 'Os pedidos de consentimento RGPD NÃO foram enviados ('.implode(', ', $notSent).'). Abra a proposta para ver o motivo e reenviar.',
        };
    }

    /**
     * LF-1773 (addendum 19/11) — the wizard's CC readings (LF-1556) go onto
     * the consent row of the person they were made for: when, and which
     * consultant declared the authorisation. Holder = 1st insured: one row,
     * the earliest read. Never blocks the submit.
     */
    private function recordEmissionCcReads(Proposal $proposal, array $session): void
    {
        try {
            $holder = InsuranceProposal::where('proposal_id', $proposal->id)->first()?->policyHolder;
            // A separate holder's step the consultant left behind (he went back
            // and answered that the holder is the 1st insured person) is not
            // this holder: its read is never written onto them.
            $holderIsFirstInsured = (bool) ($session['steps']['proposal.policyholder-question']['is_first_insured'] ?? false);
            foreach (\App\Support\EmissionCitizenCard::boundReads($session) as $step => $read) {
                if ($step === 'proposal.policyholder' && $holderIsFirstInsured) {
                    continue;
                }
                $person = $step === 'proposal.policyholder'
                    ? ($holder ? [InsuranceRgpdConsent::PERSON_POLICYHOLDER, (int) $holder->id] : null)
                    : (isset($this->storedInsuredPeopleByStep[$step])
                        ? InsuranceRgpdConsent::canonicalPerson($proposal, InsuranceRgpdConsent::PERSON_INSURED, (int) $this->storedInsuredPeopleByStep[$step]->id)
                        : null);
                $consent = $person ? InsuranceRgpdConsent::activeFor($proposal, $person[0], $person[1]) : null;
                if ($consent === null) {
                    continue;
                }
                $at = \Carbon\Carbon::parse($read['at']);
                if ($consent->emission_cc_read_at === null || $at->lt($consent->emission_cc_read_at)) {
                    $consent->forceFill(['emission_cc_read_at' => $at, 'emission_cc_read_by' => $read['by']])->save();
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Seguro: leituras do CC da emissão não registadas (não bloqueia): '.$e::class);
        }
    }

    /**
     * LF-1773 (19/11) — a holder without an RGPD request of their own (a
     * company, or any holder while the RGPD flag is off) still gets the one
     * message on submit, with the contact-preferences page as its link. A
     * singular holder with the RGPD flag on gets it from dispatchForPerson.
     */
    private function dispatchContactPreferencesRequest(Proposal $proposal): void
    {
        if (! \App\Models\ClientContactConsent::insuranceEnabled()) {
            return;
        }
        try {
            $holder = InsuranceProposal::where('proposal_id', $proposal->id)->first()?->policyHolder;
            if ($holder === null) {
                return;
            }
            if (InsuranceRgpdConsent::enabled() && $holder->entity_type !== 'company') {
                return;
            }
            \App\Services\Insurance\ProposalReceivedMessage::sendContactOnly($proposal, $holder);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Seguro: o pedido de preferências de contacto não saiu (não bloqueia): '.$e->getMessage());
        }
    }

    /**
     * Submit insurance proposal after CC upload
     */
    public function insuranceSubmit(Request $request)
    {
        try {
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
                return $this->handleMockProposalSubmission($request, $proposal);
            }

            // Fail-safe: Ensure we're NOT in mock mode before database operations
            MockModeService::ensureNotMockMode();

            // LF-100554 — never file a document on a person it was not
            // uploaded for. The upload page already reconciled; anything
            // discarded here means the people changed after it was shown.
            [$proposal, $discarded] = CCDocumentController::reconcileInsuranceSessionDocuments($proposal);
            session()->put('proposal', $proposal);
            if (!empty($discarded)) {
                $message = CCDocumentController::discardedIdentityDocumentsMessage($discarded);
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'general' => $message,
                        'cc_documents' => $message,
                    ]);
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

            // Validate CC document uploads when mandatory
            if (\App\Models\GeneralSetting::isCCUploadMandatory()) {
                $missingDocs = $this->findMissingInsuranceCCDocuments($proposal);

                if (!empty($missingDocs)) {
                    $message = 'Documentos de identificação em falta: ' . implode(', ', $missingDocs) . '.';
                    if ($request->header('X-Inertia')) {
                        return redirect()->back()->withErrors([
                            'general' => $message,
                            'cc_documents' => $message,
                        ]);
                    }
                    return response()->json(['error' => $message], 422);
                }
            }

            $proposalDB = $this->storeProposalInformationOnDatabase();

            // LF-1113 fase 1b — com a flag desligada nada disto corre (0 linhas, 0 emails).
            $rgpdWarning = null;
            if (InsuranceRgpdConsent::enabled()) {
                $rgpdWarning = $this->dispatchRgpdConsents($proposalDB);
                $this->recordEmissionCcReads($proposalDB, $proposal);
            }
            // LF-1773 — the holder without an RGPD request (off with its flag).
            $this->dispatchContactPreferencesRequest($proposalDB);

            $this->linkLeadToEmittedProposal($proposal, $proposalDB);

            // LF-324 — the draft this session continued is now a proposal.
            \App\Models\ProposalDraft::forgetSessionDraft(Auth::id(), session()->get('proposal', []));

            // Clear session after successful submission
            session()->forget('proposal');

            if ($request->header('X-Inertia')) {
                // Store flash data in session
                session()->flash('proposal_submitted', true);
                session()->flash('proposal_id', $proposalDB->id);
                session()->flash('success', 'Proposta de seguro emitida com sucesso!');
                // LF-101093: the global toast puts the warning first, «sucesso» below it (lib/flashToast.js).
                if ($rgpdWarning !== null) {
                    session()->flash('warning', $rgpdWarning);
                }

                return $this->afterIssueRedirect();
            }

            // For non-Inertia requests, redirect normally
            return redirect()->route('proposal.business-sector')->with('success', 'Proposta de seguro emitida com sucesso!')
                ->with($rgpdWarning !== null ? ['warning' => $rgpdWarning] : []);
        } catch (\Exception $e) {
            \Log::error('Insurance proposal submission error: ' . $e->getMessage());

            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'general' => 'Erro ao submeter proposta: ' . $e->getMessage()
                ]);
            }

            throw $e;
        }
    }

    /**
     * LF-1756 — where a sent insurance proposal lands. Not back(): that is
     * «carregar-cc», whose wizard session was just cleared, so the `proposal`
     * middleware answered «A sessão da proposta expirou» and LF-1622's global
     * toast showed it instead of the success. Same rule the page used to
     * apply on its own (LF-1503): «Rever Propostas» when the role may open
     * it, else the home page — never a 404 after issuing.
     */
    private function afterIssueRedirect(): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route(\App\Support\ReviewProposalsAccess::allows(Auth::user()) ? 'proposal.review' : 'homepage');
    }

    /**
     * Handle mock proposal submission (session-based, no database)
     */
    private function handleMockProposalSubmission(Request $request, array $proposal)
    {
        $steps = $proposal['steps'];

        // Build mock proposal structure
        $insuranceTypeId = $steps['proposal.insurance-type']['insurance'] ?? null;
        $mockProposal = [
            'business_sector_id' => 1, // Insurance
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->first()?->id ?? 1,
            'creator_id' => Auth::id(),
            'insurance_type_id' => $insuranceTypeId,
            'steps' => $steps,
            'proposal_details' => array_merge($this->buildMockProposalDetails($steps), [
                'insurance_type_id' => $insuranceTypeId,
            ]),
        ];

        // Store in session
        $mockId = MockModeService::storeMockProposal($mockProposal);

        // Clear session proposal data
        session()->forget('proposal');

        if ($request->header('X-Inertia')) {
            session()->flash('proposal_submitted', true);
            session()->flash('proposal_id', $mockId);
            session()->flash('success', 'Proposta de seguro (Modo de Treino) emitida com sucesso!');
            session()->flash('is_mock', true);

            return $this->afterIssueRedirect();
        }

        // For non-Inertia requests, redirect normally
        return redirect()->route('proposal.business-sector')->with('success', 'Proposta de seguro (Modo de Treino) emitida com sucesso!');
    }

    /**
     * Build mock proposal details structure
     */
    private function buildMockProposalDetails(array $steps): array
    {
        $isPolicyholderFirstInsured = $steps['proposal.policyholder-question']['is_first_insured'] ?? false;

        $details = [
            'insurance_type_id' => $steps['proposal.insurance-type']['insurance'] ?? null,
            'policyholder_first_insured' => $isPolicyholderFirstInsured,
        ];

        // Add policyholder data if exists
        if (isset($steps['proposal.policyholder'])) {
            $details['policyholder'] = $steps['proposal.policyholder'];
        } elseif ($isPolicyholderFirstInsured && isset($steps['proposal.first-insured-person'])) {
            // When policyholder is first insured, use first insured person as policyholder
            $details['policyholder'] = $steps['proposal.first-insured-person'];
        }

        // Add insured people
        $details['insured_people'] = [];
        foreach ($steps as $key => $step) {
            if (strpos($key, 'insured-person') !== false) {
                $details['insured_people'][] = $step;
            }
        }

        // Add insurance-specific data
        $insuranceTypeId = $steps['proposal.insurance-type']['insurance'] ?? null;
        if ($insuranceTypeId) {
            switch ($insuranceTypeId) {
                case 1: // Health (step 1: iban, payment_splitting, start_date, coverages_plan; step 2: selected_coverages, notes)
                    $healthStep1 = $steps['proposal.health-hospitalization-insurance-step-1'] ?? [];
                    $healthStep2 = $steps['proposal.health-hospitalization-insurance-step-2'] ?? [];
                    if (!empty($healthStep1) || !empty($healthStep2)) {
                        $details['health_data'] = array_merge($healthStep1, $healthStep2);
                    }
                    break;
                case 2: // Home Life
                    if (isset($steps['proposal.home-life-insurance-step-1'])) {
                        $details['home_life_data'] = $steps['proposal.home-life-insurance-step-1'];
                    }
                    break;
                case 3: // Personal Accidents
                    if (isset($steps['proposal.personal-accidents-insurance-step-1'])) {
                        $details['personal_accidents_data'] = $steps['proposal.personal-accidents-insurance-step-1'];
                    }
                    break;
                case 4: // Full Life
                    if (isset($steps['proposal.full-life-insurance-step-1'])) {
                        $details['full_life_data'] = $steps['proposal.full-life-insurance-step-1'];
                    }
                    break;
            }
        }

        return $details;
    }

    /**
     * Who hands in an identity document, numbered the way the CC upload page
     * shows them. That number is the contract (LF-100218): the page posts it
     * back as titular_index, CCDocumentController keys the session file
     * "{type}_{index}_{document}_{side}", findMissingInsuranceCCDocuments
     * checks it, and processCCDocumentsFromSession resolves it to the person
     * saved from 'step'. When the policyholder is the first insured person it
     * takes index 0 as 'policyholder' and the other insured people start at 1.
     */
    private function insuranceIdentityTitulars(array $steps): array
    {
        $isPolicyholderFirstInsured = (bool) ($steps['proposal.policyholder-question']['is_first_insured'] ?? false);
        $policyholderIsCompany = ($steps['proposal.policyholder']['entity_type'] ?? null) === 'company';

        $titulars = [];

        if ($isPolicyholderFirstInsured) {
            // Policyholder is the first insured person — always singular.
            if (isset($steps['proposal.first-insured-person'])) {
                $titulars[] = [
                    'name' => $steps['proposal.first-insured-person']['name'] ?? 'Tomador',
                    'type' => 'policyholder',
                    'index' => 0,
                    'identity_document_type' => $steps['proposal.first-insured-person']['identity_document_type'] ?? 'cc',
                    'step' => 'proposal.first-insured-person',
                ];
            }

            // Add other insured people (skip first-insured-person as it's already added as policyholder)
            $insuredPersonIndex = 1;
            foreach ($steps as $key => $step) {
                if (strpos($key, 'insured-person') !== false && $key !== 'proposal.first-insured-person') {
                    $titulars[] = [
                        'name' => $step['name'] ?? 'Pessoa Segura',
                        'type' => 'insured_person',
                        'index' => $insuredPersonIndex,
                        'identity_document_type' => $step['identity_document_type'] ?? 'cc',
                        'step' => $key,
                    ];
                    $insuredPersonIndex++;
                }
            }
        } else {
            // Policyholder is separate from insured people. Skip the policyholder
            // titular when it's a company — no identity document is required.
            if (isset($steps['proposal.policyholder']) && !$policyholderIsCompany) {
                $titulars[] = [
                    'name' => $steps['proposal.policyholder']['name'] ?? 'Tomador',
                    'type' => 'policyholder',
                    'index' => 0,
                    'identity_document_type' => $steps['proposal.policyholder']['identity_document_type'] ?? 'cc',
                    'step' => 'proposal.policyholder',
                ];
            }

            // Add all insured people
            $insuredPersonIndex = 0;
            foreach ($steps as $key => $step) {
                if (strpos($key, 'insured-person') !== false) {
                    $titulars[] = [
                        'name' => $step['name'] ?? 'Pessoa Segura',
                        'type' => 'insured_person',
                        'index' => $insuredPersonIndex,
                        'identity_document_type' => $step['identity_document_type'] ?? 'cc',
                        'step' => $key,
                    ];
                    $insuredPersonIndex++;
                }
            }
        }

        return $titulars;
    }

    private function findMissingInsuranceCCDocuments(array $proposal): array
    {
        // LF-100376: conta o ficheiro, não só a chave (ver WizardTempUpload).
        $ccDocuments = \App\Support\WizardTempUpload::usableCcDocuments($proposal['cc_documents'] ?? []);
        $titulars = $this->insuranceIdentityTitulars($proposal['steps'] ?? []);

        $missingDocs = [];

        foreach ($titulars as $titular) {
            $docTypeStr = $titular['identity_document_type'];
            try {
                $docType = IdentityDocumentTypeEnum::from($docTypeStr);
            } catch (\ValueError $e) {
                $docType = IdentityDocumentTypeEnum::CC;
                $docTypeStr = 'cc';
            }

            $titularType = $titular['type'];
            $titularIndex = $titular['index'];
            $titularName = $titular['name'];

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

        return $missingDocs;
    }

    /**
     * Process identity documents from session and store them properly
     */
    private function processCCDocumentsFromSession(Proposal $proposalDB, array $proposalSession, array $insuredPeopleByStep = [])
    {
        // Skip file processing for Trainee users in mock mode - files are not stored
        if (MockModeService::isMockModeEnabled()) {
            return;
        }

        if (!isset($proposalSession['cc_documents']) || empty($proposalSession['cc_documents'])) {
            return;
        }


        $insuranceProposal = $proposalDB->proposalDetails;

        // titular_index of an insured person → the row saved from its step,
        // numbered by the same helper the CC upload page used.
        $insuredPersonByIndex = [];
        foreach ($this->insuranceIdentityTitulars($proposalSession['steps'] ?? []) as $entry) {
            if ($entry['type'] === 'insured_person' && isset($insuredPeopleByStep[$entry['step']])) {
                $insuredPersonByIndex[$entry['index']] = $insuredPeopleByStep[$entry['step']];
            }
        }

        foreach ($proposalSession['cc_documents'] as $key => $ccData) {
            try {
                // Use data from ccData array instead of parsing the key
                // This avoids issues when titular_type contains underscores (e.g., "insured_person")
                $titularType = $ccData['titular_type'] ?? null;
                $titularIndex = isset($ccData['titular_index']) ? (int)$ccData['titular_index'] : null;
                $documentType = $ccData['document_type'] ?? 'cc';
                $side = $ccData['side'] ?? 'front';


                // Fallback: If data is missing from ccData, try to parse the key (backward compatibility)
                if ($titularType === null || $titularIndex === null) {
                    $parts = explode('_', $key);
                    if (count($parts) >= 2) {
                        $titularType = $parts[0];
                        $titularIndex = (int)$parts[1];
                        if (count($parts) >= 4) {
                            $documentType = $parts[2];
                            $side = $parts[3];
                        } else {
                            $documentType = $ccData['document_type'] ?? 'cc';
                            $side = $parts[2] ?? $ccData['side'] ?? 'front';
                        }
                    }
                }

                $titular = null;

                // Get titular based on type
                if ($titularType === 'policyholder') {
                    $titular = $insuranceProposal->policyHolder;
                } elseif ($titularType === 'insured_person') {
                    $titular = $insuredPersonByIndex[$titularIndex] ?? null;
                }

                if (!$titular) {
                    continue; // Skip if titular not found
                }

                // Get file from temp storage
                // LF-100554 — temp_path is client-controllable (restoreDraft):
                // only a file in this session's own temp folder is copied.
                $tempPath = CCDocumentController::ownedTempPath($ccData['temp_path'] ?? null, CCDocumentController::CC_TEMP_DIR, 'insurance-submit');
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
                $document = DocumentStorageService::storeIdentityDocument(
                    $uploadedFile,
                    $proposalDB,
                    $titular,
                    $titularType,
                    $documentType,
                    $side
                );


                // Delete temp file
                CCDocumentController::deleteOwnedTemp($tempPath, 'insurance-submit');

            } catch (\Exception $e) {
                // Log error but don't fail the entire proposal creation
                \Illuminate\Support\Facades\Log::error("Failed to process CC document from session for proposal {$proposalDB->id}: " . $e->getMessage());
            }
        }
    }
}
