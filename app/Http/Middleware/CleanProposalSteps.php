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

        // LF-1694 — os passos 1 e 2 da proposta de seguro 2.0 escrevem as
        // mesmas chaves da sessão: o GET limpa o que vem depois, como acima.
        // O passo 2 mostra o tomador já guardado (pergunta e formulário na
        // mesma página), por isso esse fica; as pessoas e o produto saem.
        // Com a flag desligada as rotas 2.0 são 404: não tocam na sessão clássica.
        $v2 = \App\Support\Features::insuranceProposal2();
        if ($v2 && $request->isMethod('GET') && $currentRoute === 'proposal.insurance.type') {
            $this->fullCleanupAhead($proposal, 'proposal.insurance-type');
        }
        if ($v2 && $request->isMethod('GET') && $currentRoute === 'proposal.insurance.holder') {
            $keep = isset($proposal['steps']['proposal.policyholder']) ? 'proposal.policyholder' : 'proposal.policyholder-question';
            $this->fullCleanupAhead($proposal, $keep);
        }

        return $next($request);
    }
}
