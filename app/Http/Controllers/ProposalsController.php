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

class ProposalsController extends Controller
{
    private function fillFieldsForPerson($person, $request)
    {
        $person->name = $request->input('name');
        $person->taxpayer_number = $request->input('taxpayer_number');
        $person->citizen_card = $request->input('citizen_card');
        $person->citizen_card_expiration = $request->input('citizen_card_expiration');
        $person->birth_date = $request->input('birth_date');
        $person->citizenship = $request->input('citizenship');
        $person->gender_id = $request->input('gender');
        $person->email = $request->input('email');
        $person->phone_number = $request->input('phone_number');
        $person->address = $request->input('address');
        $person->zip_code = $request->input('zip_code');
        $person->marital_status = $request->input('marital_status');
        $person->profession = $request->input('profession');
        $person->weight = $request->input('weight');
        $person->height = $request->input('height');
        $person->health_issues = $request->input('health_issues');
    }
    private function createPolicyholderObject($request): Policyholder
    {
        $person = new Policyholder();
        $this->fillFieldsForPerson($person, $request);
        return $person;
    }

    private function createInsuredPersonObject($request): InsuredPerson
    {
        $person = new InsuredPerson();
        $this->fillFieldsForPerson($person, $request);
        return $person;
    }

    private function choosePageToGoAfterAddingInsuredPeople()
    {
        $proposal = session()->get('proposal');

        $insurance = $proposal->insuranceType->name;
        print ($insurance);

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

    private function getPreviousRouteBasedOnInsuredPeople($insured_people)
    {
        if ($insured_people == 1)
            return route('proposal.first-insured-person');
        else if ($insured_people == 2)
            return route('proposal.second-insured-person');
        else if ($insured_people == 3)
            return route('proposal.third-insured-person');
        else if ($insured_people == 4)
            return route('proposal.forth-insured-person');
    }

    private function setPreviousRouteBasedOnInsuredPeople($proposal)
    {
        $insured_people = $proposal->insuredPeople->count();
        session()->put('previous_route', $this->getPreviousRouteBasedOnInsuredPeople($insured_people));
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    public function goBack(Request $request)
    {
        // Determine where to redirect
        $previousRoute = $request->session()->get('previous_route', route('proposal.business-sector'));

        return redirect($previousRoute);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function businessSector(): Response
    {
        if (session()->get('proposal'))
            session()->forget('proposal');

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
        $request->validate([
            'business_sector' => 'required|integer|exists:business_sectors,id',
        ]);

        $business_sector_id = $request->input('business_sector');
        $proposal = new Proposal();

        $proposal->business_sector_id = $business_sector_id;
        session()->put('proposal', $proposal);

        // It is any insurance proposal
        if ($business_sector_id == 1)
            return redirect()->intended(route('proposal.insurance-type'));
        else
            return redirect()->intended(route('proposal.funding-information'));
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

    public function secondHolderPost(Request $request)
    {
    }

    public function insuranceType(): Response
    {
        session()->put('previous_route', route('proposal.business-sector'));
        return Inertia::render('Proposal/Insurances/InsuranceType', ['insurances' => InsuranceType::all()]);
    }

    public function insuranceTypePost(Request $request)
    {
        $request->validate([
            'insurance' => 'required|integer|exists:insurance_types,id',
        ]);

        $proposal = session()->get('proposal');
        $proposal->insurance_type_id = $request->input('insurance');
        $request->session()->put('proposal', $proposal);
        return redirect()->intended(route('proposal.policyholder-question'));
    }

    public function policyholderQuestion(): Response
    {
        session()->put('previous_route', route('proposal.insurance-type'));
        return Inertia::render('Proposal/Insurances/PolicyholderQuestion');
    }

    public function policyholderQuestionPost(Request $request)
    {
        $request->validate([
            'is_first_insured' => 'required',
        ]);

        $proposal = session()->get('proposal');
        $proposal->policyholder_first_insured = $request->input('is_first_insured');
        $request->session()->put('proposal', $proposal);

        if ($request->input('is_first_insured')) {
            return redirect()->intended(route('proposal.first-insured-person'));
        } else {
            return redirect()->intended(route('proposal.policyholder'));
        }
    }

    public function policyholder(): Response
    {
        session()->put('previous_route', route('proposal.policyholder-question'));
        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), 'isPolicyHolder' => true]);
    }

    public function policyholderPost(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'taxpayer_number' => 'required',
            'citizen_card' => 'required',
            'citizen_card_expiration' => 'required|date',
            'birth_date' => 'required|date',
            'citizenship' => 'required',
            'gender' => 'required|integer|exists:genders,id',
            'email' => 'required|string|lowercase|email|max:255',
            'phone_number' => 'required',
            'address' => 'required',
            'zip_code' => "required",
            'marital_status' => "required",
            'profession' => "required",
            'weight' => "required",
            'height' => "required",
            'health_issues' => "required",
        ]);

        # Perform validations here
        $policyholder = $this->createPolicyholderObject($request);
        $proposal = session()->get('proposal');
        $proposal->policyHolder = $policyholder;
        return redirect()->intended(route('proposal.first-insured-person'));
    }

    public function firstInsuredPerson(): Response
    {
        $proposal = session()->get('proposal');
        $policyHolderIsAnInsuredPerson = $proposal->policyholder_first_insured;

        if ($proposal->policyholder_first_insured) {
            session()->put('previous_route', route('proposal.policyholder-question'));
        } else {
            session()->put('previous_route', route('proposal.policyholder'));
        }
        $proposal->insuredPeople()->delete();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), "currentInsuredPerson" => 1, "allowMoreInsuredPersons" => true, "policyHolderIsAnInsuredPerson" => $policyHolderIsAnInsuredPerson]);
    }

    public function firstInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => 'required',
            'name' => 'required',
            'taxpayer_number' => 'required',
            'citizen_card' => 'required',
            'citizen_card_expiration' => 'required|date',
            'birth_date' => 'required|date',
            'citizenship' => 'required',
            'gender' => 'required',
            'email' => 'required|string|lowercase|email|max:255',
            'phone_number' => 'required',
            'address' => 'required',
            'zip_code' => "required",
            'marital_status' => "required",
            'profession' => "required",
            'weight' => "required",
            'height' => "required",
            'health_issues' => "required",
        ]);

        $person = $this->createInsuredPersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->insuredPeople->push($person);
        $request->session()->put('proposal', $proposal);

        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.second-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function secondInsuredPerson(): Response
    {
        session()->put('previous_route', route('proposal.first-insured-person'));

        $number_of_insured_people_allowed = session()->get('proposal')->insurance_type->numberOfInsuredPeopleAllowed();

        $can_add_more_people = $number_of_insured_people_allowed > 2;

        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), "currentInsuredPerson" => 2, 'allowMoreInsuredPersons' => $can_add_more_people]);
    }


    public function secondInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => [
                function ($attribute, $value, $fail) {
                    $number_of_insured_people_allowed = session()->get('proposal')->insurance_type->numberOfInsuredPeopleAllowed();
                    $can_add_more_people = $number_of_insured_people_allowed > 2;

                    if ($can_add_more_people and $value === null) {
                        $fail("The $attribute is invalid.");
                    }
                }
            ],
        ]);

        $person = $this->createInsuredPersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->second_insured_person = $person;
        $request->session()->put('proposal', $proposal);


        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.third-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function thirdInsuredPerson(): Response
    {
        session()->put('previous_route', route('proposal.second-insured-person'));
        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), "currentInsuredPerson" => 3, 'allowMoreInsuredPersons' => true]);
    }


    public function thirdInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        $person = $this->createInsuredPersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->third_insured_person = $person;
        $request->session()->put('proposal', $proposal);

        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.forth-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function forthInsuredPerson(): Response
    {
        session()->put('previous_route', route('proposal.third-insured-person'));
        return Inertia::render('Proposal/Insurances/PersonForm', ['genders' => Gender::all(), "currentInsuredPerson" => 4, 'allowMoreInsuredPersons' => false]);
    }

    public function forthInsuredPersonPost(Request $request)
    {
        $person = $this->createInsuredPersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->forth_insured_person = $person;
        $request->session()->put('proposal', $proposal);
        return $this->choosePageToGoAfterAddingInsuredPeople();
    }



    public function healthHospitalizationInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $this->setPreviousRouteBasedOnInsuredPeople($proposal);

        $insurance_id = $proposal->insuranceType->id;

        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages_plans' => InsurancePlan::where('insurance_type_id', $insurance_id)->get()]);
    }

    public function healthHospitalizationInsuranceStep1Post(Request $request)
    {
        $request->validate([
            'iban' => 'required',
            'payment_splitting' => 'required|integer|exists:payment_splittings,id',
            'coverages_plan' => 'required|integer|exists:insurance_plans,id',
        ]);

        $proposal = session()->get('proposal');
        $proposal->payment_splitting_id = $request->input('payment_splitting');
        $proposal->iban = $request->input('iban');
        $proposal->insurance_plan_id = $request->input('coverages_plan');
        $request->session()->put('proposal', $proposal);
        return redirect()->intended(route('proposal.health-hospitalization-insurance-step-2'));
    }

    public function healthHospitalizationInsuranceStep2()
    {
        session()->put('previous_route', route('proposal.health-hospitalization-insurance-step-1'));

        $proposal = session()->get('proposal');
        $coverage_plan = $proposal->insurancePlan;
        $insurance_type = $proposal->insuranceType;

        $coverages = InsuranceCoverage::where('insurance_type_id', $insurance_type->id)->where('insurance_plan_id', $coverage_plan->id);
        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step2', ['coverage_plan' => $coverage_plan->name, 'coverages' => $coverages->get()]);
    }

    public function healthHospitalizationInsuranceStep2Post(Request $request)
    {
        $validated = $request->validate([
            'selected_coverages' => 'required|array|min:1',
            'selected_coverages.*' => ['integer', 'exists:insurance_coverages,id']
        ]);

        $proposal = session()->get('proposal');
        // $proposal->insuranceCoverages()->attach($validated['selected_coverages']);
        // dd($proposal);

        if ($request->input("notes")) {
            $proposal->notes = $request->input("notes");
        }
        // dd($proposal);

        // $request->session()->put('proposal', $proposal);
        // Return an Inertia response with the proposal ID

    }

    public function homeLifeInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $this->setPreviousRouteBasedOnInsuredPeople($proposal);

        $coverages = InsuranceCoverage::where('insurance_type_id', $proposal->insuranceType->id)->get();

        return Inertia::render('Proposal/Insurances/HomeLifeInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages' => $coverages, 'insurance_types' => HomeLifeInsuranceType::all()]);
    }

    public function homeLifeInsuranceStep1Post(Request $request)
    {
        $request->validate([
            'is_new_insurance' => ['required'],
            'payment_splitting' => ['required'],
            'selected_coverages' => ['required'],
        ]);
    }

    public function personalAccidentsInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $insurance_id = $proposal->insurance_type->id;
        $coverages_plans = InsurancePlan::where('insurance_type_id', $insurance_id)->get();

        $coverages = InsuranceCoverage::where('insurance_type_id', $insurance_id)->get();

        $risks = InsuranceRisk::where('insurance_type_id', $insurance_id)->get();

        return Inertia::render('Proposal/Insurances/PersonalAccidentsInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'risks' => $risks, 'coverages_plans' => $coverages_plans, 'coverages' => $coverages]);
    }

    public function personalAccidentsInsuranceStep1Post(Request $request)
    {

        $request->validate([
            'risk' => ['required'],
            'coverage' => ['required'],
            'complementary_guarantee' => ['required'],
        ]);
    }

    public function fullLifeInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $coverages = InsuranceCoverage::where('insurance_type_id', $proposal->insurance_type->id)->get();

        return Inertia::render('Proposal/Insurances/FullLifeInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages' => $coverages]);
    }

    public function fullLifeInsuranceStep1Post(Request $request)
    {
        $request->validate([
            'payment_splitting' => ['required'],
            'selected_coverages' => ['required'],
        ]);
    }
}
