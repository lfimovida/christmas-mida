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
        //
        // LF-1909 — the account drafts (LF-324) live in proposal_drafts, not in
        // the wizard session: listing, restoring (it writes the whole session),
        // importing an old localStorage draft and deleting one never read
        // `proposal`. Behind this guard the first visit of a new session to
        // «Rascunhos de Propostas» bounced to «Emitir Proposta» with «A sessão
        // da proposta expirou», and only worked once the sector page had
        // created the session. Saving a draft (proposal.drafts.store) reads the
        // wizard session, so it stays guarded.
        if (in_array($request->route()->getName(), [
            'proposal.business-sector',
            'proposal.reset-and-redirect',
            'proposal.start-funding',
            'proposal.drafts',
            'proposal.restore-draft',
            'proposal.drafts.import',
            'proposal.drafts.destroy',
            // LF-1694 — entrada da proposta de seguro 2.0 (semeia a sessão).
            'proposal.insurance.start',
        ], true)) {
            return $next($request);
        }

        // LF-1694 — flag off: the 2.0 pages are 404 (controller), never a redirect.
        if (str_starts_with((string) $request->route()->getName(), 'proposal.insurance.') && ! \App\Support\Features::insuranceProposal2()) {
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
