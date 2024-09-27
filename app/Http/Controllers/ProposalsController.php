<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\Gender;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\Policyholder;
use App\Src\Proposal\ProposalData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProposalsController extends Controller
{
    private function createPolicyholderObject($request) : Policyholder {
        $person = new Policyholder();
        $person->name = $request->input('name');
        $person->taxpayer_number = $request->input('taxpayer_number');
        $person->citizen_card = $request->input('citizen_card');
        $person->citizen_card_expiration = $request->input('citizen_card_expiration');
        $person->birth_date = $request->input('birth_date');
        $person->citizenship = $request->input('citizenship');
        $person->gender = $request->input('gender');
        $person->email = $request->input('email');
        $person->phone_number = $request->input('phone_number');
        $person->address = $request->input('address');
        $person->zip_code = $request->input('zip_code');
        $person->marital_status = $request->input('marital_status');
        $person->profession = $request->input('profession');
        $person->weight = $request->input('weight');
        $person->height = $request->input('height');
        $person->health_issues = $request->input('health_issues');
        return $person;
    }

    private function createInsurePersonObject($request) : InsuredPerson {
        $person = new InsuredPerson();
        $person->name = $request->input('name');
        $person->taxpayer_number = $request->input('taxpayer_number');
        $person->citizen_card = $request->input('citizen_card');
        $person->citizen_card_expiration = $request->input('citizen_card_expiration');
        $person->birth_date = $request->input('birth_date');
        $person->citizenship = $request->input('citizenship');
        $person->gender = $request->input('gender');
        $person->email = $request->input('email');
        $person->phone_number = $request->input('phone_number');
        $person->address = $request->input('address');
        $person->zip_code = $request->input('zip_code');
        $person->marital_status = $request->input('marital_status');
        $person->profession = $request->input('profession');
        $person->weight = $request->input('weight');
        $person->height = $request->input('height');
        $person->health_issues = $request->input('health_issues');
        return $person;
    }


    private function choosePageToGoBasedOnInsuranceType($insurance_name){

    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function businessSector(): Response
    {
        return Inertia::render('Proposals/BusinessSector', ['sectors' => BusinessSector::all()]);
    }

    public function businessSectorPost(Request $request)
    {
        $validated = $request->validate([
            'business_sector' => ['required'],
        ]);

        $proposal = new ProposalData();
        $proposal->business_sector = BusinessSector::where('name', $request->input('business_sector'))->first();
        session()->put('proposal', $proposal);

        return redirect()->intended(route('proposals.insurance-type'));
    }

    public function insuranceType(): Response
    {

        return Inertia::render('Proposals/InsuranceType', ['insurances' => InsuranceType::all()]);
    }

    public function insuranceTypePost(Request $request)
    {
        $request->validate([
            'insurance' => ['required'],
        ]);


        $proposal = session()->get('proposal');
        $proposal->insurance_type = InsuranceType::where('name', $request->input('insurance'))->first();
        $request->session()->put('proposal', $proposal);
        return redirect()->intended(route('proposals.policyholder-question'));
    }

    public function policyholderQuestion(): Response
    {
        return Inertia::render('Proposals/PolicyholderQuestion');
    }

    public function policyholderQuestionPost(Request $request)
    {
        $request->validate([
            'is_first_insured' => ['required'],
        ]);

        if ($request->input('is_first_insured')) {
            return redirect()->intended(route('proposals.first-insured-person'));
        } else {
            return redirect()->intended(route('proposals.policyholder'));
        }
    }

    public function policyholder(): Response
    {
        return Inertia::render('Proposals/PolicyholderForm', ['genders' => Gender::all()]);
    }

    public function policyholderPost(Request $request)
    {
        # Perform validations here

        $policyholder = $this->createPolicyholderObject($request);
        return redirect()->intended(route('proposals.first-insured-person'));
    }

    public function firstInsuredPerson(): Response
    {
        return Inertia::render('Proposals/FirstInsuredPersonForm', ['genders' => Gender::all()]);
    }


    public function firstInsuredPersonPost(Request $request) {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        $person = $this->createInsurePersonObject($request);



        if ($request->input('add_new_insured_person')){
            return redirect()->intended(route('proposals.second-insured-person'));

        }

        dd("END");
    }

    public function secondInsuredPerson(): Response
    {
        $number_of_insured_people_allowed = session()->get('proposal')->insurance_type->numberOfInsuredPeopleAllowed();

        $can_add_more_people = $number_of_insured_people_allowed > 2;

        return Inertia::render('Proposals/SecondInsuredPersonForm', ['genders' => Gender::all(), 'canAddMoreSecuredPersons' =>  $can_add_more_people  ]);
    }


    public function secondInsuredPersonPost(Request $request) {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        if ($request->input('add_new_insured_person')){
            return redirect()->intended(route('proposals.third-insured-person'));

        }

        dd("END");
    }

    public function thirdInsuredPerson(): Response
    {
        return Inertia::render('Proposals/ThirdInsuredPersonForm', ['genders' => Gender::all()]);
    }


    public function thirdInsuredPersonPost(Request $request) {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        if ($request->input('add_new_insured_person')){
            return redirect()->intended(route('proposals.forth-insured-person'));

        }

        dd("END");
    }

    public function forthInsuredPerson(): Response
    {
        return Inertia::render('Proposals/ForthInsuredPersonForm', ['genders' => Gender::all()]);
    }


    public function forthInsuredPersonPost(Request $request) {
        dd("END");
    }


    public function healthHospitalizationInsuranceStep1() {}

    public function healthHospitalizationInsuranceStep1Post(Request $request) {}
}
