<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CleanProposalSteps
{

    private function fullCleanupAhead($proposal, $currentRoute)
    {
        // Ensure steps exist in the session
        if (isset($proposal['steps']) && isset($proposal['steps'][$currentRoute])) {
            $steps = $proposal['steps'];

            // Find the current route in the step keys
            $stepKeys = array_keys($steps);
            $currentIndex = array_search($currentRoute, $stepKeys);

            if ($currentIndex !== false) {
                // Remove all steps beyond the current route
                $proposal['steps'] = array_slice($steps, 0, $currentIndex + 1);

                // Update the session with cleaned steps
                session()->put('proposal', $proposal);
            }
        }
    }
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Get the current proposal session
        $proposal = $request->session()->get('proposal', []);

        // Determine the current route name
        $currentRoute = $request->route()->getName();

        if ($request->route()->getName() == 'proposal.insurance-type' || $request->route()->getName() == 'proposal.policyholder-question') {
            $this->fullCleanupAhead($proposal, $currentRoute);
        }

        return $next($request);
    }
}
