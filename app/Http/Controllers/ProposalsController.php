<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\Gender;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\PaymentSplitting;
use App\Models\Policyholder;
use App\Models\CoveragesPlan;

use App\Src\Proposal\ProposalData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Collection;

class ProposalsController extends Controller
{
    private function createPolicyholderObject($request): Policyholder
    {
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

    private function createInsurePersonObject($request): InsuredPerson
    {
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


    private function choosePageToGoAfterAddingInsuredPeople()
    {
        $proposal = session()->get('proposal');
        $insurance = $proposal->insurance_type->name;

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


    private function getCoveragesFromPlan($coverage_plan): Collection
    {
        $simple_plan_coverages = collect(['PRODUTO BASE', 'AMBULATÓRIO CAPITAL 1000 EUROS', 'AMBULATÓRIO CONSULTAS 8 CONSULTAS, 2 EXAMES E 2 ANÁLISE POR ANO',  'MORTE POR ACIDENTE 25 000 EUROS', 'AMBULATÓRIO ACIDENTE 2 500 EUROS', 'ACESSO À REDE DENTINET SEM LIMITE', 'CAPITAL DE ESTOMATOLOGIA 250 EUROS', 'CAPITAL DE ESTOMATOLOGIA 500 EUROS']);

        $complete_plan_coverages = collect(['PRODUTO BASE', 'AMBULATÓRIO CAPITAL 1000 EUROS', 'AMBULATÓRIO CAPITAL 2000 EUROS', 'AMBULATÓRIO CONSULTAS 8 CONSULTAS, 2 EXAMES E 2 ANÁLISE POR ANO', 'MORTE POR ACIDENTE 25 000 EUROS', 'AMBULATÓRIO ACIDENTE 2 500 EUROS', 'REFORÇO DE CAPITAL DE DG 1000 EUROS', 'REFORÇO DE CAPITAL DE DG 25 000 EUROS', 'SEGUNDA OPINIÃO MÉDICA SEM LIMITE', 'ACESSO À REDE DENTINET SEM LIMITE', 'CAPITAL DE ESTOMATOLOGIA 250 EUROS', 'CAPITAL DE ESTOMATOLOGIA 500 EUROS']);

        $total_plan_coverages = collect(['PRODUTO BASE', 'CAPITAL DE ESTOMATOLOGIA 250 EUROS', 'CAPITAL DE ESTOMATOLOGIA 500 EUROS']);

        $unique_health_plan_coverages = collect(['PLANO SAÚDE ÚNICO']);

        switch ($coverage_plan) {
            case "Simples":
                return $simple_plan_coverages;

            case "Completo":
                return $complete_plan_coverages;

            case "Total":
                return $total_plan_coverages;

            case "Plano de Saúde Único":
                return $unique_health_plan_coverages;

            default:
                abort(404);
                break;
        }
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
        return Inertia::render('Proposal/BusinessSector', ['sectors' => BusinessSector::all()]);
    }

    public function businessSectorPost(Request $request)
    {
        $validated = $request->validate([
            'business_sector' => ['required'],
        ]);

        $proposal = new ProposalData();
        $proposal->business_sector = BusinessSector::where('name', $request->input('business_sector'))->first();
        session()->put('proposal', $proposal);


        if ($proposal->business_sector->name == "Seguros")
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

        return Inertia::render('Proposal/Insurances/InsuranceType', ['insurances' => InsuranceType::all()]);
    }

    public function insuranceTypePost(Request $request)
    {
        $request->validate([
            'insurance' => ['required'],
        ]);

        $proposal = session()->get('proposal');
        $proposal->insurance_type = InsuranceType::where('name', $request->input('insurance'))->first();
        $request->session()->put('proposal', $proposal);
        return redirect()->intended(route('proposal.policyholder-question'));
    }

    public function policyholderQuestion(): Response
    {
        return Inertia::render('Proposal/Insurances/PolicyholderQuestion');
    }

    public function policyholderQuestionPost(Request $request)
    {
        $request->validate([
            'is_first_insured' => ['required'],
        ]);

        if ($request->input('is_first_insured')) {
            return redirect()->intended(route('proposal.first-insured-person'));
        } else {
            return redirect()->intended(route('proposal.policyholder'));
        }
    }

    public function policyholder(): Response
    {
        return Inertia::render('Proposal/Insurances/PolicyholderForm', ['genders' => Gender::all()]);
    }

    public function policyholderPost(Request $request)
    {
        # Perform validations here
        $policyholder = $this->createPolicyholderObject($request);
        return redirect()->intended(route('proposal.first-insured-person'));
    }

    public function firstInsuredPerson(): Response
    {
        return Inertia::render('Proposal/Insurances/FirstInsuredPersonForm', ['genders' => Gender::all()]);
    }


    public function firstInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        $person = $this->createInsurePersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->first_insured_person = $person;
        $request->session()->put('proposal', $proposal);


        if ($request->input('add_new_insured_person')) {
            return redirect()->intended(route('proposal.second-insured-person'));
        }

        return $this->choosePageToGoAfterAddingInsuredPeople();
    }

    public function secondInsuredPerson(): Response
    {
        $number_of_insured_people_allowed = session()->get('proposal')->insurance_type->numberOfInsuredPeopleAllowed();

        $can_add_more_people = $number_of_insured_people_allowed > 2;

        return Inertia::render('Proposal/Insurances/SecondInsuredPersonForm', ['genders' => Gender::all(), 'canAddMoreSecuredPersons' =>  $can_add_more_people]);
    }


    public function secondInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        $person = $this->createInsurePersonObject($request);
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
        return Inertia::render('Proposal/Insurances/ThirdInsuredPersonForm', ['genders' => Gender::all()]);
    }


    public function thirdInsuredPersonPost(Request $request)
    {
        $request->validate([
            'add_new_insured_person' => ['required'],
        ]);

        $person = $this->createInsurePersonObject($request);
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
        return Inertia::render('Proposal/Insurances/ForthInsuredPersonForm', ['genders' => Gender::all()]);
    }

    public function forthInsuredPersonPost(Request $request)
    {
        $person = $this->createInsurePersonObject($request);
        $proposal = session()->get('proposal');
        $proposal->forth_insured_person = $person;
        $request->session()->put('proposal', $proposal);
        return $this->choosePageToGoAfterAddingInsuredPeople();
    }


    public function healthHospitalizationInsuranceStep1()
    {
        $proposal = session()->get('proposal');
        $insurance_id = $proposal->insurance_type->id;

        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(),  'coverages_plans' => CoveragesPlan::where('insurance_type_id', $insurance_id)->get()]);
    }

    public function healthHospitalizationInsuranceStep1Post(Request $request)
    {
        $request->validate([
            'payment_splitting' => ['required'],
            'coverages_plan' => ['required'],
        ]);

        $proposal = session()->get('proposal');
        $proposal->payment_splitting = PaymentSplitting::where('name', $request->input('payment_splitting'))->first();

        $proposal->coverages_plan = CoveragesPlan::where('name', $request->input('coverages_plan'))->first();
        $request->session()->put('proposal', $proposal);
        return redirect()->intended(route('proposal.health-hospitalization-insurance-step-2'));
    }

    public function healthHospitalizationInsuranceStep2()
    {
        $proposal = session()->get('proposal');
        $coverage_plan = $proposal->coverages_plan->name;
        $coverages = $this->getCoveragesFromPlan($coverage_plan);

        return Inertia::render('Proposal/Insurances/HealthHospitalizationInsurance/Step2', ['coverage_plan' => $coverage_plan,  'coverages' => $coverages]);
    }

    public function healthHospitalizationInsuranceStep2Post(Request $request)
    {
    }

    public function homeLifeInsuranceStep1()
    {
        $coverages = collect([
            "INVALIDEZ ABSOLUTA E DEFINITIVA (SEGURO BASE)",
            "INVALIDEZ TOTAL E PERMANENTE 60% (SEGURO COMPLETO)"
        ]);
        return Inertia::render('Proposal/Insurances/HomeLifeInsurance/Step1', ['payment_splittings' => PaymentSplitting::all(), 'coverages' => $coverages]);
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
        $risks = collect([
            "RISCO PROFISSIONAL E EXTRA-PROFISSIONAL",
            "RISCO EXTRA-PROFISSIONAL"
        ]);
        $coverages = collect([
            "Opção S",
            "Opção M",
            "Opção L",
            "Opção XL"
        ]);
        $complementary_guaranties = collect(["PRODUTO BASE", "GARANTIA COMPLEMENTAR INTERNACIONAL",  "GARANTIA COMPLEMENTAR INTEGRAL"]);

        return Inertia::render('Proposal/Insurances/PersonalAccidentsInsurance/Step1', ['risks' => $risks,  'coverages' => $coverages, 'complementary_guaranties' => $complementary_guaranties]);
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
        $coverages = collect([
            "PRODUTO BASE (MORTE, INVALIDEZ ABSOLUTA E DEFINITIVA)",
            "INVALIDEZ TOTAL E PERMANENTE 60%",
            "MORTE POR ACIDENTE",
            "MORTE POR ACIDENTE POR CIRCULAÇÃO",
            "SUBSÍDIO DIÁRIO DE HOSPITALIZAÇÃO",
            "DOENÇAS GRAVES",
            "FILHOS MENORES A CARGOS",
            "LISTA DE ESPERA",
            "SUBSÍDIO DE FUNERAL"
        ]);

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
