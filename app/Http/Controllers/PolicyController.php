<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\PolicyStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;

class PolicyController extends Controller
{
    public function __invoke(Request $request)
    {
        // If an ID is provided, redirect to the proposal review page if policy has a proposal
        if ($request->has('id')) {
            $policy = Policy::with(['proposal', 'policyStatus', 'insuranceType', 'user'])
                ->find($request->id);
            
            if ($policy && $policy->proposal_id) {
                // Redirect to proposal review page to see both proposal and policy details
                return Redirect::route('proposal.review-insurance-specific', ['id' => $policy->proposal_id]);
            } elseif ($policy) {
                // If policy exists but has no proposal, redirect to proposal review page anyway
                // The page will show policy info
                return Redirect::route('proposal.review');
            }
        }
        
        // Default: redirect to proposal review page (consolidated view)
        return Redirect::route('proposal.review');
    }
}
