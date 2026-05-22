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

        // Existing uploads grouped by required-doc id + holder id
        $holderIds = $holders->pluck('id');
        $uploads = Document::whereIn('account_holder_id', $holderIds)
            ->whereNotNull('funding_required_document_id')
            ->get()
            ->groupBy(fn ($d) => $d->funding_required_document_id . ':' . ($d->account_holder_id ?? 'null'));

        $isSubmitted = $proposal->docs_submitted_at !== null;
        $isApproved = $proposal->docs_approved_at !== null;
        $wasRejected = $proposal->docs_last_rejection_at !== null;
        $canSubmit = !$isSubmitted && !$isApproved && $proposal->documentsSubmissionComplete();

        $requiredDocsPayload = $requiredDocs->map(function ($req) use ($holders, $uploads) {
            $slots = [];
            if ($req->is_per_holder) {
                foreach ($holders as $holder) {
                    $key = $req->id . ':' . $holder->id;
                    $existing = $uploads->get($key)?->first();
                    $slots[] = [
                        'holder_id'   => $holder->id,
                        'holder_name' => $holder->name,
                        'holder_label' => $holder->first_holder ? '1º Titular' : '2º Titular',
                        'uploaded'    => $existing ? [
                            'id'   => $existing->id,
                            'name' => $existing->name,
                            'uploaded_at_formatted' => $existing->created_at?->format('d-m-Y H:i'),
                        ] : null,
                    ];
                }
            } else {
                $key = $req->id . ':null';
                $existing = $uploads->get($key)?->first();
                $slots[] = [
                    'holder_id'   => null,
                    'holder_name' => null,
                    'holder_label' => null,
                    'uploaded'    => $existing ? [
                        'id'   => $existing->id,
                        'name' => $existing->name,
                        'uploaded_at_formatted' => $existing->created_at?->format('d-m-Y H:i'),
                    ] : null,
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
            'file'                 => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240', // 10MB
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
