<?php

namespace App\Support;

use App\Models\FundingRequiredDocument;
use App\Models\Proposal;

/**
 * «Documentos Abrangidos» — the scope of documents a titular is consenting to,
 * for one credit process.
 *
 * One source for the four places that show that list: the public RGPD signing
 * page, the consent-request email, its reminder, and the confirmation email.
 * They used to disagree — the page listed nothing, the request email listed
 * nothing, and only the consent proof in the backoffice showed a list at all —
 * so the client was asked to consent to a scope he was never shown.
 *
 * The list is the required-document set of the process's FINANCING TYPE
 * (`FundingRequiredDocument::forType()`), which is the same registry the
 * document request itself reads, with the same fallback to «Crédito Pessoal»
 * for a process whose type was never filled in. That is what makes each type
 * carry its own documents rather than a hardcoded list.
 *
 * The XD groups these as Pessoal / Financeira / Patrimonial. That metadata does
 * not exist on `funding_required_documents`, so the rows render under the single
 * «Documentos Abrangidos» heading the consent proof already uses; adding the
 * category column is a separate job and would change the registry, not this view.
 */
class ConsentDocumentScope
{
    /**
     * @return array<int, array{title: string, subtitle: ?string}>
     */
    public static function forProposal(?Proposal $proposal): array
    {
        if (!$proposal) {
            return [];
        }

        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type ?? '';

        // LF-1494: no list for this type yet, and no fallback to another
        // type's: the consent must not name documents nobody will ask for.
        if (FinancingType::documentsPaused($financingType)) {
            return [];
        }

        $required = FundingRequiredDocument::forType($financingType)->get();
        if ($required->isEmpty()) {
            $required = FundingRequiredDocument::forType('Crédito Pessoal')->get();
        }

        if ($required->isEmpty()) {
            return [];
        }

        // Sem estado de entrega, de propósito. Nestas superfícies a lista é o
        // ÂMBITO do consentimento, não o progresso: quando o titular a lê, a
        // página de upload ainda está em modo de leitura (fica bloqueada até
        // todos os titulares assinarem) e o pedido de documentos ainda não saiu.
        // Uma coluna «ainda não entregue» era, na prática, uma constante — e
        // sugeria uma falta do cliente onde a verdade é que ainda não lhe
        // pedimos nada. O estado ao vivo continua onde faz sentido: na prova de
        // consentimento do backoffice, que a gestora lê como evidência.
        return $required->map(fn ($doc) => [
            'title'    => $doc->title,
            'subtitle' => $doc->subtitle,
        ])->values()->all();
    }
}
