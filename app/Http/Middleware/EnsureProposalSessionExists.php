<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProposalSessionExists
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next)
    {
        // if ($request->route()->getName() === 'proposal.business-sector') {
        //     return $next($request);
        // }

        // // Check if the proposal session exists
        // if (!$request->session()->has('proposal')) {
        //     return redirect()->route('proposal.business-sector')
        //                      ->with('error', 'Your session has expired. Please start again.');
        // }

        return $next($request);
    }
}
