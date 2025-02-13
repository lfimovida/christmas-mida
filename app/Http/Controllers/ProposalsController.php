<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;


class ProposalsController extends Controller
{
    public function reviewProposals(): Response
    {
        $proposals = Proposal::getInsurancesProposalsWithPendingStatus();

        return Inertia::render('Proposal/ReviewProposals', ['proposals' => $proposals]);
    }

    public function reviewProposal($id): Response
    {
        $proposal = Proposal::with([
            'businessSector',
            'status',
            'creator',
            ])->findOrFail($id);

            $proposal->loadSpecific();


            $statuses = null;
        if ($proposal->specific instanceof InsuranceProposal) {
            $proposal->specific->load([
                'insuranceType',
                'paymentSplitting',
                'insuranceCoverages',
                'insuredPeople',
                'policyHolder'
            ]);


            if ($proposal->specific->specific) {
                $proposal->specific->loadSpecific();
            }

            $statuses = ProposalStatus::insuranceStatuses();
        }

        if ($proposal->specific instanceof FundingProposal) {
            $proposal->specific->load([
                'accountHolders'
            ]);
            $statuses = ProposalStatus::fundingStatuses();
        }
        $proposal['supervisor'] = $proposal->creator->supervisor;
        if ($proposal['supervisor']) {
            $proposal['supervisor']['role'] = $proposal->creator->supervisor->getRoleNames()->first() ?? 'No Role Assigned';
        }

        return Inertia::render('Proposal/ReviewProposal', ['proposal' => $proposal, 'businessSectors' => BusinessSector::all(), 'insuranceTypes' => InsuranceType::all(), 'statuses' => $statuses]);
    }


    public function reviewProposalPost(Request $request, $id) {
        dd($request->all(), $id);
    }


}
