<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Models\BusinessSector;
use App\Models\User;


class ProposalEmissionController extends Controller
{
    public function businessSector(): Response
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isCoordinator = in_array($userRole, ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
        
        // If Coordinator and no creator selected yet, show creator selection first
        if ($isCoordinator && !session()->has('proposal.creator_id')) {
            $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])
                ->orderBy('name')
                ->get(['id', 'name', 'email']);
            
            return Inertia::render('Proposal/SelectCreator', [
                'users' => $users,
                'currentUser' => $user
            ]);
        }
        
        if (session()->get('proposal'))
            session()->forget('proposal');


        $proposal = session()->get('proposal', [
            'steps' => [],
            'current_route' => Route::currentRouteName(),
            'previous_route' => null,
            'creator_id' => session()->get('proposal.creator_id', Auth::id()) // Use selected creator or current user
        ]);
        session()->put('proposal', $proposal);


        return Inertia::render('Proposal/BusinessSector', ['sectors' => BusinessSector::all()]);
    }
    
    public function selectCreatorPost(Request $request)
    {
        $validated = $request->validate([
            'creator_id' => 'required|integer|exists:users,id',
        ]);
        
        // Store creator_id in session
        session()->put('proposal.creator_id', $validated['creator_id']);
        session()->save(); // Ensure session is saved
        
        // Clear any existing proposal session
        if (session()->has('proposal')) {
            session()->forget('proposal');
        }
        
        // Initialize proposal session
        $proposal = [
            'steps' => [],
            'current_route' => 'proposal.business-sector',
            'previous_route' => null,
            'creator_id' => $validated['creator_id']
        ];
        session()->put('proposal', $proposal);
        session()->save(); // Ensure session is saved
        
        // Redirect to business sector selection
        return redirect()->route('proposal.business-sector');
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
        // Clear the proposal session and creator_id
        session()->forget('proposal');
        session()->forget('proposal.creator_id');

        // Redirect to business sector selection page to start a new proposal
        return redirect()->route('proposal.business-sector');
    }
}
