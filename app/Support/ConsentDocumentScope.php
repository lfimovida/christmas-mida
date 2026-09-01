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
     * @return array<int, array{title: string, subtitle: ?string, delivered: bool}>
     */
    public static function forProposal(?Proposal $proposal): array
    {
        if (!$proposal) {
            return [];
        }

        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type ?? '';

        $required = FundingRequiredDocument::forType($financingType)->get();
        if ($required->isEmpty()) {
            $required = FundingRequiredDocument::forType('Crédito Pessoal')->get();
        }

        if ($required->isEmpty()) {
            return [];
        }

        // Which slots already have a file. Purged uploads (an RGPD withdrawal
        // erases the files) must not count as delivered — the scope would claim
        // we still hold a document we deleted.
        $delivered = $proposal->uploadedRequiredDocumentsQuery()
            ->whereNull('purged_at')
            ->pluck('funding_required_document_id')
            ->unique()
            ->flip();

        return $required->map(fn ($doc) => [
            'title'     => $doc->title,
            'subtitle'  => $doc->subtitle,
            'delivered' => $delivered->has($doc->id),
        ])->values()->all();
    }
}
