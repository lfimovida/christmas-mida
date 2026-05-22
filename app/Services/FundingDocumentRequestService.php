<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FundingDocumentRequestService
{
    /**
     * Dispatch the docs-request email to the 1st holder and transition the
     * proposal to "Documentos requisitados". Best-effort: a send failure does
     * NOT block the stage transition — it just sets the `docs_request_send_failed`
     * flag so the consultant can resend from the proposal detail UI.
     */
    public static function dispatch(Proposal $proposal): bool
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (!$details) {
            Log::warning('Cannot dispatch docs request — no proposalDetails', ['proposal_id' => $proposal->id]);
            return false;
        }

        $firstHolder = $details->accountHolders()->where('first_holder', true)->first()
            ?? $details->accountHolders()->first();

        if (!$firstHolder) {
            Log::warning('Cannot dispatch docs request — no account holder', ['proposal_id' => $proposal->id]);
            return false;
        }

        $secondHolder = $details->accountHolders()
            ->where('first_holder', false)
            ->first();

        // Generate or reuse the upload token (idempotent — a resend uses the same URL).
        if (empty($proposal->docs_request_token)) {
            $proposal->docs_request_token = self::generateUniqueToken();
        }
        $proposal->docs_request_sent_at = now();
        $proposal->stage = 'Documentos requisitados';

        $documents = FundingRequiredDocument::forType($details->financing_type ?? '')->get();
        // Same fallback as the public page — if the proposal has no
        // financing_type (legacy / partially-filled), fall back to the
        // baseline "Crédito Pessoal" doc list so the email isn't sent empty.
        if ($documents->isEmpty()) {
            $documents = FundingRequiredDocument::forType('Crédito Pessoal')->get();
        }

        $emailSent = false;
        if (filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            $emailSent = EmailNotificationService::send(
                'funding_documents_request',
                [
                    'client_name'        => $firstHolder->name,
                    'second_holder_name' => $secondHolder?->name,
                    'has_second_holder'  => $secondHolder !== null,
                    'financing_type'     => $details->financing_type,
                    'proposal_id'        => $proposal->id,
                    'upload_url'         => route('public.docs.show', ['token' => $proposal->docs_request_token]),
                    'documents'          => $documents->map(fn ($d) => [
                        'title'    => $d->title,
                        'subtitle' => $d->subtitle,
                    ])->toArray(),
                ],
                $proposal,
                $firstHolder->email
            );
        }

        $proposal->docs_request_send_failed = !$emailSent;
        $proposal->save();

        // Audit the RGPD-complete milestone in ProposalStatusHistory. We
        // deliberately don't write "RGPD Submetido" to the stage column (it
        // would be overwritten by the line above), so the history table is the
        // single source of truth for "all holders accepted RGPD".
        try {
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $proposal->creator_id,
                'description'        => 'Todos os titulares aceitaram o RGPD; pedido de documentos enviado.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write RGPD-complete history entry', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        if (!$emailSent) {
            Log::warning('Docs request email NOT sent — flag raised, stage still advanced', [
                'proposal_id' => $proposal->id,
            ]);
        }

        // Notify creator about the consolidated transition (RGPD Submetido → Documentos requisitados),
        // collapsing two stage notifications into one for inbox sanity.
        try {
            $creator = $proposal->creator;
            if ($creator) {
                $creator->notify(new \App\Notifications\FundingStageChangedNotification([
                    'old_stage'       => 'RGPD enviado',
                    'new_stage'       => 'Documentos requisitados',
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number ?? null,
                    'client_name'     => $firstHolder->name,
                ], $proposal));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to notify creator of Documentos requisitados stage', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return $emailSent;
    }

    /**
     * Store an uploaded file for a specific required-doc slot, replacing any
     * existing upload for that (holder, slot) combination.
     */
    public static function storeUploadedDocument(
        UploadedFile $file,
        Proposal $proposal,
        FundingRequiredDocument $requiredDoc,
        ?int $accountHolderId
    ): Document {
        $timestamp = now()->format('YmdHis');
        $safeTitle = Str::slug($requiredDoc->title);
        $holderSegment = $accountHolderId ? "holder_{$accountHolderId}" : 'shared';
        $filename = "{$safeTitle}_{$timestamp}." . strtolower($file->getClientOriginalExtension());
        $path = "proposals/{$proposal->id}/required_documents/{$holderSegment}/req_{$requiredDoc->id}/{$filename}";

        $fileContents = file_get_contents($file->getRealPath());
        $encryptedContents = Crypt::encrypt($fileContents);

        // Remove the previous upload for the same slot+holder (re-upload until "Documentos Submetidos").
        $previous = Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $requiredDoc->id)
            ->where('account_holder_id', $accountHolderId)
            ->get();
        foreach ($previous as $oldDoc) {
            if ($oldDoc->path && Storage::disk('private')->exists($oldDoc->path)) {
                Storage::disk('private')->delete($oldDoc->path);
            }
            $oldDoc->delete();
        }

        Storage::disk('private')->put($path, $encryptedContents);
        $fullPath = Storage::disk('private')->path($path);
        @chmod($fullPath, 0600);

        return Document::create([
            'name'                          => $file->getClientOriginalName(),
            'path'                          => $path,
            'size'                          => $file->getSize(),
            'url'                           => null,
            'proposal_id'                   => $proposal->id,
            'account_holder_id'             => $accountHolderId,
            'funding_required_document_id'  => $requiredDoc->id,
            'document_type'                 => 'funding_required',
            'is_sensitive'                  => true,
            'encrypted'                     => true,
        ]);
    }

    /**
     * Client explicitly clicked "Submeter documentos" on the public page.
     * Sets docs_submitted_at and notifies staff to review.
     *
     * Note: stage stays at "Documentos requisitados" — only staff approval
     * moves it to "Documentos Submetidos" (see approve()).
     */
    public static function submitForReview(Proposal $proposal): bool
    {
        if ($proposal->docs_submitted_at) {
            return true; // already submitted
        }

        if (!$proposal->documentsSubmissionComplete()) {
            return false;
        }

        DB::transaction(function () use ($proposal) {
            $proposal->docs_submitted_at = now();
            $proposal->save();
        });

        try {
            $proposal->loadProposalDetails();
            $details = $proposal->proposalDetails;
            $firstHolder = $details?->accountHolders()->where('first_holder', true)->first();
            $documentsCount = Document::whereIn('account_holder_id', $details?->accountHolders()->pluck('id') ?? [])
                ->whereNotNull('funding_required_document_id')
                ->count();

            EmailNotificationService::send(
                'funding_documents_submitted',
                [
                    'proposal_id'             => $proposal->id,
                    'client_name'             => $firstHolder?->name,
                    'financing_type'          => $details?->financing_type,
                    'submitted_at_formatted'  => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
                    'documents_count'         => $documentsCount,
                    'proposal_detail_url'     => url("/processos/detalhe/{$proposal->id}"),
                ],
                $proposal,
                null,
                null
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_documents_submitted notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return true;
    }

    /**
     * Staff approved the submitted documentation. Closes the validation cycle:
     * stage moves to "Documentos Submetidos", a positive notification fires to
     * the client. Clears any previous rejection state.
     */
    public static function approve(Proposal $proposal, ?\App\Models\User $approver = null): bool
    {
        if (!$proposal->docs_submitted_at) {
            return false; // client hasn't submitted yet — nothing to approve
        }
        if ($proposal->docs_approved_at) {
            return true; // already approved (idempotent)
        }

        DB::transaction(function () use ($proposal) {
            $proposal->docs_approved_at = now();
            $proposal->stage = 'Documentos Submetidos';
            $proposal->save();
        });

        try {
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $approver?->id ?? $proposal->creator_id,
                'description'        => 'Documentação aprovada pela equipa de crédito.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write docs approval history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // Notify client (positive close-loop).
        try {
            $proposal->loadProposalDetails();
            $details = $proposal->proposalDetails;
            $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                ?? $details?->accountHolders()->first();
            if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                EmailNotificationService::send(
                    'funding_documents_approved',
                    [
                        'client_name'           => $firstHolder->name,
                        'proposal_id'           => $proposal->id,
                        'financing_type'        => $details?->financing_type,
                        'approved_at_formatted' => $proposal->docs_approved_at?->format('d-m-Y H:i'),
                    ],
                    $proposal,
                    $firstHolder->email
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_documents_approved notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return true;
    }

    /**
     * Staff rejected the submitted documentation with a note. The note is
     * forwarded to the client by email, the upload page becomes editable
     * again, and the proposal stays in "Documentos requisitados" so the
     * client can fix the flagged items and re-submit.
     */
    public static function reject(Proposal $proposal, \App\Models\User $rejecter, string $note): bool
    {
        if (!$proposal->docs_submitted_at) {
            return false; // nothing to reject
        }
        if ($proposal->docs_approved_at) {
            return false; // already approved — can't reject anymore
        }

        DB::transaction(function () use ($proposal, $rejecter, $note) {
            $proposal->docs_submitted_at = null; // reopens upload page for the client
            $proposal->docs_last_rejection_at = now();
            $proposal->docs_last_rejection_note = $note;
            $proposal->docs_last_rejection_by_user_id = $rejecter->id;
            $proposal->save();
        });

        try {
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $rejecter->id,
                'description'        => 'Documentação rejeitada. Nota: ' . $note,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write docs rejection history', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // Notify client with the rejection note.
        try {
            $proposal->loadProposalDetails();
            $details = $proposal->proposalDetails;
            $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                ?? $details?->accountHolders()->first();
            if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                EmailNotificationService::send(
                    'funding_documents_rejected',
                    [
                        'client_name'           => $firstHolder->name,
                        'proposal_id'           => $proposal->id,
                        'financing_type'        => $details?->financing_type,
                        'rejection_note'        => $note,
                        'rejected_at_formatted' => $proposal->docs_last_rejection_at?->format('d-m-Y H:i'),
                        'upload_url'            => route('public.docs.show', ['token' => $proposal->docs_request_token]),
                    ],
                    $proposal,
                    $firstHolder->email
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_documents_rejected notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return true;
    }

    private static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (Proposal::where('docs_request_token', $token)->exists());

        return $token;
    }
}
