<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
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
                    'rgpd_withdraw_url'  => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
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
            // Encaminha pela gestão central de Definições de Email: o serviço
            // resolve o criador (creator_id) e outros destinatários configurados
            // e respeita o toggle is_enabled do tipo 'funding_stage_changed'.
            EmailNotificationService::send('funding_stage_changed', [
                'old_stage'       => 'RGPD enviado',
                'new_stage'       => 'Documentos requisitados',
                'proposal_id'     => $proposal->id,
                'proposal_number' => $proposal->number ?? null,
                'client_name'     => $firstHolder->name,
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('Failed to notify creator of Documentos requisitados stage', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return $emailSent;
    }

    /**
     * Store an uploaded file for a specific required-doc slot. A slot can hold
     * several files — each upload adds a new document; the client removes
     * individual files via the public delete endpoint.
     */
    public static function storeUploadedDocument(
        UploadedFile $file,
        Proposal $proposal,
        FundingRequiredDocument $requiredDoc,
        ?int $accountHolderId,
        ?string $ccSide = null
    ): Document {
        // Unique suffix so several files in the same slot (uploaded within the
        // same second) don't collide on the storage path.
        $timestamp = now()->format('YmdHis');
        $safeTitle = Str::slug($requiredDoc->title);
        $holderSegment = $accountHolderId ? "holder_{$accountHolderId}" : 'shared';
        $filename = "{$safeTitle}_{$timestamp}_" . uniqid() . "." . strtolower($file->getClientOriginalExtension());
        $path = "proposals/{$proposal->id}/required_documents/{$holderSegment}/req_{$requiredDoc->id}/{$filename}";

        $fileContents = file_get_contents($file->getRealPath());
        $encryptedContents = Crypt::encrypt($fileContents);

        // The private disk is configured with 'throw' => false, so a failed
        // write comes back as a plain false instead of an exception (Laravel
        // swallows UnableToWriteFile / UnableToSetVisibility there; only
        // directory-creation failures still surface on their own). Ignoring
        // that return is how a Document row could be created for a file that
        // never reached disk — the slot then showed a name and a timestamp,
        // "Submeter" unlocked, ccRequirementMet() counted the phantom row so the
        // mandatory Cartão de Cidadão gate passed, staff were told the client
        // had submitted everything, and the GC opening the file got a 404.
        if (Storage::disk('private')->put($path, $encryptedContents) === false) {
            throw new \RuntimeException("Failed to write funding document to the private disk at {$path}");
        }

        // The chmod stops being silenced, but deliberately does NOT fail the
        // upload. By this point the bytes are on disk and the document is real:
        // refusing it would delete a stored file and tell the client his upload
        // failed, which is the same kind of untruth this fix exists to remove.
        // The 0600 is defence in depth here — the contents are encrypted and the
        // disk is outside the web root — so a filesystem that cannot apply it
        // deserves a visible log, not a broken upload path.
        $fullPath = Storage::disk('private')->path($path);
        if (!@chmod($fullPath, 0600)) {
            Log::warning('Stored funding document but could not restrict its permissions to 0600', [
                'proposal_id' => $proposal->id,
                'path'        => $path,
            ]);
        }

        return Document::create([
            'name'                          => $file->getClientOriginalName(),
            'path'                          => $path,
            'size'                          => $file->getSize(),
            'url'                           => null,
            'proposal_id'                   => $proposal->id,
            'account_holder_id'             => $accountHolderId,
            'funding_required_document_id'  => $requiredDoc->id,
            'document_type'                 => 'funding_required',
            'document_side'                 => $ccSide, // 'front'/'back' for the CC slot
            'is_sensitive'                  => true,
            'encrypted'                     => true,
        ]);
    }

    /**
     * Client explicitly clicked "Submeter documentos" on the public page.
     * Sets docs_submitted_at, advances the proposal to "Documentos em validação"
     * (so it's visible as pending review to the credit team) and notifies staff.
     */
    public static function submitForReview(Proposal $proposal): bool
    {
        if ($proposal->docs_approved_at) {
            return true; // already approved — nothing to do (idempotent)
        }

        // Re-submission: the client reopened the link, added more documents and
        // submitted again. Keep the process in validation and re-notify the GC.
        $isResubmission = $proposal->docs_submitted_at !== null;

        // Publish (stage → submitted) every upload added since the last
        // submission. Until this runs they stay invisible to the credit team.
        $publishedCount = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->whereNull('submitted_at')
            ->update(['submitted_at' => now()]);

        // Count what the staff will now see (submitted uploads + CC on file).
        $summary = $proposal->fundingDocumentSlotSummary(true);
        if ($summary['filled'] < 1) {
            return false; // nothing to validate yet
        }
        // Re-submit with nothing new — no-op. This is NOT the LF-100088 case:
        // there, the client answers a devolution, and reject() has already
        // nulled docs_submitted_at, so $isResubmission is false and the run
        // takes the main path below (stage back to validation, history line,
        // GC notified). Reaching here means a submission is still on file and
        // nothing was added, which the controller refuses before calling us.
        if ($isResubmission && $publishedCount === 0) {
            return false;
        }

        DB::transaction(function () use ($proposal, $summary, $isResubmission) {
            $proposal->docs_submitted_at = now();
            $proposal->stage = 'Documentos em validação';
            $proposal->save();

            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $proposal->creator_id,
                'description'        => $isResubmission
                    ? "Cliente adicionou mais documentos ({$summary['filled']}/{$summary['total']}) — aguarda validação."
                    : "Cliente submeteu documentação ({$summary['filled']}/{$summary['total']}) — aguarda validação.",
            ]);
        });

        try {
            $proposal->loadProposalDetails();
            $details = $proposal->proposalDetails;
            $firstHolder = $details?->accountHolders()->where('first_holder', true)->first();

            EmailNotificationService::send(
                'funding_documents_submitted',
                [
                    'proposal_id'             => $proposal->id,
                    'proposal_number'         => $proposal->number,
                    'client_name'             => $firstHolder?->name,
                    'financing_type'          => $details?->financing_type,
                    'submitted_at_formatted'  => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
                    'documents_count'         => $summary['filled'],
                    'documents_total'         => $summary['total'],
                    'is_resubmission'         => $isResubmission,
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
     * stage moves to "Documentos Aprovados", a positive notification fires to
     * the client. Clears any previous rejection state.
     *
     * The return value only says whether the state change happened. Whether the
     * client actually received the email is a separate outcome and comes back in
     * $clientNotified — the address can fail validation, or the send can throw,
     * without any of that stopping the approval. Callers that put a message on
     * screen must read $clientNotified before claiming the client was told.
     */
    public static function approve(Proposal $proposal, ?\App\Models\User $approver = null, ?bool &$clientNotified = null): bool
    {
        $clientNotified = false;

        if (!$proposal->docs_submitted_at) {
            return false; // client hasn't submitted yet — nothing to approve
        }
        if ($proposal->docs_approved_at) {
            return true; // already approved (idempotent)
        }

        DB::transaction(function () use ($proposal) {
            $proposal->docs_approved_at = now();
            $proposal->stage = 'Documentos Aprovados';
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
                        'proposal_number'       => $proposal->number,
                        'financing_type'        => $details?->financing_type,
                        'approved_at_formatted' => $proposal->docs_approved_at?->format('d-m-Y H:i'),
                        'rgpd_withdraw_url'     => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
                    ],
                    $proposal,
                    $firstHolder->email
                );
                $clientNotified = true;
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
     * again, and the proposal rolls back to "Documentos requisitados" so the
     * client can fix the flagged items and re-submit.
     *
     * The return value only says whether the state change happened. Whether the
     * note actually reached the client is a separate outcome and comes back in
     * $clientNotified: notifyRejection() gives up silently when the first
     * holder's address does not validate. That distinction matters more here
     * than anywhere else in the flow — the rejection restarts the 30-day window
     * and re-arms auto-cancellation, so a client who never got the note is on a
     * cancellation clock he cannot see. Callers that put a message on screen
     * must read $clientNotified before claiming the client was told.
     */
    public static function reject(Proposal $proposal, \App\Models\User $rejecter, string $note, ?bool &$clientNotified = null): bool
    {
        $clientNotified = false;

        if (!$proposal->docs_submitted_at) {
            return false; // nothing to reject
        }
        if ($proposal->docs_approved_at) {
            return false; // already approved — can't reject anymore
        }

        DB::transaction(function () use ($proposal, $rejecter, $note) {
            $proposal->docs_submitted_at = null; // reopens upload page for the client
            // "Devolver ao cliente" restarts the 30-day docs window: the
            // client gets a fresh full deadline (and fresh reminder schedule —
            // the reminder dedupe keys are anchored on this timestamp's date).
            $proposal->docs_request_sent_at = now();
            $proposal->docs_last_rejection_at = now();
            $proposal->docs_last_rejection_note = $note;
            $proposal->docs_last_rejection_by_user_id = $rejecter->id;
            $proposal->stage = 'Documentos requisitados';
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

        $clientNotified = self::notifyRejection($proposal, $note);

        return true;
    }

    /**
     * Send (or re-send) the "documentação devolvida" emails: the note to the
     * client and an internal copy to the consultor. Split out of reject() so the
     * credit team can put the same message back in the client's inbox without
     * touching the proposal state — the client loses emails, and the notes are
     * the only thing telling them what to fix.
     */
    public static function notifyRejection(Proposal $proposal, string $note): bool
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
            ?? $details?->accountHolders()->first();

        $sharedPayload = [
            'client_name'           => $firstHolder?->name,
            'proposal_id'           => $proposal->id,
            'proposal_number'       => $proposal->number,
            'financing_type'        => $details?->financing_type,
            'rejection_note'        => $note,
            'rejected_at_formatted' => $proposal->docs_last_rejection_at?->format('d-m-Y H:i'),
        ];

        $sentToClient = false;

        try {
            if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                EmailNotificationService::send(
                    'funding_documents_rejected',
                    $sharedPayload + [
                        'upload_url'        => route('public.docs.show', ['token' => $proposal->docs_request_token]),
                        'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
                    ],
                    $proposal,
                    $firstHolder->email
                );
                $sentToClient = true;
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_documents_rejected notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // Internal copy for the consultor. Recipient resolved via creator_id
        // by EmailNotificationService — admin can disable this in the settings.
        try {
            EmailNotificationService::send(
                'funding_documents_rejected_consultant',
                $sharedPayload + [
                    'proposal_detail_url' => url("/processos/detalhe/{$proposal->id}"),
                ],
                $proposal
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_documents_rejected_consultant notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return $sentToClient;
    }

    private static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (Proposal::where('docs_request_token', $token)->exists());

        return $token;
    }
}
