<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Support\FinancingType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FundingDocumentRequestService
{
    /**
     * Dispatch the docs-request email to the 1st holder. Best-effort: a send
     * failure does NOT block the stage transition — it just sets the
     * `docs_request_send_failed` flag so the consultant can resend from the
     * proposal detail UI.
     *
     * LF-100450: only the FIRST send (from Novo / RGPD enviado / RGPD Submetido)
     * moves the process to "Documentos requisitados" and starts the client's
     * window. Any later send is a resend: the same link goes out again and
     * stage, docs_request_sent_at and pending_side stay as they are.
     * $returnToDocsRequested is the gestora's explicit choice to also pull a
     * process that is past that stage back to it (restarting the window); it is
     * ignored for a process that is not past it, or already closed.
     * $restartWindow re-stamps docs_request_sent_at without touching the stage.
     *
     * @param  \App\Models\WhatsAppMessage|null  $whatsapp  Out-param: the ledger
     *         row when the WhatsApp half was actually attempted, null when a gate
     *         refused it. Optional and by reference so the existing callers are
     *         untouched — only the resend button needs to report which channels
     *         the client was actually written to.
     */
    public static function dispatch(Proposal $proposal, &$whatsapp = null, bool $returnToDocsRequested = false, ?\App\Models\User $by = null, bool $restartWindow = false): bool
    {
        $oldStage = $proposal->stage;
        // A send that never reached the client (flag raised) was not a delivery:
        // the window has not really started, so the next successful send starts it.
        $previousSendFailed = (bool) $proposal->docs_request_send_failed;
        $isFirstSend = in_array($oldStage, Proposal::BEFORE_DOCS_REQUEST_STAGES, true);
        $isReturn = $returnToDocsRequested && Proposal::stageIsPastDocsRequested($oldStage);
        $advances = $isFirstSend || $isReturn;

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (!$details) {
            Log::warning('Cannot dispatch docs request — no proposalDetails', ['proposal_id' => $proposal->id]);
            return false;
        }

        // Documentos Exigidos: the type's documents are paused. Nothing goes
        // out, property documents included, and the process stays where it is;
        // the credit team moves it on by hand.
        if (\App\Support\FundingDocumentsMode::paused($details->financing_type)) {
            Log::info('Docs request skipped — documents paused for this financing type', [
                'proposal_id'    => $proposal->id,
                'financing_type' => $details->financing_type,
            ]);
            return false;
        }

        $firstHolder = $details->accountHolders()->where('first_holder', true)->first()
            ?? $details->accountHolders()->first();

        if (!$firstHolder) {
            Log::warning('Cannot dispatch docs request — no account holder', ['proposal_id' => $proposal->id]);
            return false;
        }

        // Every other holder — the 2º titular, or managing partners 2..N
        // (LF-1494). The request goes to the 1st holder and names whose
        // documents it covers.
        $otherHolders = $details->accountHolders()->where('first_holder', false)->orderBy('id')->get();
        $secondHolder = $otherHolders->first();
        $isCompany = FinancingType::isCompany($details->financing_type);

        // Generate or reuse the upload token (idempotent — a resend uses the same URL).
        if (empty($proposal->docs_request_token)) {
            $proposal->docs_request_token = self::generateUniqueToken();
        }
        if ($advances) {
            $proposal->docs_request_sent_at = now();
            $proposal->stage = 'Documentos requisitados';
            // LF-100475: a deliberate return reopens the cycle, so an approval
            // from before it cannot survive (same as invalidateApproved() and
            // the type change do). Left set, submitForReview() treated the
            // client's next submission as «already approved» and ignored it.
            if ($isReturn) {
                $proposal->docs_approved_at = null;
            }
            // A process sent back from beyond the documentation phase (a bank
            // may already have approved it) must not land on the auto-cancel
            // track: keep where it was, exactly as invalidateApproved() does
            // (LF-1097); approve() puts it back there.
            if ($isReturn && !in_array($oldStage, Proposal::DOCS_WINDOW_STAGES, true) && $oldStage !== 'Documentos Aprovados') {
                $proposal->docs_stage_before_invalidation = $oldStage;
            }
        } elseif ($proposal->docs_request_sent_at === null || $previousSendFailed || $restartWindow) {
            // Stage untouched, but the clock starts now when: legacy row with a
            // token but no timestamp; the previous send failed (the client never
            // received it, and the flag that held the cron is about to clear);
            // or the request itself changed (new document list after a type change).
            $proposal->docs_request_sent_at = now();
        }

        // The same list as the public page, by the mode chosen on Documentos
        // Exigidos (own list, or the «Crédito Pessoal» one).
        $documents = \App\Support\FundingDocumentsMode::rows($details->financing_type);

        // LF-1133: o endereço segue tal como está no titular. Se não validar,
        // é o serviço que regista a falha no histórico do processo (com o
        // motivo) e devolve false — o que já levantava docs_request_send_failed.
        $emailSent = EmailNotificationService::send(
            'funding_documents_request',
            [
                'client_name'        => $firstHolder->name,
                'second_holder_name' => $secondHolder?->name,
                'has_second_holder'  => $secondHolder !== null,
                'holder_names'       => collect([$firstHolder])->merge($otherHolders)->pluck('name')->all(),
                'holder_noun'        => $isCompany ? 'sócio-gerente' : 'titular',
                'holder_noun_plural' => $isCompany ? 'sócios-gerentes' : 'titulares',
                'financing_type'     => $details->financing_type,
                'proposal_id'        => $proposal->id,
                'upload_url'         => \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]),
                'documents'          => $documents->map(fn ($d) => [
                    'title'    => $d->title,
                    'subtitle' => $d->subtitle,
                ])->toArray(),
                'rgpd_withdraw_url'  => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
            ],
            $proposal,
            $firstHolder->email
        );

        $proposal->docs_request_send_failed = !$emailSent;
        $proposal->save();

        // LF-100476: a deliberate return puts the client back on the documents,
        // so a dossier scheduled for the banks must not leave behind his back.
        // `failed` (not `cancelled`) is the state the banks box shows the GC,
        // with the reason; a plain resend never touches the schedule.
        $cancelledSends = $isReturn ? self::cancelPendingBankSends($proposal, $by, 'Cancelado: o processo foi devolvido a Documentos requisitados.') : 0;

        // Also send the docs request via WhatsApp when the channel is enabled +
        // the 1st holder opted in (LF-152). Best-effort, fully gated inside the
        // service — never affects the email flow or the stage transition.
        $uploadUrl = \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]);

        // The financing type goes through the label rule, like every other
        // surface that shows it to a client — the email's Blade and both public
        // pages already do. Sending the stored value raw dropped the
        // "(Novo Banco)" that the rest of the app adds to Crédito ao Consumo.
        $financingLabel = FinancingType::labelOrGeneric($details->financing_type);

        $whatsapp = WhatsAppService::sendToHolder(
            $firstHolder,
            $proposal,
            'funding_documents_request',
            [
                $firstHolder->name,
                WhatsAppService::processLabel($financingLabel, $proposal),
                $uploadUrl,
            ],
            // Snapshot of the Meta template body, using all THREE variables in
            // order ({{1}} name, {{2}} financing type, {{3}} link).
            //
            // "precisamos dos seus documentos" and NOT "faltam documentos": this is
            // the FIRST time we ask. "Faltam" reads as a complaint about an
            // incomplete submission, and had the client looking for something he
            // had never sent — he has just signed the RGPD. The email for this
            // same event says "solicitamos o envio dos seguintes documentos"; the
            // reminder is the one that may say "continuam em falta".
            //
            // "no seu processo de {X}" and NOT "do seu {X}": the type is the only
            // value in this codebase that gets written inside a Portuguese
            // sentence rather than as a standalone label, and the possessive did
            // not agree with most of the list — "do seu Nova Aquisição", "do seu
            // Transferência". Naming the process instead of the product agrees
            // with every value, the legacy free-text ones included ("processo de
            // Transferência BBVA").
            //
            // The trailing "Obrigado." mirrors the approved template and is not
            // decoration: Meta refuses a template whose body ends in a variable,
            // so every one of ours that ends in a link carries a closing word.
            // The snapshot is the ledger's record of what the client was actually
            // sent, so it has to match.
            "Olá {$firstHolder->name}, para avançarmos com a análise do seu processo de "
                . WhatsAppService::processLabel($financingLabel, $proposal)
                . " no Grupo L&F, precisamos dos seus documentos. Envie aqui: {$uploadUrl} Obrigado.",
        );

        // Audit trail. The first send is also the "RGPD complete" milestone: we
        // deliberately don't write "RGPD Submetido" to the stage column (it would
        // be overwritten above), so the history table is the single source of
        // truth for "all holders accepted RGPD". A resend says so instead — it
        // must not claim an acceptance that did not just happen.
        $lines = [$isFirstSend
            ? 'Todos os titulares aceitaram o RGPD; pedido de documentos enviado.'
            : 'Pedido de documentos reenviado'];
        if ($isReturn) {
            $lines[] = 'Processo devolvido a Documentos requisitados por ' . ($by?->name ?? 'utilizador desconhecido');
        }
        if ($cancelledSends > 0) {
            $lines[] = $cancelledSends === 1
                ? '1 envio agendado aos bancos foi cancelado porque o processo foi devolvido a Documentos requisitados.'
                : $cancelledSends . ' envios agendados aos bancos foram cancelados porque o processo foi devolvido a Documentos requisitados.';
        }
        foreach ($lines as $line) {
            try {
                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => $isFirstSend ? $proposal->creator_id : ($by?->id ?? $proposal->creator_id),
                    'description'        => $line,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write docs-request history entry', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if (!$emailSent) {
            Log::warning('Docs request email NOT sent — flag raised', [
                'proposal_id' => $proposal->id,
            ]);
        }

        // Notify creator about the consolidated transition (RGPD Submetido → Documentos requisitados),
        // collapsing two stage notifications into one for inbox sanity. A resend
        // that leaves the stage alone has no transition to announce.
        if (!$advances) {
            return $emailSent;
        }
        try {
            // Encaminha pela gestão central de Definições de Email: o serviço
            // resolve o criador (creator_id) e outros destinatários configurados
            // e respeita o toggle is_enabled do tipo 'funding_stage_changed'.
            EmailNotificationService::send('funding_stage_changed', [
                'old_stage'       => $isReturn ? $oldStage : 'RGPD enviado',
                'new_stage'       => 'Documentos requisitados',
                'proposal_id'     => $proposal->id,
                'proposal_number' => $proposal->number ?? null,
                'client_name'     => $firstHolder->name,
            ], $proposal, null, $by?->id);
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
        ?string $ccSide = null,
        // LF-1104: the holder's identity document when it is not a CC
        // (passport, título de residência, other) — recorded on the upload so
        // it is labelled and counted as that type, and never read as a CC.
        ?string $identityType = null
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
            'identity_document_type'        => $identityType,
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
            ->outsidePropertySlots() // LF-1460: o imóvel é outro pedido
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
                    'proposal_detail_url'     => url("/processos/detalhe/{$proposal->detailKey()}"),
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
     * Stages from which the client's bank choice moves the process forward
     * (mirrors BankChoiceController::ADVANCE_FROM).
     */
    private const BANK_CHOICE_ADVANCE_FROM = ['Simulação banco', 'Simulação de Bancos Enviada'];

    /**
     * The stage approve() leaves the process in. Shared with the detail page so
     * the confirmation dialog names the stage the service will actually set.
     *
     * - No stored stage: "Documentos Aprovados", as always.
     * - Stored stage and the process still in the docs phase: the stored stage
     *   comes back (LF-1097).
     * - Stored stage but the process was moved by hand out of the docs phase
     *   after the invalidation: that decision is the more recent one, so the
     *   current stage is kept.
     * - The stored stage is a simulation stage and the client picked a bank
     *   while the cycle was reopened: the public page records the choice but
     *   only advances from the simulation stages, so restoring one of them
     *   would park the process there — land on "Banco Selecionado", the stage
     *   the choice would have produced.
     */
    public static function stageAfterApproval(Proposal $proposal): string
    {
        $memo = $proposal->docs_stage_before_invalidation;
        if ($memo === null) {
            return 'Documentos Aprovados';
        }
        if (!in_array($proposal->stage, Proposal::DOCS_WINDOW_STAGES, true)) {
            return $proposal->stage;
        }
        if (in_array($memo, self::BANK_CHOICE_ADVANCE_FROM, true) && !empty($proposal->selected_bank_name)) {
            return 'Banco Selecionado';
        }

        return $memo;
    }

    /**
     * Staff approved the submitted documentation. Closes the validation cycle:
     * stage moves to "Documentos Aprovados", a positive notification fires to
     * the client. Clears any previous rejection state.
     *
     * LF-1097 — when the cycle had been reopened by a post-approval
     * invalidation, the process does NOT land on "Documentos Aprovados": it
     * goes back to where the invalidation took it from (e.g. "Crédito
     * Aprovado"). Sending it to "Documentos Aprovados" would silently undo the
     * bank simulation / approval the process had already earned.
     *
     * The return value only says whether the state change happened. Whether the
     * client actually received the email is a separate outcome and comes back in
     * $clientNotified — the address can fail validation, or the send can fail
     * (type disabled in Email Settings, relay error: send() returns false),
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

        $description = self::applyApproval($proposal);
        self::announceApproval($proposal, $approver, $description, $clientNotified);

        return true;
    }

    /**
     * The state change of an approval: timestamp, stage (LF-1097 rules) and
     * the cleared memo. Returns the history line describing it. Split from the
     * announcement so a caller holding the row lock (LF-100442) can approve
     * inside it and send the email only after the commit.
     */
    private static function applyApproval(Proposal $proposal): string
    {
        $memo = $proposal->docs_stage_before_invalidation;
        $inDocsWindow = in_array($proposal->stage, Proposal::DOCS_WINDOW_STAGES, true);
        $restores = $memo !== null && $inDocsWindow;
        $keepsManualStage = $memo !== null && !$inDocsWindow;
        $targetStage = self::stageAfterApproval($proposal);

        DB::transaction(function () use ($proposal, $targetStage) {
            $proposal->docs_approved_at = now();
            $proposal->stage = $targetStage;
            $proposal->docs_stage_before_invalidation = null;
            $proposal->save();
        });

        $description = 'Documentação aprovada pela equipa de crédito.';
        if ($restores) {
            $description .= ' Etapa reposta em «' . $targetStage . '» ('
                . ($targetStage !== $memo
                    ? 'o cliente escolheu o banco enquanto a documentação estava reaberta'
                    : 'era onde o processo estava antes da invalidação do documento')
                . ').';
        } elseif ($keepsManualStage) {
            $description .= ' Etapa mantida em «' . $targetStage . '» (alterada manualmente depois da invalidação do documento).';
        }

        return $description;
    }

    /** History line, email and WhatsApp for an approval already committed. */
    private static function announceApproval(Proposal $proposal, ?\App\Models\User $approver, string $description, ?bool &$clientNotified, bool $advancedByTeam = false): void
    {
        $clientNotified = false;

        try {
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $approver?->id ?? $proposal->creator_id,
                'description'        => $description,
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
            self::recordInvalidClientAddress($proposal, 'funding_documents_approved', $firstHolder);
            if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                // send() nunca lança desde o LF-1133: devolve false com o tipo
                // desligado, sem destinatários ou com a falha do relay. É esse
                // valor que diz se o cliente foi avisado.
                $clientNotified = EmailNotificationService::send(
                    'funding_documents_approved',
                    [
                        'client_name'           => $firstHolder->name,
                        'proposal_id'           => $proposal->id,
                        'proposal_number'       => $proposal->number,
                        'financing_type'        => $details?->financing_type,
                        'approved_at_formatted' => $proposal->docs_approved_at?->format('d-m-Y H:i'),
                        // LF-100442 — the email must not say "que submeteste".
                        'advanced_by_team'      => $advancedByTeam,
                        'rgpd_withdraw_url'     => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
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

        // Same news on WhatsApp (LF-152). No link: there is nothing for the
        // client to do here, it is the positive close of the validation loop.
        //
        // loadProposalDetails() again rather than reusing the try block's
        // locals: if that block threw before loading them, reading the relation
        // here would be a lazy load, and preventLazyLoading is on outside
        // production.
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
            ?? $details?->accountHolders()->first();
        $financingLabel = FinancingType::labelOrGeneric($details?->financing_type);

        WhatsAppService::sendToHolder(
            $firstHolder,
            $proposal,
            'funding_documents_approved',
            [$firstHolder?->name, WhatsAppService::processLabel($financingLabel, $proposal)],
            "Olá {$firstHolder?->name}, a documentação do seu processo de "
                . WhatsAppService::processLabel($financingLabel, $proposal)
                . " foi validada pela equipa do Grupo L&F. Vamos avançar com a análise e damos notícias em breve.",
        );
    }

    /**
     * LF-100442 — whether the credit team can close the documentation phase
     * without the client submitting, because the team itself filed every
     * required document (client decision 30/09).
     *
     * Returns null when the action is not on offer at all: the documentation is
     * already submitted or approved, the process is outside "Documentos
     * requisitados", or the financing type asks for no documents. Otherwise
     * returns ['blocker' => ?string]: null means the action can run; a string
     * is the reason it cannot yet, worded for the credit manager. When the
     * reason is missing documents, 'missing' lists them grouped by holder and
     * 'multi_holder' says whether the groups need their holder headings.
     *
     * LF-1516 — a missing required document is a blocker, not "not on offer":
     * hiding the button there left a credit manager who had filed everything
     * she had with no way to tell what was in the way.
     *
     * The blockers keep the one rule the shortcut must not break: nothing the
     * CLIENT sent is approved without having been seen. Uploads still waiting
     * for his "Submeter" have never reached the team, and documents from an
     * earlier round that were returned or never judged are still open.
     */
    public static function staffAdvanceState(Proposal $proposal): ?array
    {
        if ($proposal->docs_approved_at || $proposal->docs_submitted_at) {
            return null;
        }
        if ($proposal->stage !== 'Documentos requisitados') {
            return null;
        }

        if ($proposal->fundingDocumentSlotSummary(true)['total'] === 0) {
            return null;
        }

        if ($proposal->documentsBlockedByPendingRgpd()) {
            return ['blocker' => 'Falta a assinatura do RGPD de ' . implode(', ', $proposal->pendingRgpdHolderNames()) . '.'];
        }

        // LF-1516 — slots with no file at all, the client's uploads still
        // waiting for his "Submeter" included: those are not asked for again
        // here, the next check covers them. The list travels with the blocker,
        // grouped by holder, because the panel hides empty categories before
        // the client submits — the note is the only place that names them.
        // LF-1816: whole slots only — a shared slot holding just the robot's
        // AT (or IRS) file does not block the advance; the client's reminder
        // still asks for the other half.
        $missing = $proposal->fundingMissingDocumentSlots(false, withHalves: false);
        if ($missing !== []) {
            return [
                'blocker' => count($missing) === 1
                    ? 'Falta 1 documento obrigatório para avançar.'
                    : 'Faltam ' . count($missing) . ' documentos obrigatórios para avançar.',
                'missing' => self::missingDocumentsByHolder($proposal, $missing),
                // Whose documents they are has to show on any process with more
                // than one holder, even when only one of them still owes some.
                'multi_holder' => $proposal->proposalDetails->accountHolders()->count() > 1,
            ];
        }

        return ['blocker' => self::staffAdvanceBlocker($proposal)];
    }

    private static function staffAdvanceBlocker(Proposal $proposal): ?string
    {
        // Client uploads not yet published: they only reach the team when he
        // presses "Submeter documentos" (submitForReview).
        $unsubmitted = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->outsidePropertySlots() // LF-1460
            ->whereNull('submitted_at')
            ->whereNull('purged_at')
            ->count();
        if ($unsubmitted > 0) {
            return $unsubmitted === 1
                ? 'O cliente tem 1 documento carregado no link por submeter — pede-lhe para carregar em «Submeter documentos».'
                : "O cliente tem {$unsubmitted} documentos carregados no link por submeter — pede-lhe para carregar em «Submeter documentos».";
        }

        if (!$proposal->ccRequirementMet()) {
            return 'Falta o documento de identificação de um titular (do Cartão de Cidadão, a frente e o verso).';
        }

        if (self::clientDocumentsStillOpen($proposal)->isNotEmpty()) {
            return 'Há documentos enviados pelo cliente que foram devolvidos ou ficaram por validar — o cliente tem de voltar a submeter.';
        }

        return null;
    }

    /**
     * LF-1516 — the missing slots grouped the way the credit manager files
     * them: one group per holder, in the panel's order and with its label
     * («1º Titular», «Sócio-gerente 2»), then the documents shared by the
     * process (holder null). Titles without the holder suffix — the group
     * already says whose they are.
     *
     * @return list<array{holder: ?string, name: ?string, documents: list<string>}>
     */
    private static function missingDocumentsByHolder(Proposal $proposal, array $missing): array
    {
        $proposal->loadProposalDetails();
        $labels = \App\Support\HolderLabel::map($proposal->proposalDetails, 'title');

        $groups = [];
        foreach (array_keys($labels) as $holderId) {
            $groups[$holderId] = ['holder' => $labels[$holderId], 'name' => null, 'documents' => []];
        }
        $groups['shared'] = ['holder' => null, 'name' => null, 'documents' => []];

        foreach ($missing as $slot) {
            $key = $slot['account_holder_id'] && isset($groups[$slot['account_holder_id']])
                ? $slot['account_holder_id']
                : 'shared';
            $groups[$key]['name'] ??= $slot['holder_name'] ? trim((string) $slot['holder_name']) : null;
            $groups[$key]['documents'][] = $slot['title'];
        }

        return array_values(array_filter($groups, fn ($group) => $group['documents'] !== []));
    }

    /**
     * Client files from an earlier submission (a devolution nulls
     * docs_submitted_at, so a returned process is back here) whose verdict is
     * not "approved". Identity CCs are not included: a pending one is what the
     * credit manager confirms with the action; only a rejected one blocks it.
     */
    private static function clientDocumentsStillOpen(Proposal $proposal)
    {
        $slotFiles = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            // LF-1460: os documentos do imóvel não passam pela validação.
            ->outsidePropertySlots()
            ->whereNotNull('submitted_at')
            ->whereNull('created_by')
            ->whereNull('purged_at')
            ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', '!=', 'approved'))
            ->pluck('id');

        $rejectedCc = self::identityCcQuery($proposal)
            ->where('review_status', 'rejected')
            ->pluck('id');

        return $slotFiles->merge($rejectedCc);
    }

    /**
     * The holders' identity documents on file (both sides of a CC). LF-1104:
     * the document of each holder's own type (a passport for a passport holder).
     */
    private static function identityCcQuery(Proposal $proposal)
    {
        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders()->get(['id', 'identity_document_type']) ?? collect();

        return \App\Support\HolderIdentity::onFileQuery($holders)
            ->whereNull('purged_at');
    }

    /**
     * LF-100442 — prefix of the history row the action writes. The detail page
     * reads it to stop presenting the documentation as submitted by the client.
     */
    public const ADVANCED_BY_TEAM_HISTORY = 'Documentação completa carregada pela equipa de crédito';

    /**
     * Whether the current submission on file was stamped by the credit team
     * (advanceWithoutClientSubmission) rather than by the client's "Submeter".
     */
    public static function advancedByTeam(Proposal $proposal): bool
    {
        return $proposal->docs_submitted_at !== null
            && \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', self::ADVANCED_BY_TEAM_HISTORY . '%')
                ->where('created_at', '>=', $proposal->docs_submitted_at)
                ->exists();
    }

    /**
     * LF-100442 — the credit manager closes the documentation phase herself:
     * the submission and the approval are recorded in one step, with the same
     * approval approve() applies when she validates a client's submission
     * (stage, history, email and WhatsApp).
     *
     * docs_submitted_at is stamped too, not skipped: invalidating a document
     * later (invalidateApproved) and the documents panel both read it.
     *
     * Returns null when the process advanced, or the reason it did not.
     * $clientNotified says whether the client's email went out, as in approve().
     */
    public static function advanceWithoutClientSubmission(Proposal $proposal, \App\Models\User $manager, ?bool &$clientNotified = null): ?string
    {
        $clientNotified = false;

        // Decide, stamp and approve under the row lock: a double click, or the
        // client pressing "Submeter" at the same moment, reads the state again
        // after the commit and is refused — by then docs_approved_at is set, so
        // there is no window in which his submission counts as a resubmission
        // of documentation about to be approved.
        $description = null;
        $refusal = DB::transaction(function () use ($proposal, $manager, &$description) {
            $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            $state = $locked ? self::staffAdvanceState($locked) : null;
            if ($state === null) {
                return 'Esta ação só está disponível com o processo em «Documentos requisitados», antes de o cliente submeter.';
            }
            if ($state['blocker'] !== null) {
                return $state['blocker'];
            }

            // The credit manager confirms the identity documents on file —
            // including the CC the consultant collected at creation, which
            // would otherwise sit unjudged in the closed cycle.
            self::identityCcQuery($locked)
                ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', '!=', 'approved'))
                ->update([
                    'review_status' => 'approved',
                    'reviewed_at'   => now(),
                    'reviewed_by'   => $manager->id,
                    'review_note'   => null,
                ]);

            $locked->docs_submitted_at = now();
            $locked->save();

            // Deliberately not "Cliente submeteu…": the panel's submission
            // history is built from rows with that prefix, and the client did
            // not submit anything.
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $locked->id,
                'proposal_status_id' => $locked->proposal_status_id,
                'user_id'            => $manager->id,
                'description'        => self::ADVANCED_BY_TEAM_HISTORY . ' — '
                    . $manager->name . ' avançou sem submissão do cliente.',
            ]);

            $description = self::applyApproval($locked);

            return null;
        });

        if ($refusal !== null) {
            return $refusal;
        }

        // Outside the lock: no row held during the SMTP / WhatsApp calls.
        self::announceApproval($proposal->fresh(), $manager, $description, $clientNotified, advancedByTeam: true);

        return null;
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
     * A GC invalida um documento JÁ VALIDADO depois de a documentação ter sido
     * aprovada (LF-1097 — aconteceu na prática em "Simulação de Bancos
     * Enviada"). Reutiliza a semântica de reject(): limpa docs_approved_at (o
     * carimbo que tranca os uploads do cliente), reabre a janela de 30 dias,
     * devolve o processo a "Documentos requisitados" e envia o MESMO email
     * agregado de devolução ao cliente. As etapas de docs são AUTO_MANAGED —
     * este é o caminho sancionado interno, não uma transição manual.
     *
     * O chamador marca o documento como rejeitado (review_status/review_note)
     * ANTES de chamar isto, para que a nota agregada e o painel contem a mesma
     * história.
     *
     * A ETAPA DESCARTADA fica guardada em docs_stage_before_invalidation
     * quando o processo já tinha saído da fase documental (ex.: "Crédito
     * Aprovado"). Sem isso o rollback tinha duas consequências graves: o
     * processo voltava à pista do cancelamento automático — docs:check-expired
     * cancelava ao dia 31 um crédito que o banco já tinha aprovado — e a
     * posição no funil desaparecia sem rasto. Com a coluna, o processo sai da
     * pista (Proposal::docsWindowExpires) e approve() repõe a etapa.
     *
     * $clientNotified diz se o email de devolução chegou mesmo a sair.
     */
    public static function invalidateApproved(Proposal $proposal, \App\Models\User $rejecter, string $note, ?bool &$clientNotified = null): bool
    {
        $clientNotified = false;

        if (!$proposal->docs_approved_at) {
            return false; // nothing approved — the normal reject() path applies
        }
        if (!$proposal->docs_submitted_at) {
            return false; // no submission on file — nothing to send back
        }

        // Reabrir o ciclo: sem docs_approved_at, reject() volta a aceitar o
        // processo e o DocumentUploadController volta a aceitar uploads do
        // cliente (o gate é exatamente este timestamp).
        //
        // Uma invalidação a partir de "Documentos Aprovados" não guarda nada:
        // é para lá que approve() devolve o processo de qualquer forma, e o
        // processo continua legitimamente na fase documental (o cancelamento
        // automático aplica-se-lhe como a qualquer outro).
        $proposal->docs_approved_at = null;
        if ($proposal->stage !== 'Documentos Aprovados') {
            $proposal->docs_stage_before_invalidation = $proposal->stage;
        }
        $proposal->save();

        return self::reject($proposal, $rejecter, $note, $clientNotified);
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

        self::recordInvalidClientAddress($proposal, 'funding_documents_rejected', $firstHolder);

        try {
            if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                $sentToClient = EmailNotificationService::send(
                    'funding_documents_rejected',
                    $sharedPayload + [
                        'upload_url'        => \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]),
                        'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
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

        // Same devolution on WhatsApp (LF-152). The explanatory note is
        // deliberately NOT a template variable: it is one line per justification
        // and Meta rejects parameters containing newlines. The link carries it —
        // the public upload page renders the note at the top.
        $financingLabel = FinancingType::labelOrGeneric($details?->financing_type);
        $uploadUrl = \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]);

        WhatsAppService::sendToHolder(
            $firstHolder,
            $proposal,
            'funding_documents_rejected',
            [$firstHolder?->name, WhatsAppService::processLabel($financingLabel, $proposal), $uploadUrl],
            "Olá {$firstHolder?->name}, a documentação do seu processo de "
                . WhatsAppService::processLabel($financingLabel, $proposal)
                . " foi devolvida e precisa de correções. Veja o que corrigir e reenvie aqui: {$uploadUrl} Obrigado.",
        );

        // Internal copy for the consultor. Recipient resolved via creator_id
        // by EmailNotificationService — admin can disable this in the settings.
        try {
            EmailNotificationService::send(
                'funding_documents_rejected_consultant',
                $sharedPayload + [
                    'proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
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

    /**
     * A document the credit team had ALREADY validated was deleted (LF-100101).
     * Deleting a validated document silently reopened its slot to "Não submetido"
     * and the client only found out — if ever — from the next generic reminder.
     * Now he is told, by name, that a document he had submitted was removed and
     * has to be sent again.
     *
     * Rides the existing return-to-client email channel (same service, same
     * gate) — no new delivery channel, just a dedicated, admin-toggleable
     * notification type. Best-effort: never throws, so a deletion is never
     * blocked by a mail failure.
     */
    public static function notifyValidatedDocumentRemoved(Proposal $proposal, string $documentLabel): bool
    {
        // A closed process (Cancelado / Descontinuado / Escriturado / Recusado
        // RGPD) is not waiting on the client — emailing him "reenvie este
        // documento" with a live upload link would be wrong. ('Recusado RGPD' is
        // already blocked upstream by canEditProposal; the others are not.)
        if (in_array($proposal->stage, Proposal::COMPLETED_STAGES, true)) {
            return false;
        }

        // Documentação já APROVADA: a página pública recusa carregar, apagar e
        // submeter ("A documentação já foi aprovada. Não é possível alterar."),
        // por isso um email «Reenviar documento» mandava o cliente para um beco
        // sem saída. A eliminação fica sem aviso ao cliente de propósito: o
        // caminho para lhe pedir um ficheiro novo depois da aprovação é
        // «Invalidar» (invalidateApproved(), LF-1097), que reabre o pedido e
        // o avisa com o motivo. Antes da aprovação a página aceita reenvios e
        // o aviso segue.
        if ($proposal->docs_approved_at !== null) {
            return false;
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
            ?? $details?->accountHolders()->first();

        self::recordInvalidClientAddress($proposal, 'funding_document_removed_client', $firstHolder);
        if (!$firstHolder || !filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            return EmailNotificationService::send(
                'funding_document_removed_client',
                [
                    'client_name'     => $firstHolder->name,
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'financing_type'  => $details?->financing_type,
                    'document_label'  => $documentLabel,
                    // The client re-submits through the same upload page the docs
                    // request used, when it is still open.
                    'upload_url'      => $proposal->docs_request_token
                        ? \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token])
                        : null,
                    'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
                ],
                $proposal,
                $firstHolder->email
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send funding_document_removed_client notification', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * LF-1133: a client email that is skipped because the 1st holder's address
     * does not validate is a delivery failure the GC has to see in the process
     * — the same trace a transport failure leaves. Called right before the
     * `filter_var` guards above, which stay in place so the send itself is
     * unchanged. No-op when the address is fine (or there is no holder).
     */
    private static function recordInvalidClientAddress(Proposal $proposal, string $typeKey, $holder): void
    {
        if (!$holder || filter_var($holder->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        \App\Models\ProposalEmailLog::recordClientFailure(
            $proposal,
            $typeKey,
            $holder->email,
            $holder->name,
            \App\Models\ProposalEmailLog::invalidAddressReason($holder->email)
        );
    }

    /**
     * LF-100476: the ONE gesture that stops a dossier scheduled for the banks
     * when the process goes back to the client (return to «Documentos
     * requisitados», rejection returned by the GC, validated document
     * invalidated, financing-type reopen). Marks the pending sends `failed`
     * with the reason (the state the banks box shows the GC; `cancelled`
     * vanished from the page and she took the dossier for delivered), frees
     * their parked attachments and writes «Envio agendado cancelado por
     * devolução» into the process history when $writeHistory (callers that already
     * write their own line for the event pass false: one line per event).
     * Returns how many it stopped.
     */
    public static function cancelPendingBankSends(Proposal $proposal, ?\App\Models\User $by, string $reason, bool $writeHistory = false): int
    {
        $count = DB::transaction(function () use ($proposal, $reason) {
            $pending = \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();
            foreach ($pending as $send) {
                \App\Http\Controllers\ProcessManagementController::deleteBankEmailAttachments($send->attachments);
            }
            if ($pending->isNotEmpty()) {
                \App\Models\ScheduledBankSend::whereIn('id', $pending->pluck('id'))->update([
                    'status'      => 'failed',
                    'attachments' => null,
                    'error'       => $reason,
                ]);
            }

            return $pending->count();
        });

        if ($count > 0 && $writeHistory) {
            try {
                \App\Models\ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => $by?->id,
                    'description'        => 'Envio agendado cancelado por devolução (' . $count . '). ' . $reason,
                ]);
            } catch (\Throwable $e) {
                Log::warning('Failed to write scheduled-send cancellation history', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    /**
     * The required-document rows of the analysis list a type is served, by the
     * mode chosen on Documentos Exigidos — exactly as the client page, the
     * validation summary and the request email do.
     */
    public static function requiredRowsForType(?string $financingType): \Illuminate\Support\Collection
    {
        return \App\Support\FundingDocumentsMode::rows($financingType);
    }

    /**
     * LF-100475: client documents still linked to the analysis slots of ANOTHER
     * type than the process now has. That is the half-state a type change by a
     * user without the stage right left behind before LF-100475 (the type saved,
     * the re-link never ran): the checklist reads the current type, so those
     * documents fall into «Outros documentos» while the approval still stands.
     *
     * @return string|null the other type (the first one found), null when every
     *                     slot document belongs to the current list
     */
    public static function mismatchedSlotType(Proposal $proposal): ?string
    {
        $proposal->loadProposalDetails();
        $currentIds = self::requiredRowsForType($proposal->proposalDetails?->financing_type)->pluck('id')->all();

        $foreignSlotIds = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->outsidePropertySlots()
            ->outsideExtraSlots() // LF-1101: os pedidos do processo não são de tipo nenhum
            ->whereNotIn('funding_required_document_id', $currentIds)
            ->pluck('funding_required_document_id')
            ->unique()
            ->all();

        if ($foreignSlotIds === []) {
            return null;
        }

        return FundingRequiredDocument::whereIn('id', $foreignSlotIds)->orderBy('id')->value('financing_type') ?? '—';
    }

    /**
     * Re-link the client's documents to the analysis slots of the process's
     * CURRENT type (LF-298). A document whose slot title also exists in the new
     * list is kept and pointed at the new row (the client does not submit it
     * again); per-holder vs shared follows the new row. A document whose slot is
     * exclusive to the other type is deleted ($deleteExclusive, the type-change
     * flow) or kept as an ad-hoc attachment with no slot (the LF-100475 repair:
     * nobody chose to discard those files there). Property documents (LF-1460)
     * and the process's «Outros documentos» requests (LF-1101) never depend on
     * the type and are never touched. Ad-hoc attachments
     * (no slot) are always kept.
     *
     * Only database writes happen here, so the caller can run it inside its
     * transaction; the files of the deleted rows come back to be removed AFTER
     * the commit (a rolled-back delete must not have lost the file).
     *
     * @return list<string> storage paths to delete once the transaction commits
     */
    public static function relinkSlotDocumentsToCurrentType(Proposal $proposal, bool $deleteExclusive): array
    {
        $proposal->loadProposalDetails();
        $newRows = self::requiredRowsForType($proposal->proposalDetails?->financing_type);
        $newRowByTitle = $newRows->keyBy('title');

        $slotDocs = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->outsidePropertySlots()
            ->outsideExtraSlots() // LF-1101: nem se re-ligam nem se apagam
            ->whereNotIn('funding_required_document_id', $newRows->pluck('id')->all())
            ->get();

        $oldTitleById = FundingRequiredDocument::whereIn(
            'id',
            $slotDocs->pluck('funding_required_document_id')->unique()->all()
        )->get()->keyBy('id')->map(fn ($r) => $r->title);

        $pathsToDelete = [];
        foreach ($slotDocs as $doc) {
            $title = $oldTitleById[$doc->funding_required_document_id] ?? null;
            $newRow = $title !== null ? $newRowByTitle->get($title) : null;

            if ($newRow) {
                $doc->funding_required_document_id = $newRow->id;
                // A document keyed to a holder but pointing at a shared slot
                // would render outside the checklist and leave the cycle.
                if (!$newRow->is_per_holder) {
                    $doc->account_holder_id = null;
                }
                $doc->save();
                continue;
            }

            if ($deleteExclusive) {
                if ($doc->path) {
                    $pathsToDelete[] = $doc->path;
                }
                $doc->delete();
            } else {
                $doc->funding_required_document_id = null;
                $doc->save();
            }
        }

        return $pathsToDelete;
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (Proposal::where('docs_request_token', $token)->exists());

        return $token;
    }
}
