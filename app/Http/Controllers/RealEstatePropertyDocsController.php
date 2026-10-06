<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public page where the owner sends the property documents asked of him
 * (Ricardo, 23/09/2026) — what credit's DocumentUploadController does for its
 * clients, built like RealEstateListingContractController.
 *
 * **What arrives here does not count yet.** It is stored as review_status
 * 'pending' and waits for the consultant: only an approved file fills its row
 * of the checklist, and only «Concluir e aprovar» closes the round, so the
 * owner can never push the process to «Marketing do Imóvel» with a wrong file.
 *
 * LF-100383 — same flow as credit: several files per row, the team's files
 * listed as «Adicionado pela nossa equipa» and locked, rejections sent back in
 * one go («Devolver ao proprietário») with the grouped note on top.
 */
class RealEstatePropertyDocsController extends Controller
{
    public const UPLOAD_MIMES = 'pdf,jpg,jpeg,png';

    public const UPLOAD_MAX_KB = 16384;

    public function show(string $token): Response
    {
        $docsRequest = RealEstatePropertyDocsRequest::with('process.house')
            ->where('token', $token)
            ->firstOrFail();

        $process = $docsRequest->process;
        $open = $docsRequest->acceptsUploads();

        // A closed link shows nothing about the owner or the property: it may
        // be in the wrong inbox, and the matter is settled either way.
        $rows = $open ? $this->rowsFor($process) : [];
        $returnOpen = $open && $process->propertyDocumentsReturnOpen();

        return Inertia::render('Public/RealEstatePropertyDocuments', [
            'state' => $open ? 'open' : 'closed',
            'token' => $docsRequest->token,
            'clientName' => $open ? $process->owner_name : null,
            'propertyLabel' => $open ? $process->resolvedHouse()?->location : null,
            'consultantName' => $open ? $process->responsibleConsultant()?->name : null,
            'documents' => $rows,
            'draftCount' => collect($rows)->sum(fn ($r) => count(array_filter($r['files'], fn ($f) => $f['state'] === 'draft'))),
            // When the owner last pressed «Submeter» — the credit page's
            // «Enviámos os teus documentos em …» banner.
            'lastSubmittedAt' => $open && ($last = $process->propertyDocuments()->whereNull('created_by')->max('submitted_at'))
                ? Carbon::parse($last)->toIso8601String()
                : null,
            // Required rows that are neither accepted nor on their way — what
            // the «Ainda faltam…» confirmation counts.
            'missingRequired' => count(array_filter($rows, fn ($r) => $r['isRequired'] && in_array($r['state'], ['missing', 'rejected'], true))),
            // The consultant sent the documents back and the owner has not
            // submitted since: the grouped note on top of the page.
            'returnNote' => $returnOpen ? $process->property_docs_return_note : null,
            'returnedAt' => $returnOpen ? $process->property_docs_returned_at?->toIso8601String() : null,
            'acceptedFormats' => self::UPLOAD_MIMES,
        ]);
    }

    /**
     * Adds a file to a row (several files per row, as in credit): a row that
     * already has an accepted or a team file still takes more — the owner may
     * have a newer certidão.
     *
     * «Enviar outro» on a row sent back to him replaces what was turned down:
     * his own rejected files on that row, already returned to him, go (credit's
     * «Remover e enviar outro»; Ricardo, 28/09/2026). Team files and accepted
     * files never do.
     */
    public function upload(Request $request, string $token)
    {
        $docsRequest = RealEstatePropertyDocsRequest::with('process')
            ->where('token', $token)
            ->firstOrFail();

        if (! $docsRequest->acceptsUploads()) {
            abort(404);
        }

        $validated = $request->validate([
            'property_required_document_id' => 'required|integer',
            'file' => 'required|file|mimes:' . self::UPLOAD_MIMES . '|max:' . self::UPLOAD_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do documento.',
            'file.mimes' => 'O documento tem de ser um PDF ou uma fotografia (JPG ou PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $process = $docsRequest->process;
        $rowId = (int) $validated['property_required_document_id'];

        // The row must be one this owner is being asked for right now — not
        // any id of any checklist (the same care as the consultant's upload).
        $row = $process->propertyDocumentChecklist()
            ->first(fn (array $r) => $r['applies_now'] && (int) $r['id'] === $rowId);
        if (! $row) {
            abort(404);
        }

        $file = $request->file('file');
        $path = DocumentStorageService::storePersonalFile($file, 'real-estate-processes/' . $process->id . '/documentos-imovel');

        try {
            $replaced = DB::transaction(function () use ($file, $path, $process, $rowId) {
                // Only real_estate_process_id, NEVER house_id: with house_id the
                // file would fall into the public house-documents branch and be
                // readable by any real-estate agent (H1 of LF-1166).
                Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
                    'real_estate_process_id' => $process->id,
                    'property_required_document_id' => $rowId,
                    'created_by' => null, // the owner, who has no account
                    'review_status' => 'pending',
                    // A draft until he presses «Submeter documentos» — the
                    // consultant does not see it before that (as in credit).
                    'submitted_at' => null,
                ]);

                // Only rejections he was told about: one not returned yet still
                // reads «a aguardar validação» to him and stays for the consultant.
                return $process->propertyDocuments()
                    ->where('property_required_document_id', $rowId)
                    ->whereNull('created_by')
                    ->where('review_status', 'rejected')
                    ->when($process->property_docs_returned_at, fn ($q, $at) => $q->where('reviewed_at', '<=', $at), fn ($q) => $q->whereRaw('1 = 0'))
                    ->get();
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        foreach ($replaced as $old) {
            if (! DocumentStorageService::deleteDocument($old)) {
                Log::warning('Documento rejeitado (proprietário) não apagado ao enviar outro', [
                    'process_id' => $process->id,
                    'document_id' => $old->id,
                ]);
            }
        }

        return redirect()
            ->route('public.real-estate-property-docs.show', ['token' => $token])
            ->with('success', 'Documento carregado. Quando tiveres os que queres enviar, carrega em «Submeter documentos».');
    }

    /**
     * The owner removes one of HIS files the consultant has not accepted — a
     * draft, one still waiting, or one sent back. Never a team file, never an
     * accepted one (credit's deleteUpload rules).
     */
    public function delete(string $token, $documentId)
    {
        $docsRequest = RealEstatePropertyDocsRequest::with('process')
            ->where('token', $token)
            ->firstOrFail();

        if (! $docsRequest->acceptsUploads()) {
            abort(404);
        }

        $document = $docsRequest->process->propertyDocuments()
            ->whereKey($documentId)
            ->whereNull('created_by')
            ->where('review_status', '!=', 'approved')
            ->first();

        if (! $document) {
            return redirect()
                ->route('public.real-estate-property-docs.show', ['token' => $token])
                ->withErrors(['file' => 'Este documento não pode ser removido.']);
        }

        if (! DocumentStorageService::deleteDocument($document)) {
            Log::warning('Documento do imóvel (proprietário) não apagado', [
                'process_id' => $docsRequest->real_estate_process_id,
                'document_id' => $document->id,
            ]);
        }

        return redirect()
            ->route('public.real-estate-property-docs.show', ['token' => $token])
            ->with('success', 'Documento removido.');
    }

    /**
     * «Submeter documentos»: publishes the owner's drafts for validation and
     * tells the consultant once — credit's submitForReview, for the property.
     * Partial submissions are fine: a certidão can take days, and the
     * consultant can start on what arrived.
     */
    public function submit(string $token)
    {
        $docsRequest = RealEstatePropertyDocsRequest::with('process')
            ->where('token', $token)
            ->firstOrFail();

        if (! $docsRequest->acceptsUploads()) {
            abort(404);
        }

        $process = $docsRequest->process;
        $drafts = $process->propertyDocuments()
            ->whereNull('created_by')
            ->whereNull('submitted_at')
            ->where('review_status', 'pending')
            ->with('propertyRequiredDocument')
            ->get();

        if ($drafts->isEmpty()) {
            return redirect()
                ->route('public.real-estate-property-docs.show', ['token' => $token])
                ->withErrors(['submit' => 'Não há documentos novos para submeter. Carrega pelo menos 1 documento.']);
        }

        Document::whereKey($drafts->modelKeys())->update(['submitted_at' => now()]);

        $process = $process->fresh();
        try {
            EmailNotificationService::send('real_estate_property_documents_submitted', [
                'client_name' => $process->owner_name,
                'process_number' => $process->number,
                'property_label' => $process->resolvedHouse()?->location,
                'submitted' => $drafts->map(fn (Document $d) => $d->propertyRequiredDocument?->title ?? $d->name)->values()->all(),
                'still_missing' => array_column(array_filter(
                    $process->propertyDocumentsOwedByOwner(),
                    fn ($d) => $d['is_required']
                ), 'title'),
                'detail_url' => route('real-estate.process.detail', ['id' => $process->id]),
            ], $process);
        } catch (\Throwable $e) {
            // The submission stands even if the notice fails: the detail page
            // shows what is waiting.
            Log::warning('real_estate_property_documents_submitted não enviado', ['process_id' => $process->id, 'error' => $e->getMessage()]);
        }

        return redirect()
            ->route('public.real-estate-property-docs.show', ['token' => $token])
            ->with('success', $drafts->count() === 1
                ? 'Documento submetido. O teu consultor foi avisado e vai confirmá-lo.'
                : 'Documentos submetidos. O teu consultor foi avisado e vai confirmá-los.');
    }

    /**
     * The checklist as the owner sees it: title, whether required, the row's
     * state and every file on it. The team's files are listed as «team» and
     * cannot be removed; a rejection the consultant has not sent back yet
     * still reads «waiting» — the owner hears about it on «Devolver», in one go.
     */
    private function rowsFor(RealEstateProcess $process): array
    {
        return $process->propertyDocumentChecklist()
            ->filter(fn (array $row) => $row['applies_now'])
            ->map(function (array $row) {
                $files = collect($row['files'])->map(function (array $f) use ($row) {
                    $state = match (true) {
                        $f['staff_upload'] => 'team',
                        $f['status'] === 'approved' => 'accepted',
                        ! $f['submitted'] => 'draft',
                        // The row is already accepted: this extra file was not
                        // needed — nothing for him to do (Ricardo, 28/09/2026).
                        $f['status'] === 'rejected' && $row['document'] !== null => 'not_needed',
                        $f['status'] === 'rejected' && $row['rejected_open_count'] === 0 => 'rejected',
                        default => 'waiting',
                    };

                    return [
                        'id' => $f['id'],
                        'name' => $f['name'],
                        'state' => $state,
                        'note' => in_array($state, ['rejected', 'not_needed'], true) ? ($f['note'] ?: null) : null,
                        'canRemove' => in_array($state, ['draft', 'waiting', 'rejected', 'not_needed'], true),
                    ];
                })->values()->all();

                return [
                    'id' => (int) $row['id'],
                    'title' => $row['title'],
                    'subtitle' => $row['subtitle'],
                    'isRequired' => (bool) $row['is_required'],
                    'state' => match (true) {
                        $row['document'] !== null => 'accepted',
                        $row['draft_count'] > 0 => 'draft',
                        $row['pending_count'] > 0 || $row['rejected_open_count'] > 0 => 'waiting',
                        $row['rejected_note'] !== null => 'rejected',
                        default => 'missing',
                    },
                    'rejectionNote' => $row['rejected_note'],
                    'files' => $files,
                ];
            })
            ->values()
            ->all();
    }
}
