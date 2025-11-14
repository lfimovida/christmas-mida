<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Models\BusinessSector;
use App\Models\Funding;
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
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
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

    public function reviewInsuranceProposal($id): Response|RedirectResponse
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

        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            // If it's a funding proposal, redirect to the correct route
            if ($proposal->business_sector_id == 2) {
                return redirect()->route('proposal.review-funding-specific', ['id' => $id]);
            }
            abort(404);
        }

        // Validate that the proposal is in a pending status (security check)
        if (!str_starts_with($proposal->status->slug, 'insurance-pending')) {
            abort(404, 'This proposal is not pending review');
        }

        $proposal->loadProposalDetails();
        
        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Insurance proposal details not found');
        }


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

    private function validateApprovedStatus($statusId, $type = null)
    {
        return function ($attribute, $value, $fail) use ($statusId, $type) {
            $status = ProposalStatus::find($statusId);

            $isApproved = $status && (
                str_contains($status->slug, 'approved') ||
                str_contains($status->slug, 'deeded')
            );

            if ($isApproved && empty($value)) {
                return $fail("The $attribute field is required when the status is approved.");
            }

            if (!$isApproved && is_null($value)) {
                return;
            }

            if ($type === 'string' && !is_string($value)) {
                return $fail("The $attribute must be a string.");
            }

            if ($type === 'numeric' && !is_numeric($value)) {
                return $fail("The $attribute must be a number.");
            }

            if ($type === 'date') {
                try {
                    Carbon::parse($value);
                } catch (\Exception $e) {
                    return $fail("The $attribute must be a valid date.");
                }
            }
        };
    }

    public function reviewInsuranceProposalPost(Request $request, $id)
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();
        
        // Validate that the proposal is actually an insurance proposal
        if ($proposal->business_sector_id != 1) {
            abort(404);
        }

        // Validate that the proposal is in a pending status (security check)
        if (!str_starts_with($proposal->status->slug, 'insurance-pending')) {
            abort(404, 'This proposal is not pending review');
        }

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'base_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'complementary_api' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'notes' => 'nullable|string'
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();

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


    public function reviewFundingProposal($id): Response|RedirectResponse
    {
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
        ])->findOrFail($id);

        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            // If it's an insurance proposal, redirect to the correct route
            if ($proposal->business_sector_id == 1) {
                return redirect()->route('proposal.review-insurance-specific', ['id' => $id]);
            }
            abort(404);
        }

        // Validate that the proposal is in a pending status (security check)
        if (!str_starts_with($proposal->status->slug, 'funding-pending')) {
            abort(404, 'This proposal is not pending review');
        }

        $proposal->loadProposalDetails();
        
        // Ensure proposal details exist
        if (!$proposal->proposalDetails) {
            abort(404, 'Funding proposal details not found');
        }
        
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
        $user_role = Auth::user()->getRoleNames()->first();
        if (!in_array($user_role, ['CreditManager', 'AdministrativeCoordinator'])) {
            abort(404);
        }

        $proposal = Proposal::with('status')->where('id', $id)->firstOrFail();
        
        // Validate that the proposal is actually a funding proposal
        if ($proposal->business_sector_id != 2) {
            abort(404);
        }

        // Validate that the proposal is in a pending status (security check)
        if (!str_starts_with($proposal->status->slug, 'funding-pending')) {
            abort(404, 'This proposal is not pending review');
        }

        $validatedData = $request->validate([
            'new_status' => 'required|exists:proposal_statuses,id',
            'notes' => 'nullable|string',
            'number' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
            'deed_amount' => [$this->validateApprovedStatus($request->input('new_status'), 'numeric')],
            'deed_date' => [$this->validateApprovedStatus($request->input('new_status'), 'date')],
            'bank' => [$this->validateApprovedStatus($request->input('new_status'), 'string')],
        ]);

        $newStatus = ProposalStatus::where('id', $validatedData['new_status'])->first();
        if (!empty($validatedData['number'])) {
            $proposal->number = $validatedData['number'];
        }
        $proposal->proposal_status_id = $newStatus->id;
        $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
            'proposal_status_id' => $newStatus->id,
            'user_id' => auth()->user()->id,
            'description' => $validatedData['notes']
        ]));
        $proposal->save();

        if ($newStatus->slug == 'funding-deeded') {
            Funding::create([
                'number' => $validatedData['number'],
                'user_id' => $proposal->creator_id,
                'deed_date' => Carbon::parse($validatedData['deed_date']),
                'deed_amount' => $validatedData['deed_amount'],
                'proposal_id'  => $proposal->id,
            ]);
        }

        return redirect()->intended(route('proposal.review'));
    }


    public function generateProposalNumber(Request $request)
    {
        $month = Carbon::now()->format('m');
        $prefix = "LFS." . $month . ".";
        $lastProposal = Proposal::where('number', 'like', $prefix . '%')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC")
            ->first();

        $nextNumber = 1;

        if ($lastProposal) {
            $lastNumber = (int) Str::afterLast($lastProposal->number, '.');
            $nextNumber = $lastNumber + 1;
        }

        $nextNumberFormat = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        $number = $prefix . $nextNumberFormat;

        return response()->json([
            'number' => $number
        ]);
    }
}
