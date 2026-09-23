<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Services\DocumentStorageService;
use Illuminate\Http\Request;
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
 * of the checklist, so the owner can never push the process to «Marketing do
 * Imóvel» with a wrong file.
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
        return Inertia::render('Public/RealEstatePropertyDocuments', [
            'state' => $open ? 'open' : 'closed',
            'token' => $docsRequest->token,
            'clientName' => $open ? $process->owner_name : null,
            'propertyLabel' => $open ? $process->resolvedHouse()?->location : null,
            'consultantName' => $open ? $process->responsibleConsultant()?->name : null,
            'documents' => $open ? $this->rowsFor($process) : [],
            'acceptedFormats' => self::UPLOAD_MIMES,
        ]);
    }

    /**
     * One file per row. Replaces the owner's previous file for that row while
     * it is still waiting or was rejected; a row the consultant already
     * accepted is closed.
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
        if ($row['document'] !== null) {
            return redirect()
                ->route('public.real-estate-property-docs.show', ['token' => $token])
                ->withErrors(['file' => 'Este documento já foi aceite pelo teu consultor.']);
        }

        $file = $request->file('file');
        $path = DocumentStorageService::storePersonalFile($file, 'real-estate-processes/' . $process->id . '/documentos-imovel');

        try {
            $old = DB::transaction(function () use ($file, $path, $process, $rowId) {
                // Only real_estate_process_id, NEVER house_id: with house_id the
                // file would fall into the public house-documents branch and be
                // readable by any real-estate agent (H1 of LF-1166).
                $document = Document::create([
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
                ]);

                return $process->propertyDocuments()
                    ->where('property_required_document_id', $rowId)
                    ->where('review_status', '!=', 'approved')
                    ->whereKeyNot($document->id)
                    ->get();
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        foreach ($old as $previous) {
            if (! DocumentStorageService::deleteDocument($previous)) {
                Log::warning('Documento do imóvel anterior (proprietário) não apagado', [
                    'process_id' => $process->id,
                    'document_id' => $previous->id,
                ]);
            }
        }

        return redirect()
            ->route('public.real-estate-property-docs.show', ['token' => $token])
            ->with('success', 'Documento enviado. O teu consultor vai confirmá-lo.');
    }

    /** The checklist as the owner sees it: title, whether required, state. */
    private function rowsFor(RealEstateProcess $process): array
    {
        return $process->propertyDocumentChecklist()
            ->filter(fn (array $row) => $row['applies_now'])
            ->map(fn (array $row) => [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'subtitle' => $row['subtitle'],
                'isRequired' => (bool) $row['is_required'],
                'state' => match (true) {
                    $row['document'] !== null => 'accepted',
                    ($row['received']['status'] ?? null) === 'pending' => 'waiting',
                    ($row['received']['status'] ?? null) === 'rejected' => 'rejected',
                    default => 'missing',
                },
                'fileName' => $row['document']['name'] ?? $row['received']['name'] ?? null,
                'rejectionNote' => ($row['received']['status'] ?? null) === 'rejected' ? $row['received']['note'] : null,
            ])
            ->values()
            ->all();
    }
}
