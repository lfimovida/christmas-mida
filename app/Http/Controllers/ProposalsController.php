<?php

namespace App\Http\Controllers;

use App\Models\BusinessSector;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;


class ProposalsController extends Controller
{
    public function ReviewProposal(): Response
    {
        return Inertia::render('Proposal/ReviewProposal', ['sectors' => BusinessSector::all()]);
    }

    public function DetailProposal(Request $request): Response
    {
        $proposal_id = $request->get('id');
        return Inertia::render('Proposal/DetailProposal', ['proposal_id' => $proposal_id]);
    }


}
