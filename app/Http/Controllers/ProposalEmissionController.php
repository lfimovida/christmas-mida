<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use App\Models\BusinessSector;


class ProposalEmissionController extends Controller
{
    public function businessSector(): Response
    {
        if (session()->get('proposal'))
            session()->forget('proposal');


        $proposal = session()->get('proposal', [
            'steps' => [],
            'current_route' => Route::currentRouteName(),
            'previous_route' => null
        ]);
        session()->put('proposal', $proposal);


        return Inertia::render('Proposal/BusinessSector', ['sectors' => BusinessSector::all()]);
    }

    public function businessSectorPost(Request $request)
    {
        $validated = $request->validate([
            'business_sector' => 'required|integer|exists:business_sectors,id',
        ]);

        $business_sector_id = $request->input('business_sector');
        $nextRoute = $business_sector_id == 1 ? 'proposal.insurance-type' : 'proposal.funding-information';

        $proposal = session()->get('proposal');
        $proposal['steps'][$proposal['current_route']] = $validated;
        session()->put('proposal', $proposal);

        return redirect()->intended(route($nextRoute));
    }

    public function resetProposalAndRedirect()
    {
        // Clear the proposal session
        session()->forget('proposal');

        // Redirect to business sector selection page to start a new proposal
        return redirect()->route('proposal.business-sector');
    }
}
