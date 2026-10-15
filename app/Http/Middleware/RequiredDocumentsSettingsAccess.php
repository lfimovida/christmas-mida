<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100242 — quem pode editar as checklists de documentos exigidos.
 *
 * As duas listas (documentos do imóvel e documentos de financiamento) decidem o
 * que é pedido ao cliente e, no imobiliário, quando é que o processo avança
 * sozinho. Mexer nelas é mexer no processo de toda a gente, por isso o acesso é
 * o mesmo das Configurações Gerais e dos valores do simulador de crédito:
 * CEO e SuperAdmin.
 *
 * LF-1494 (Ricardo, 15/10): the credit manager too, who knows which documents
 * each bank asks for each financing type.
 */
class RequiredDocumentsSettingsAccess
{
    /** @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        if (! $user->hasAnyRole(['CEO', 'SuperAdmin', 'CreditManager'])) {
            return redirect()->route('homepage')
                ->with('error', 'Não tens permissão para gerir os documentos exigidos.');
        }

        return $next($request);
    }
}
