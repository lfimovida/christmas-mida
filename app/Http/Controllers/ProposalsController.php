<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\HealthHolpitalizationProposal;
use App\Models\InsuranceCoverage;
use App\Models\InsurancePlan;
use App\Models\InsuranceProposal;
use App\Models\InsuranceRisk;
use App\Models\InsuranceType;
use App\Models\PersonalAccidentsProposal;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;



class ProposalsController extends Controller
{
    public function reviewProposals(): Response
    {
        $user_role = Auth::user()->getRoleNames()->first();
        $proposals = null;
        if ($user_role == 'AdministrativeCoordinator') {
            $proposals = Proposal::getInsurancesProposalsWithPendingStatus();
        } else if ($user_role == 'CreditManager') {
            $proposals = Proposal::getFundingProposalsWithPendingStatus();
        } else {
            abort(404);
        }

        return Inertia::render('Proposal/ReviewProposals', ['proposals' => $proposals]);
    }

    public function reviewProposal($id): Response
    {

        $user_role = Auth::user()->getRoleNames()->first();
        $businessSector = null;
        if ($user_role == 'AdministrativeCoordinator') {
            $businessSector = BusinessSector::where('slug', 'insurances')->first()->id;
        } else if ($user_role == 'CreditManager') {
            $businessSector = BusinessSector::where('slug', 'fundings')->first()->id;
        } else {
            abort(404);
        }


        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->where('business_sector_id', $businessSector)->findOrFail($id);

        $proposal->loadProposalDetails();


        $statuses = null;
        $coverages = null;
        $plans = null;
        $chosenPlan = null;
        $risks = null;

        if ($proposal->proposalDetails->insuranceDetails) {
            $proposal->proposalDetails->loadInsuranceDetails();
        }

        if ($proposal->proposalDetails instanceof InsuranceProposal) {
            $statuses = ProposalStatus::insuranceStatuses();
            if ($proposal->proposalDetails->insuranceDetails->plan) {
                $chosenPlan = $proposal->proposalDetails->insuranceDetails->insurance_plan_id;
                $plans = InsurancePlan::where('insurance_type_id', $proposal->proposalDetails->insurance_type_id)->get();
            }

            if ($proposal->proposalDetails->insuranceDetails instanceof HealthHolpitalizationProposal) {
                $coverages = InsuranceCoverage::where('insurance_type_id', $proposal->proposalDetails->insurance_type_id)->where('insurance_plan_id', $chosenPlan)->get();
            } else {
                $coverages = InsuranceCoverage::where('insurance_type_id', $proposal->proposalDetails->insurance_type_id)->get();
            }


            if ($proposal->proposalDetails->insuranceDetails instanceof PersonalAccidentsProposal) {
                $risks = InsuranceRisk::where('insurance_type_id', $proposal->proposalDetails->insurance_type_id)->get();
            }
        }

        if ($proposal->proposalDetails instanceof FundingProposal) {
            $statuses = ProposalStatus::fundingStatuses();
        }
        $proposal['supervisor'] = $proposal->creator->supervisor;
        if ($proposal['supervisor']) {
            $proposal['supervisor']['role'] = Role::where("name", $proposal->creator->supervisor->getRoleNames()->first())->first()->display_name;
        }

        $proposalStatusHistories = $proposal->proposalStatusHistory()
            ->with([
                'status',
                'user.roles',
            ])
            ->orderBy('created_at', 'desc')
            ->get();


        return Inertia::render('Proposal/ReviewProposal', ['proposal' => $proposal, 'businessSectors' => BusinessSector::all(), 'insuranceTypes' => InsuranceType::all(), 'statuses' => $statuses, 'statusHistory' => $proposalStatusHistories, 'plans' => $plans, 'coverages' => $coverages, 'risks' => $risks]);
    }

    private function validateApprovedStatus($statusId)
    {
        return function ($attribute, $value, $fail) use ($statusId) {
            $status = ProposalStatus::find($statusId);
            if ($status && str_contains($status->slug, 'approved') && empty($value)) {
                $fail("The $attribute field is required when the status is approved.");
            }
        };
    }


    public function reviewProposalPost(Request $request, $id)
    {
        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'base_api' => [$this->validateApprovedStatus($request->input('new_status'))],
            'complementary_api' => array_filter([
                'nullable',
                'numeric',
                'min:0',
                $this->validateApprovedStatus($request->input('new_status'))
            ]),
            'number' => [$this->validateApprovedStatus($request->input('new_status'))],
            'notes' => 'nullable|string'
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();
        $proposal = Proposal::where('id', $id)->first();

        if ($newStatus->slug == 'insurance-approved') {
            $policyNumber = $proposal->proposalDetails->insuranceType->rv_code . '/' . $validatedData['number'];

            Policy::create([
                'number' => $policyNumber,
                'start_date' => Carbon::now(),
                'base_api' => $validatedData['base_api'],
                'complementary_api' => $validatedData['complementary_api'],
                'insurance_type_id' => $proposal->proposalDetails->insurance_type_id,
                'policy_status_id' => PolicyStatus::where('slug', 'active')->first()->id,
                'payment_splitting_id' => $proposal->proposalDetails->payment_splitting_id,
                'user_id' => $proposal->creator_id,
                'proposal_id'  => $proposal->id,
                'taxpayer_number' => $proposal->proposalDetails->policyholder->taxpayer_number
            ]);
        }
        $proposal->proposal_status_id = $newStatus->id;
        $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $newStatus->id,
            'user_id' => auth()->user()->id,
            'description' => $validatedData['notes']
        ]));

        $proposal->save();


        return redirect()->intended(route('proposal.review'));
    }
}
