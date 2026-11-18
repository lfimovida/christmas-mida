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
        // Entry points that start the wizard without an existing proposal.
        if (in_array($request->route()->getName(), [
            'proposal.business-sector',
            'proposal.reset-and-redirect',
            'proposal.start-funding',
            // LF-1694 — entrada da proposta de seguro 2.0 (semeia a sessão).
            'proposal.insurance.start',
        ], true)) {
            return $next($request);
        }

        // Check if the proposal session exists
        if (!$request->session()->has('proposal')) {
            return redirect()->route('proposal.business-sector')
                             ->with('error', 'A sessão da proposta expirou. Por favor, recomece.');
        }

        return $next($request);
    }
}
