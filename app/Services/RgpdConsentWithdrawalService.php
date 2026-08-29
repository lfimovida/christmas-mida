<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\DocumentStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Orchestrates the "right to withdraw" RGPD flow after the client has already
 * signed. Handles documents purge, PII anonymisation across the proposal,
 * stage rollback to "Recusado RGPD" and notifications.
 *
 * Pre-acceptance refusals keep going through RgpdConsentController::reject()
 * directly — this service only kicks in for post-acceptance withdrawals.
 */
class RgpdConsentWithdrawalService
{
    public const PURGED_PLACEHOLDER       = 'Removido';
    public const PURGED_DESCRIPTION_NOTE  = 'Descrição removida — cliente retirou consentimento RGPD.';
    public const RESULT_OK                = 'ok';
    public const RESULT_BLOCKED_FUNDING   = 'blocked_funding';
    public const RESULT_NIF_MISMATCH      = 'nif_mismatch';
    public const RESULT_ALREADY_WITHDRAWN = 'already_withdrawn';

    /**
     * Returns one of the RESULT_* constants describing the outcome.
     * Never throws on business-rule rejections — uses sentinel returns so the
     * controller can present friendly messages instead of 500s.
     */
    public static function withdraw(ProposalRgpdConsent $consent, string $confirmedNif, Request $request): string
    {
        if ($consent->isRejected()) {
            return self::RESULT_ALREADY_WITHDRAWN;
        }

        $proposal = $consent->proposal;
        if ($proposal && $proposal->funding()->exists()) {
            // Legal retention (AML 7y, fiscal 10y) wins over RGPD Art. 17.
            return self::RESULT_BLOCKED_FUNDING;
        }

        // Normalise NIFs to digits only — defends against accidental spaces.
        $expected = preg_replace('/\D/', '', (string) $consent->client_nif);
        $supplied = preg_replace('/\D/', '', $confirmedNif);
        if ($expected === '' || $supplied !== $expected) {
            return self::RESULT_NIF_MISMATCH;
        }

        // Snapshot identity + bank-simulations flag BEFORE the transaction so
        // the post-transaction notifiers can still address the client by name
        // and tell them whether to chase the banks.
        $context = [
            'client_name'          => $consent->client_name,
            'client_email'         => $consent->client_email,
            'sent_at'              => optional($consent->sent_at)->format('Y-m-d H:i'),
            'had_bank_simulations' => $proposal
                ? DB::table('funding_simulation_maps')->where('proposal_id', $proposal->id)->exists()
                : false,
            // Signed co-holders (excluding the one withdrawing) captured here
            // because anonymiseAllConsents() wipes their name/email in the tx.
            'co_holders'           => $proposal
                ? $proposal->proposalRgpdConsents()
                    ->whereNotNull('signed_at')
                    ->whereNull('rejected_at')
                    ->whereNull('superseded_at')
                    ->where('id', '!=', $consent->id)
                    ->get(['client_email', 'client_name'])
                    ->map(fn ($c) => ['email' => $c->client_email, 'name' => $c->client_name])
                    ->all()
                : [],
        ];

        DB::transaction(function () use ($consent, $request, $proposal) {
            self::markConsentRejected($consent, $request);
            self::anonymiseAllConsents($proposal);
            // Before anonymiseAccountHolders(), which is what it reads to tell
            // a row addressed to the client from one addressed to a bank.
            self::anonymiseEmailLogs($proposal);
            // Also before anonymiseAccountHolders(): the holders' real phone
            // numbers are the only link from this proposal to the inbound
            // WhatsApp messages that never matched a process.
            self::anonymiseWhatsAppMessages($proposal);
            self::anonymiseAccountHolders($proposal);
            self::purgeDocuments($proposal);
            self::anonymiseProcessNotes($proposal);
            self::anonymiseStatusHistories($proposal);
            self::deleteSimulationMaps($proposal);
            self::deleteStaffNotifications($proposal);
            self::moveProposalToRejected($proposal, $consent);
        });

        // Best-effort post-transaction notifications.
        self::notifyClient($consent, $proposal, $context);
        self::notifyStaff($consent, $proposal, $context);
        // Warn the co-holders who had signed (data captured pre-anonymisation).
        if ($proposal) {
            RgpdCancellationNotifier::notify($proposal, $context['co_holders'] ?? []);
        }

        return self::RESULT_OK;
    }

    private static function markConsentRejected(ProposalRgpdConsent $consent, Request $request): void
    {
        $consent->update([
            'rejected_at'         => now(),
            'rejected_ip'         => $request->ip(),
            'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);
    }

    /**
     * Strips identifying data from every consent row tied to the proposal
     * (covers the case where a 2nd holder also has a consent record). Keeps
     * timestamps (signed_at, rejected_at) + IPs as legal proof that the
     * acceptance and the withdrawal both took place.
     */
    private static function anonymiseAllConsents(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->each(function ($c) {
            $c->update([
                'client_name'        => self::PURGED_PLACEHOLDER,
                'client_email'       => self::PURGED_PLACEHOLDER,
                'client_phone'       => null,
                'signed_user_agent'  => null,
            ]);
        });
    }

    /**
     * Both titulares — even the one who did not withdraw — get anonymised, by
     * design: the proposal can't continue without RGPD from all holders, so
     * we treat the cancellation as a clean break for everyone involved.
     *
     * whatsapp_opt_in goes back to false with the rest. It is a consent flag,
     * and the client has just withdrawn his consent — leaving it standing on a
     * row whose phone number is now the string "Removido" would be a stored
     * permission to contact a person we can no longer identify.
     */
    private static function anonymiseAccountHolders(?Proposal $proposal): void
    {
        if (!$proposal || !$proposal->proposalDetails) {
            return;
        }
        AccountHolder::where('funding_proposal_id', $proposal->proposalDetails->id)
            ->each(function ($holder) {
                $holder->name            = self::PURGED_PLACEHOLDER;
                $holder->email           = 'removido@removido.local';
                $holder->phone_number    = self::PURGED_PLACEHOLDER;
                $holder->nif             = null;
                $holder->birth_date      = null;
                $holder->whatsapp_opt_in = false;
                $holder->save();
            });
    }

    /**
     * Hard-delete the encrypted file on disk; keep the row so the audit chain
     * (which referenced this document_id elsewhere) doesn't collapse.
     * purged_at flags the row as expurged for RGPD reasons (different from a
     * plain soft-delete).
     */
    private static function purgeDocuments(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        Document::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->each(function ($doc) {
                if ($doc->path) {
                    try {
                        // Both disks: an erasure that left the pre-LF-100089
                        // public copy in place would keep serving the document
                        // at /storage/... after the client withdrew consent.
                        DocumentStorageService::deleteFile($doc->path);
                    } catch (Throwable $e) {
                        Log::warning('RGPD withdraw: failed to delete document file', [
                            'document_id' => $doc->id,
                            'path'        => $doc->path,
                            'error'       => $e->getMessage(),
                        ]);
                    }
                }
                $doc->update([
                    'name'      => self::PURGED_PLACEHOLDER,
                    'path'      => null,
                    'url'       => null,
                    'purged_at' => now(),
                ]);
            });

        // Files the Gestora de Crédito attached by hand to an email for a bank
        // live outside the `documents` table, so walking that table alone left
        // client paperwork on disk after a withdrawal. They carry no row to
        // flag, so the whole directory goes.
        \App\Http\Controllers\ProcessManagementController::purgeBankEmailAttachments($proposal);

        // Nothing may still be queued to go out to a bank from a process whose
        // consent was withdrawn.
        \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'attachments' => null, 'error' => 'Consentimento RGPD retirado.']);
    }

    /**
     * The email history is a record of what was SENT, and since LF-100095 the
     * subject of every email to a bank deliberately carries the holders' full
     * name and NIF, so a bank's reply can be matched back to a process. That
     * put personal data in a table that never held any: before, the logged
     * subject was "Processo de crédito {n} — Documentação". `purgeDocuments()`
     * walks the `documents` table and the attachment directory — neither
     * contains a subject line — so without this the withdrawal reported a
     * complete erasure while both holders' names and NIFs stayed in clear,
     * one row per bank per send, and were read straight back onto the process
     * detail page.
     *
     * What is removed: the subject, the body preview (LF-1085 stores the first
     * 160 characters of whatever the GC wrote) and the attachment filenames,
     * which are the client's own documents.
     *
     * What stays, on purpose: which bank was written to and when, and whether
     * the email carried documents. That is the audit trail of something that
     * really happened, and for a bank row the recipient is a business contact
     * at that bank, not the data subject. Rows addressed to the CLIENT lose
     * their recipient too.
     *
     * MUST run before anonymiseAccountHolders(): it needs the holders' real
     * addresses to tell those two cases apart.
     */
    private static function anonymiseEmailLogs(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }

        // Structural facts worth keeping; everything else in `context` is or
        // may be about the client.
        //
        // `document_categories` holds "1º Titular · Cartão de Cidadão" — the
        // TYPE of paper each bank received, which is a fact about the process,
        // not about the person. Its sibling `document_labels` carries the
        // filenames (which do reach for the client's name) and is deliberately
        // absent from this list, so it is dropped like body_preview and
        // attachment_names already are.
        $keepContextKeys = ['bank_name', 'daily_reminder', 'has_documents', 'document_categories'];

        $proposal->loadProposalDetails();
        $holderEmails = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->pluck('email')
            ->filter()
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->all();

        DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->orderBy('id')
            ->each(function ($row) use ($keepContextKeys, $holderEmails) {
                $context = [];
                if ($row->context) {
                    $decoded = json_decode((string) $row->context, true);
                    if (is_array($decoded)) {
                        $context = array_intersect_key($decoded, array_flip($keepContextKeys));
                    }
                }

                $update = [
                    'subject'    => self::PURGED_PLACEHOLDER,
                    'context'    => $context ? json_encode($context) : null,
                    'updated_at' => now(),
                ];

                // A row whose recipient IS the client loses the recipient as
                // well; a row addressed to a bank keeps it.
                if (in_array(mb_strtolower(trim((string) $row->recipient_email)), $holderEmails, true)) {
                    $update['recipient_email'] = self::PURGED_PLACEHOLDER;
                    $update['recipient_name']  = self::PURGED_PLACEHOLDER;
                }

                DB::table('proposal_email_logs')->where('id', $row->id)->update($update);
            });
    }

    /**
     * The WhatsApp channel (LF-152) is the newest place client data lands, and
     * it lands there in the two worst forms: the client's mobile number on
     * every row, and — since Phase 2 made the conversation two-way — whatever
     * the client typed with his own thumbs. Free text on WhatsApp is where a
     * NIF, an income figure or an IBAN actually shows up, because that is how
     * people answer "manda-me os teus dados". A withdrawal that walked
     * `documents` and `proposal_email_logs` but not this table reported a
     * complete erasure while the whole conversation stayed readable on the
     * process detail page.
     *
     * Follows anonymiseEmailLogs' convention exactly: the row survives, the
     * personal content does not.
     *
     * What is removed: the phone number and the message body, in both
     * directions — an outbound row quotes the client back at himself just as
     * readily as an inbound one.
     *
     * What stays, on purpose: that a message existed, its direction, its
     * delivery status, which notification type or template it was, and when.
     * That is the audit trail of something that really happened — the same
     * facts anonymiseEmailLogs keeps for the email channel — and none of it is
     * about the person.
     *
     * The `whatsapp_unmatched_messages` holding table is swept too. Its rows
     * carry no proposal_id (that is what makes them unmatched), so the reach is
     * by phone number: every held message from a number belonging to one of
     * this proposal's holders. It is the same client writing from the same
     * handset before the process could recognise him, and RGPD Art. 17 does not
     * care that our matcher missed. MUST therefore run while the holders still
     * have their real numbers.
     */
    private static function anonymiseWhatsAppMessages(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }

        DB::table('whatsapp_messages')
            ->where('proposal_id', $proposal->id)
            ->update([
                'phone'      => self::PURGED_PLACEHOLDER,
                'body'       => self::PURGED_PLACEHOLDER,
                'updated_at' => now(),
            ]);

        // Held messages from any of this proposal's holders' numbers. Compared
        // in normalised E.164, which is the form the webhook writes.
        $proposal->loadProposalDetails();
        $holderPhones = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->pluck('phone_number')
            ->map(fn ($p) => \App\Support\PhoneNumber::toE164($p))
            ->filter()
            ->unique()
            ->all();

        if ($holderPhones) {
            DB::table('whatsapp_unmatched_messages')
                ->whereIn('phone', $holderPhones)
                ->update([
                    'phone'      => self::PURGED_PLACEHOLDER,
                    'body'       => self::PURGED_PLACEHOLDER,
                    'updated_at' => now(),
                ]);
        }
    }

    private static function anonymiseProcessNotes(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        DB::table('process_notes')
            ->where('proposal_id', $proposal->id)
            ->update(['note' => self::PURGED_PLACEHOLDER]);
    }

    /**
     * Rejection/approval descriptions can contain client-supplied free text
     * (e.g. "Documentação rejeitada. Nota: ..."). Rather than scan for PII we
     * blank the description out — the row stays so the timeline integrity is
     * preserved.
     */
    private static function anonymiseStatusHistories(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        DB::table('proposal_status_histories')
            ->where('proposal_id', $proposal->id)
            ->update(['description' => self::PURGED_DESCRIPTION_NOTE]);
    }

    private static function deleteSimulationMaps(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        DB::table('funding_simulation_maps')
            ->where('proposal_id', $proposal->id)
            ->delete();
    }

    /**
     * In-app inbox cleanup: any notification row pointing at this proposal is
     * deleted so the client's name disappears from existing staff inboxes.
     */
    private static function deleteStaffNotifications(?Proposal $proposal): void
    {
        if (!$proposal) {
            return;
        }
        // Notifications store data as JSON. Match either the related_model id
        // or the data->proposal_id payload — both forms exist in the codebase.
        DB::table('notifications')
            ->where(function ($q) use ($proposal) {
                $q->where('data->related_model_id', $proposal->id)
                  ->where('data->related_model_type', Proposal::class);
            })
            ->orWhere('data->data->proposal_id', $proposal->id)
            ->delete();
    }

    private static function moveProposalToRejected(?Proposal $proposal, ProposalRgpdConsent $consent): void
    {
        if (!$proposal) {
            return;
        }
        $statusId = ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id');

        $proposal->stage = 'Recusado RGPD';
        if ($statusId) {
            $proposal->proposal_status_id = $statusId;
        }
        $proposal->save();

        ProposalStatusHistory::create([
            'proposal_id'        => $proposal->id,
            'proposal_status_id' => $statusId,
            'user_id'            => $consent->consultant_id,
            'description'        => 'Cliente retirou consentimento RGPD. Dados pessoais e documentos removidos conforme RGPD Art. 17.',
        ]);
    }

    private static function notifyClient(ProposalRgpdConsent $consent, ?Proposal $proposal, array $context): void
    {
        $clientEmail = $context['client_email'] ?? null;
        if (!$clientEmail || !filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            EmailNotificationService::send(
                'rgpd_consent_rejected',
                [
                    'client_name'           => $context['client_name'] ?? null,
                    'proposal_id'           => $consent->proposal_id,
                    'proposal_number'       => $proposal?->number,
                    'reason'                => 'client_withdrew_post_acceptance',
                    'had_bank_simulations'  => (bool) ($context['had_bank_simulations'] ?? false),
                ],
                $proposal,
                $clientEmail
            );
        } catch (Throwable $e) {
            Log::warning('Failed to send rgpd_consent_rejected after withdrawal', [
                'consent_id' => $consent->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    private static function notifyStaff(ProposalRgpdConsent $consent, ?Proposal $proposal, array $context): void
    {
        try {
            EmailNotificationService::send(
                'rgpd_consent_expired',
                [
                    'client_name'     => $context['client_name'] ?? null,
                    'client_email'    => $context['client_email'] ?? null,
                    'proposal_id'     => $consent->proposal_id,
                    'proposal_number' => $proposal?->number,
                    'sent_at'         => $context['sent_at'] ?? null,
                    'rejected_at'     => optional($consent->fresh()->rejected_at)->format('Y-m-d H:i'),
                    'reason'          => 'client_withdrew_post_acceptance',
                ],
                $proposal
            );
        } catch (Throwable $e) {
            Log::warning('Failed to notify staff after RGPD withdrawal', [
                'consent_id' => $consent->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }
}
