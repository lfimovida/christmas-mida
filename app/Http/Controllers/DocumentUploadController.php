<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Services\FundingDocumentRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class DocumentUploadController extends Controller
{
    /**
     * Public page where the client uploads requested documents.
     * Authenticated by the unique token in the URL.
     */
    public function show(string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        $proposal->loadProposalDetails();

        $details = $proposal->proposalDetails;
        if (!$details) {
            abort(404);
        }

        $firstHolder = $details->accountHolders()->where('first_holder', true)->first()
            ?? $details->accountHolders()->first();
        $secondHolder = $details->accountHolders()->where('first_holder', false)->first();
        $holders = collect([$firstHolder, $secondHolder])->filter()->values();

        $financingType = $details->financing_type ?? '';
        $requiredDocs = FundingRequiredDocument::forType($financingType)->get();

        // Fallback: legacy or partially-filled proposals can reach this page
        // without a financing_type set, which would yield zero slots and leave
        // the client staring at an empty page. Default to "Crédito Pessoal"
        // (which all four seeded types share in v1) so the upload UI is always
        // usable. Staff can correct the financing_type on the detail page.
        if ($requiredDocs->isEmpty()) {
            $requiredDocs = FundingRequiredDocument::forType('Crédito Pessoal')->get();
            if (empty($financingType)) {
                $financingType = 'Análise de Crédito';
            }
        }

        // Existing uploads grouped by required-doc id + holder id. Includes
        // shared (non-per-holder) docs, which have a null account_holder_id.
        $holderIds = $holders->pluck('id');
        $uploads = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->get()
            ->groupBy(fn ($d) => $d->funding_required_document_id . ':' . ($d->account_holder_id ?? 'null'));

        // Identity documents collected at proposal creation, stored as sensitive
        // identity docs not linked to a required-doc slot. The type the consultant
        // chose (cc / passport / titulo_residencia / other) is recorded in
        // identity_document_type. ONLY a Cartão de Cidadão pre-fills the CC slot.
        // If the client used another identity document, the CC requirement is NOT
        // satisfied — the slot stays open so the client uploads the actual CC.
        // (Legacy docs predate identity_document_type and were always CC → null = cc.)
        $identityDocs = Document::whereIn('account_holder_id', $holderIds)
            ->where('document_type', 'cc')
            ->where('is_sensitive', true)
            ->get()
            ->groupBy('account_holder_id');
        $ccOnFileByHolder = $holderIds->mapWithKeys(function ($hid) use ($identityDocs) {
            $docs = $identityDocs->get($hid) ?? collect();
            $hasCC = $docs->contains(fn ($d) => in_array($d->identity_document_type, ['cc', null], true));
            return [$hid => $hasCC];
        })->all();

        $isSubmitted = $proposal->docs_submitted_at !== null;
        $isApproved = $proposal->docs_approved_at !== null;
        $wasRejected = $proposal->docs_last_rejection_at !== null;
        $canSubmit = !$isSubmitted && !$isApproved && $proposal->documentsSubmissionComplete();

        // Map a collection of uploaded docs for one slot into the payload shape.
        $mapUploads = fn ($docs) => ($docs ?? collect())->map(fn ($d) => [
            'id'   => $d->id,
            'name' => $d->name,
            'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
        ])->values()->all();

        $requiredDocsPayload = $requiredDocs->map(function ($req) use ($holders, $uploads, $ccOnFileByHolder, $mapUploads) {
            $isIdentityReq = $req->title === 'Cartão de Cidadão';
            $slots = [];
            if ($req->is_per_holder) {
                foreach ($holders as $holder) {
                    $key = $req->id . ':' . $holder->id;
                    $uploaded = $mapUploads($uploads->get($key));
                    // Pre-fill only when the client gave a Cartão de Cidadão at
                    // creation. Other identity docs do NOT count — slot stays open.
                    $onFileLabel = ($isIdentityReq && empty($uploaded) && ($ccOnFileByHolder[$holder->id] ?? false)) ? 'Cartão de Cidadão' : null;
                    $slots[] = [
                        'holder_id'   => $holder->id,
                        'holder_name' => $holder->name,
                        'holder_label' => $holder->first_holder ? '1º Titular' : '2º Titular',
                        'uploaded'    => $uploaded,
                        'on_file'     => $onFileLabel ? ['type_label' => $onFileLabel] : null,
                    ];
                }
            } else {
                $key = $req->id . ':null';
                $slots[] = [
                    'holder_id'   => null,
                    'holder_name' => null,
                    'holder_label' => null,
                    'uploaded'    => $mapUploads($uploads->get($key)),
                    'on_file'     => null,
                ];
            }

            return [
                'id'            => $req->id,
                'order'         => $req->order,
                'title'         => $req->title,
                'subtitle'      => $req->subtitle,
                'is_required'   => $req->is_required,
                'is_per_holder' => $req->is_per_holder,
                'slots'         => $slots,
            ];
        });

        return Inertia::render('Public/DocumentsRequest', [
            'token'          => $token,
            'financingType'  => $financingType,
            'isSubmitted'    => $isSubmitted,
            'isApproved'     => $isApproved,
            'wasRejected'    => $wasRejected,
            'canSubmit'      => $canSubmit,
            'submittedAtFormatted' => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
            'approvedAtFormatted'  => $proposal->docs_approved_at?->format('d-m-Y H:i'),
            'rejectionNote'        => $proposal->docs_last_rejection_note,
            'rejectedAtFormatted'  => $proposal->docs_last_rejection_at?->format('d-m-Y H:i'),
            'firstHolder'    => $firstHolder ? [
                'id'   => $firstHolder->id,
                'name' => $firstHolder->name,
            ] : null,
            'hasSecondHolder' => $secondHolder !== null,
            'requiredDocuments' => $requiredDocsPayload,
        ]);
    }

    /**
     * Handle a single file upload for one required-doc slot.
     */
    public function upload(Request $request, string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();

        if ($proposal->docs_submitted_at !== null) {
            return back()->withErrors(['file' => 'A documentação já foi submetida e está em validação. Não é possível alterar.']);
        }
        if ($proposal->docs_approved_at !== null) {
            return back()->withErrors(['file' => 'A documentação já foi aprovada. Não é possível alterar.']);
        }

        $validated = $request->validate([
            'required_document_id' => 'required|integer|exists:funding_required_documents,id',
            'account_holder_id'    => 'nullable|integer|exists:account_holders,id',
            'file'                 => 'required|file|mimes:pdf,jpg,jpeg,png|max:16384', // 16MB
        ], [
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
        ]);

        $requiredDoc = FundingRequiredDocument::findOrFail($validated['required_document_id']);

        try {
            FundingDocumentRequestService::storeUploadedDocument(
                $request->file('file'),
                $proposal,
                $requiredDoc,
                $validated['account_holder_id'] ?? null
            );
        } catch (\Throwable $e) {
            Log::error('Failed to store funding document upload', [
                'proposal_id'  => $proposal->id,
                'required_doc' => $requiredDoc->id,
                'error'        => $e->getMessage(),
            ]);
            return back()->withErrors(['file' => 'Falha ao guardar o ficheiro. Tenta novamente.']);
        }

        // Note: no auto-submit. The client must explicitly click "Submeter
        // documentos" via submit() below — that's what triggers staff review.
        return back();
    }

    /**
     * Remove one of the files the client uploaded into a slot. Only allowed
     * while the documentation hasn't been submitted/approved, and only for
     * funding-required documents belonging to this proposal.
     */
    public function deleteUpload(Request $request, string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();

        if ($proposal->docs_submitted_at !== null) {
            return back()->withErrors(['file' => 'A documentação já foi submetida e está em validação. Não é possível alterar.']);
        }
        if ($proposal->docs_approved_at !== null) {
            return back()->withErrors(['file' => 'A documentação já foi aprovada. Não é possível alterar.']);
        }

        $validated = $request->validate([
            'document_id' => 'required|integer|exists:documents,id',
        ]);

        $document = Document::where('id', $validated['document_id'])
            ->where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->first();

        if (!$document) {
            return back()->withErrors(['file' => 'Documento não encontrado.']);
        }

        if ($document->path && \Illuminate\Support\Facades\Storage::disk('private')->exists($document->path)) {
            \Illuminate\Support\Facades\Storage::disk('private')->delete($document->path);
        }
        $document->delete();

        return back();
    }

    /**
     * Client explicitly submits the documentation for staff validation.
     * Validates that every required slot is filled, then hands off to the
     * service which records the submission timestamp and notifies staff.
     */
    public function submit(string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();

        if ($proposal->docs_approved_at) {
            return back()->withErrors(['submit' => 'A documentação já foi aprovada.']);
        }
        if ($proposal->docs_submitted_at) {
            return back()->withErrors(['submit' => 'A documentação já foi submetida e está em validação.']);
        }
        if (!$proposal->documentsSubmissionComplete()) {
            return back()->withErrors(['submit' => 'Faltam documentos obrigatórios. Carrega todos os documentos antes de submeter.']);
        }

        FundingDocumentRequestService::submitForReview($proposal);

        return back();
    }
}
