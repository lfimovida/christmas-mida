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
        
        // Only clear proposal session if we're starting fresh
        $proposal = session()->get('proposal', []);
        if (!empty($proposal) && !isset($proposal['creator_id']) && !session()->has('proposal.creator_id')) {
            session()->forget('proposal');
            $proposal = [];
        }

        // Get creator_id from session or proposal array, fallback to current user
        $creatorId = $proposal['creator_id'] ?? session()->get('proposal.creator_id');
        $finalCreatorId = $creatorId ?? Auth::id();

        $proposal = [
            'steps' => $proposal['steps'] ?? [],
            'current_route' => Route::currentRouteName(),
            'previous_route' => $proposal['previous_route'] ?? null,
            'creator_id' => $finalCreatorId
        ];
        session()->put('proposal', $proposal);
        
        // Ensure creator_id is also stored in nested session key for consistency
        if (!session()->has('proposal.creator_id')) {
            session()->put('proposal.creator_id', $finalCreatorId);
        }

        // For coordinators, get list of users they can create proposals for
        $users = null;
        if ($isCoordinator) {
            $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'])
                ->where('id', '!=', $user->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email']);
        }

        return Inertia::render('Proposal/BusinessSector', [
            'sectors' => BusinessSector::all(),
            'isCoordinator' => $isCoordinator,
            'users' => $users,
            'selectedCreatorId' => $finalCreatorId !== $user->id ? $finalCreatorId : null
        ]);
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
        
        // Use Inertia location redirect to force full page reload and ensure session is read
        if ($request->header('X-Inertia')) {
            return Inertia::location(route('proposal.business-sector'));
        }
        
        // Redirect to business sector selection
        return redirect()->route('proposal.business-sector');
    }

    public function businessSectorPost(Request $request)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isCoordinator = in_array($userRole, ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator']);
        
        $validated = $request->validate([
            'business_sector' => 'required|integer|exists:business_sectors,id',
            'creator_id' => $isCoordinator ? 'nullable|integer|exists:users,id' : 'nullable',
        ]);

        // If coordinator selected a creator, save it to session
        if ($isCoordinator && isset($validated['creator_id']) && $validated['creator_id']) {
            session()->put('proposal.creator_id', $validated['creator_id']);
            $proposal = session()->get('proposal', []);
            $proposal['creator_id'] = $validated['creator_id'];
            session()->put('proposal', $proposal);
        }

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
