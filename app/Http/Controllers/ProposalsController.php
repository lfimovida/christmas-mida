<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\Gender;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\PaymentSplitting;
use App\Models\Policyholder;
use App\Models\HomeLifeInsuranceType;
use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceRisk;
use App\Models\Proposal;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use App\Http\Requests\PersonRequest;
use App\Models\FullLifeProposal;
use App\Models\HealthHolpitalizationProposal;
use App\Models\HomeLifeProposal;
use App\Models\PersonalAccidentsProposal;
use App\Models\ProposalStatusHistory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;


class ProposalsController extends Controller
{
    private function getInsuranceIDFromProposal()
    {
        $proposal = session()->get('proposal');
        return $proposal['steps']['proposal.insurance-type']['insurance'];
    }

    private function fillFieldsForPerson($person, $data)
    {
        $person->name = $data['name'];
        $person->taxpayer_number = $data['taxpayer_number'];
        $person->citizen_card = $data['citizen_card'];
        $person->citizen_card_expiration = $data['citizen_card_expiration'];
        $person->birth_date = $data['birth_date'];
        $person->citizenship = $data['citizenship'];
        $person->gender_id = $data['gender'];
        $person->email = $data['email'];
        $person->phone_number = $data['phone_number'];
        $person->address = $data['address'];
        $person->zip_code = $data['zip_code'];
        $person->marital_status = $data['marital_status'];
        $person->profession = $data['profession'];
        $person->weight = $data['weight'];
        $person->height = $data['height'];
        $person->health_issues = $data['health_issues'];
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
                // Check if the user chooses to stop adding more people
                // Remove all steps for future people (second-insured-person, third-insured-person, etc.)
                $proposal['steps'] = array_filter($steps, function ($key) use ($currentRoute) {
                    return strpos($key, 'insured-person') === false || $key === $currentRoute;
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

    public function fundingInformation(): Response
    {
        return Inertia::render('Proposal/Funding/Information');
    }

    public function firstHolder(): Response
    {
        return Inertia::render('Proposal/Funding/FirstHolder');
    }

    public function firstHolderPost(Request $request)
    {
        $validated = $request->validate([
            'add_next_holder' => ['required'],
        ]);

        if ($request->input('add_next_holder')) {
            return redirect()->intended(route('proposal.second-holder'));
        }


        return Inertia::render('Proposal/Funding/FirstHolder');
    }

    public function secondHolder(): Response
    {
        return Inertia::render('Proposal/Funding/FirstHolder');
    }

    public function goBack(Request $request)
    {
        // Determine where to redirect
        $proposal = $request->session()->get('proposal');
        $previousRoute = isset($proposal['previous_route']) ? $proposal['previous_route'] : 'proposal.business-sector';
        return redirect(route($previousRoute));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function businessSector(): Response
    {
        if (session()->get('proposal'))
            session()->forget('proposal');

        $proposal = session()->get('proposal', [
            'steps' => [],
            'current_route' => Route::currentRouteName(),
            'previous_route' => null
        ]);

        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/BusinessSector', ['sectors' => BusinessSector::all()]);
    }

    public function ReviewProposal(): Response
    {
        if (session()->get('proposal'))
            session()->forget('proposal');

        return Inertia::render('Proposal/ReviewProposal', ['sectors' => BusinessSector::all()]);
    }

    public function DetailProposal(Request $request): Response
    {

        if (session()->get('proposal'))
            session()->forget('proposal');

        $proposal_id = $request->get('id');

        return Inertia::render('Proposal/DetailProposal', ['proposal_id' => $proposal_id]);
    }

    public function businessSectorPost(Request $request)
    {
        $validated = $request->validate([
            'business_sector' => 'required|integer|exists:business_sectors,id',
        ]);

        $business_sector_id = $request->input('business_sector');

        $proposal = session()->get('proposal');
        $proposal['steps']["proposal.business-sector"] = $validated;

        $nextRoute = $business_sector_id == 1 ? 'proposal.insurance-type' : 'proposal.funding-information';

        session()->put('proposal', $proposal);
        return redirect()->intended(route($nextRoute));
    }

    public function secondHolderPost(Request $request) {}

    public function insuranceType(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = "proposal.business-sector";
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
        $proposal['steps'][$proposal['current_route']] = $validated;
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

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'isPolicyHolder' => true, 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function policyholderPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        # Perform validations here
        return redirect()->intended(route('proposal.first-insured-person'));
    }

    public function firstInsuredPerson(): Response
    {
        $proposal = session()->get('proposal');

        $proposal['previous_route'] = $proposal['steps']['proposal.policyholder-question']['is_first_insured'] ? 'proposal.policyholder-question' : 'proposal.policyholder';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        $policyHolderIsAnInsuredPerson = $proposal['steps']['proposal.policyholder-question']['is_first_insured'];

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], "currentInsuredPerson" => 1, "allowMoreInsuredPersons" => true, "policyHolderIsAnInsuredPerson" => $policyHolderIsAnInsuredPerson]);
    }

    public function firstInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');

        $proposal['steps'][$proposal['current_route']] = $validated;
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

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], "currentInsuredPerson" => 2, 'allowMoreInsuredPersons' => $can_add_more_people]);
    }


    public function secondInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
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

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], "currentInsuredPerson" => 3, 'allowMoreInsuredPersons' => true]);
    }


    public function thirdInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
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

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route'], "currentInsuredPerson" => 4, 'allowMoreInsuredPersons' => false]);
    }

    public function forthInsuredPersonPost(PersonRequest $request)
    {
        $validated = $request->validated();

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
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
        session()->put('proposal', $proposal);

        $this->storeProposalInformationOnDatabase();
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
            "credits_number" => 'required',
            "policies_number" => 'required',
            "iban" => 'required',
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => 'integer|exists:insurance_coverages,id',
            'notes' => 'nullable'

        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);
        $this->storeProposalInformationOnDatabase();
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
            'coverages_plan' => 'required|integer|exists:insurance_plans,id',
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => ['integer', 'exists:insurance_coverages,id'],
            'notes' => 'nullable'
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);
        $this->storeProposalInformationOnDatabase();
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
            'notes' => 'nullable'

        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        $this->storeProposalInformationOnDatabase();
    }

    private function storeGenericInsuranceInformation($proposalDB, $steps)
    {
        $proposalDB->business_sector_id = $steps['proposal.business-sector']['business_sector'];
        $proposalDB->insurance_type_id = $steps['proposal.insurance-type']['insurance'];
        $step = null;
        $proposalDB->policyholder_first_insured = $steps['proposal.policyholder-question']['is_first_insured'];

        switch ($proposalDB->insurance_type_id) {
            case 1:
                $step = $steps['proposal.health-hospitalization-insurance-step-1'];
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

        $proposalDB->iban = $step['iban'];
        $proposalDB->payment_splitting_id = $step['payment_splitting'];
        $proposalDB->proposal_status_id = 2;
        $proposalDB->creator_id = Auth::user()->id;
        if (isset($step['notes'])) {
            $proposalDB->notes = $step['notes'];
        }

        $proposalDB->save();
        $proposalDB->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $proposalDB->proposal_status_id,
            'user_id' => $proposalDB->creator_id
        ]));
    }

    private function storeInformationBasedOnInsurance($proposalDB, $steps)
    {
        $insurance = $proposalDB->insurance_type_id;
        switch ($insurance) {
            case 1:
                $step1 = $steps['proposal.health-hospitalization-insurance-step-1'];
                $step2 = $steps['proposal.health-hospitalization-insurance-step-2'];

                $specificProposal = new HealthHolpitalizationProposal([
                    'insurance_plan_id' => $step1['coverages_plan']
                ]);
                $proposalDB->specific()->save($specificProposal);
                $proposalDB->insuranceCoverages()->attach($step2['selected_coverages']);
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
                $proposalDB->specific()->save($specificProposal);
                $proposalDB->insuranceCoverages()->attach($step['selected_coverages']);
                break;
            case 3:
                $step = $steps['proposal.personal-accidents-insurance-step-1'];
                $specificProposal = new PersonalAccidentsProposal([
                    'insurance_risk_id' => $step['risk'],
                    'insurance_plan_id' => $step['coverages_plan'],
                ]);
                $proposalDB->specific()->save($specificProposal);
                $proposalDB->insuranceCoverages()->attach($step['selected_coverages']);
                break;
            case 4:
                $step = $steps['proposal.full-life-insurance-step-1'];
                $specificProposal = new FullLifeProposal([
                    'insured_amount' => $step['insured_amount'],
                ]);
                $proposalDB->specific()->save($specificProposal);
                $proposalDB->insuranceCoverages()->attach($step['selected_coverages']);
                break;
                break;
            default:
                abort(404);
        }

        $proposalDB->save();
    }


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

            $isPolicyholderFirstInsured = $steps['proposal.policyholder-question']['is_first_insured'];

            if (!$isPolicyholderFirstInsured) {
                $data = $steps['proposal.policyholder'];
                $policyholder = $this->createPolicyholderObject($data);
                $proposalDB->policyHolder()->save($policyholder);
            }

            foreach ($steps as $key => $step) {
                if (strpos($key, 'insured-person') !== false) {
                    $data = $steps[$key];
                    if ($key === 'proposal.first-insured-person' && $isPolicyholderFirstInsured) {
                        $policyholder = $this->createPolicyholderObject($data);
                        $proposalDB->policyHolder()->save($policyholder);
                    }
                    $person = $this->createInsuredPersonObject($steps[$key]);
                    $proposalDB->insuredPeople->push($person);
                }
            }


            $this->storeInformationBasedOnInsurance($proposalDB, $steps);

            // Commit the transaction
            DB::commit();
        } catch (\Exception $e) {
            // Rollback the transaction on failure
            DB::rollBack();

            // Handle the exception (e.g., log the error, rethrow, etc.)
            throw $e;
        }
    }
}
