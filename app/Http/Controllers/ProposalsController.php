<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use App\Models\ProposalStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;


class ProposalsController extends Controller
{
    public function reviewProposals(): Response
    {
        return Inertia::render('Proposal/ReviewProposals', ['sectors' => BusinessSector::all()]);
    }

    public function reviewProposal($id): Response
    {
        $statuses = ProposalStatus::insuranceStatuses();
        return Inertia::render('Proposal/ReviewProposal', ['proposal_id' => $id, 'statuses' => $statuses]);
    }


}
