<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;



class FundingProposalEmissionController extends Controller
{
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

        if (isset($proposal['steps']['proposal.second-holder'])) {
            // Remove the specific step
            unset($proposal['steps']['proposal.second-holder']);

            // Update the session with cleaned steps
            session()->put('proposal', $proposal);
        }
    }


    public function fundingInformation(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.business-sector';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);
        return Inertia::render('Proposal/Funding/Information', ['previousRoute' => $proposal['previous_route']]);
    }

    public function firstHolder(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.funding-information';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);

        return Inertia::render('Proposal/Funding/FirstHolder', ['stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function firstHolderPost(Request $request)
    {
        $validated = $request->validate([
            "name" => 'required',
            "birth_date" => 'required|date|before:today',
            "email" => 'required|email',
            "phone_number" => ['required', 'regex:/^[0-9+\\s-]{7,20}$/'],
            "requested_capital" => 'required|numeric|min:0.01',
            "add_next_holder" => 'required|boolean',
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        if ($request->input('add_next_holder')) {
            return redirect()->intended(route('proposal.second-holder'));
        }

        $this->cleanupSecondHolderIfExists();
        return redirect()->intended(route('proposal.funding-emit'));
    }

    public function secondHolder(): Response
    {
        $proposal = session()->get('proposal');
        $proposal['previous_route'] = 'proposal.first-holder';
        $proposal['current_route'] = Route::currentRouteName();
        session()->put('proposal', $proposal);
        return Inertia::render('Proposal/Funding/SecondHolder', ['stepData' => $this->getStepStoredData(), 'previousRoute' => $proposal['previous_route']]);
    }

    public function secondHolderPost(Request $request)
    {
        $validated = $request->validate([
            "name" => 'required',
            "birth_date" => 'required|date|before:today',
            "email" => [
                'required',
                'email',
                function ($attribute, $value, $fail) {
                    $firstHolderEmail = data_get(session()->get('proposal'), 'steps.proposal.first-holder.email');
                    if ($firstHolderEmail && strcasecmp($firstHolderEmail, $value) === 0) {
                        $fail('O email do 2º titular deve ser diferente do 1º titular.');
                    }
                }
            ],
            "phone_number" => ['required', 'regex:/^[0-9+\\s-]{7,20}$/'],
        ]);

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        return redirect()->intended(route('proposal.funding-emit'));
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

    public function emitPost(Request $request)
    {
        $proposal = session()->get('proposal');
        $steps = $proposal['steps'];
        if (!isset($steps)) {
            abort(404);
        }

        try {
            DB::beginTransaction();

            $proposalDB = new Proposal();
            $proposalDB->business_sector_id = $steps['proposal.business-sector']['business_sector'];
            $proposalDB->creator_id = Auth::user()->id;
            $proposalDB->proposal_status_id = ProposalStatus::where('business_sector_id', $proposalDB->business_sector_id)->where('slug', 'funding-pending-validation')->first()->id;
            $proposalDB->save();
            $proposalDB->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $proposalDB->proposal_status_id,
                'user_id' => $proposalDB->creator_id,
                'description' => "Submetido para validação"

            ]));
            $proposalDB->save();
            $fundingProposal = new FundingProposal();
            $fundingProposal->requested_capital = $steps['proposal.first-holder']['requested_capital'];
            // Set loan_capital to requested_capital initially
            $fundingProposal->loan_capital = $steps['proposal.first-holder']['requested_capital'];
            $proposalDB->proposalDetails()->save($fundingProposal);


            foreach ($steps as $key => $step) {
                if (strpos($key, 'holder') !== false) {
                    $person = $this->createAccountHolderObject($steps[$key]);
                    if ($key == 'proposal.first-holder') {
                        $person->first_holder = true;
                    }
                    $fundingProposal->accountHolders()->save($person);
                }
            }
            $proposalDB->proposalDetails()->save($fundingProposal);
            $proposalDB->save();

            DB::commit();
        } catch (\Exception $e) {
            // Rollback the transaction on failure
            DB::rollBack();

            // Handle the exception (e.g., log the error, rethrow, etc.)
            throw $e;
        }
    }
}
