<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Models\BusinessSector;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;


class ProposalsController extends Controller
{
    public function reviewProposals(): Response
    {
        $user_role = Auth::user()->getRoleNames()->first();
        $proposals = null;
        $businessSector = null;
        if ($user_role == 'AdministrativeCoordinator') {
            $proposals = Proposal::getInsurancesProposalsWithPendingStatus();
            $businessSector = BusinessSector::where('slug', 'insurances')->first();
        } else if ($user_role == 'CreditManager') {
            $proposals = Proposal::getFundingProposalsWithPendingStatus();
            $businessSector = BusinessSector::where('slug', 'fundings')->first();
        } else {
            abort(404);
        }

        return Inertia::render('Proposal/ReviewProposals', ['proposals' => $proposals, 'businessSector' => $businessSector]);
    }

    public function reviewInsuranceProposal($id): Response
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        $proposal->loadProposalDetails();


        $statuses =  ProposalStatus::insuranceStatuses();
        $proposal->proposalDetails->loadInsuranceDetails();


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

        return Inertia::render("Proposal/ReviewInsuranceProposal", ['proposal' => $proposal, 'statuses' => $statuses, 'statusHistory' => $proposalStatusHistories]);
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


    public function reviewInsuranceProposalPost(Request $request, $id)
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


    public function reviewFundingProposal($id): Response
    {

        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager'])) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        $proposal->loadProposalDetails();


        $statuses =  ProposalStatus::fundingStatuses();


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

        return Inertia::render("Proposal/ReviewFundingProposal", ['proposal' => $proposal, 'statuses' => $statuses, 'statusHistory' => $proposalStatusHistories, 'banks' =>
        Bank::all()]);
    }


    public function reviewFundingProposalPost(Request $request, $id)
    {
        dd("HERE");
    }


    public function generateProposalNumber(Request $request)
    {
        $month = Carbon::now()->format('m');
        $prefix = "LFS." . $month . ".";
        $lastProposal = Proposal::where('number', 'like', $prefix . '%')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC")
            ->first();

        $nextNumber = 1; // default

        if ($lastProposal) {
            // Extract the last segment and increment
            $lastNumber = (int) Str::afterLast($lastProposal->number, '.');
            $nextNumber = $lastNumber + 1;
        }

        $suffix = $month . "." . $nextNumber;

        return response()->json([
            'number' => $suffix
        ]);
    }
}
