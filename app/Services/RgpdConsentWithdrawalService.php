<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\MarketingConsent;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\ProcessEmailSuggestion;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
    public const PURGED_PLACEHOLDER = 'Removido';

    public const PURGED_DESCRIPTION_NOTE = 'Descrição removida — cliente retirou consentimento RGPD.';

    public const RESULT_OK = 'ok';

    public const RESULT_PENDING_ERASURE = 'pending_erasure';

    /**
     * LF-252 — the process was funded: legal retention keeps the data, but the
     * processing that rested on consent alone stopped and the request is on
     * record (rgpd_withdrawal_requests). Idempotent: a repeat returns this too.
     */
    public const RESULT_PARTIAL = 'partial_withdrawal';

    public const PARTIAL_KIND_CREDIT = 'credit_partial';

    public const PARTIAL_KIND_REAL_ESTATE = 'real_estate';

    /** What a partial withdrawal stops, as written on its record. */
    public const PARTIAL_STOPPED = ['marketing', 'whatsapp', 'mida'];

    /** Email type of the notice to the banks that received the dossier. */
    public const BANK_NOTICE_KEY = 'rgpd_withdrawal_bank_notice';

    public const RESULT_NIF_MISMATCH = 'nif_mismatch';

    public const RESULT_ALREADY_WITHDRAWN = 'already_withdrawn';

    /**
     * Context keys on an email-log row that describe the PROCESS, not the
     * person, and so survive the RGPD purge. Shared by both sweeps so the two
     * cannot drift apart.
     */
    // 'attempted_type_key', 'audience' and 'attempts' are the structure of a
    // client email that did not go out (LF-1133); the relay's 'error' text is
    // dropped with the rest because it usually quotes the address.
    // 'holder_id' is the titular's row id — a structural link, not a name.
    /**
     * Chaves de `lead_activities.meta` que são da PESSOA (datas de nascimento e
     * contactos dados numa submissão do simulador) e saem na retirada.
     */
    public const LEAD_ACTIVITY_PERSONAL_META_KEYS = ['birth_date_1', 'birth_date_2', 'submitted_contacts'];

    public const EMAIL_LOG_KEEP_CONTEXT_KEYS = ['bank_name', 'daily_reminder', 'has_documents', 'document_categories', 'failed', 'attempted_type_key', 'audience', 'attempts', 'holder_id'];

    /**
     * Returns one of the RESULT_* constants describing the outcome.
     * Never throws on business-rule rejections — uses sentinel returns so the
     * controller can present friendly messages instead of 500s.
     * An enclosing caller must commit its transaction before reporting this result.
     */
    public static function withdraw(ProposalRgpdConsent $consent, string $confirmedNif, Request $request, ?string $expectedToken = null): string
    {
        // A failed primary transaction can leave the caller's model dirty in memory.
        $consent->refresh();
        self::assertCurrentPublicToken($consent, $expectedToken);
        // Um co-titular que não foi quem retirou: a retirada do outro já
        // anonimizou a linha dele (nome «Removido», NIF a NULL). Sem este
        // ramo, o confronto de NIF abaixo comparava com NULL e acusava-o de
        // se ter enganado. O estado anonimizado reconhece-se sem guardar
        // nenhum dado pessoal.
        if ($consent->isRejected() || self::isAnonymised($consent)) {
            return self::hasPendingErasure((int) $consent->proposal_id) ? self::RESULT_PENDING_ERASURE : self::RESULT_ALREADY_WITHDRAWN;
        }

        // Normalise NIFs to digits only — defends against accidental spaces.
        // LF-252: checked BEFORE the funding branch, which now acts too.
        $expected = preg_replace('/\D/', '', (string) $consent->client_nif);
        $supplied = preg_replace('/\D/', '', $confirmedNif);
        if ($expected === '' || ! hash_equals($expected, $supplied)) {
            return self::RESULT_NIF_MISMATCH;
        }

        return self::withdrawConfirmed($consent, $request, $expectedToken);
    }

    /**
     * LF-100642: a retirada depois de a identidade estar confirmada — pelo
     * código de uso único (RgpdWithdrawalCode) ou pelo NIF em withdraw(). Quem
     * chama é que responde por essa confirmação.
     * LF-100646: quem vem de um link público passa o token desse link; se uma
     * correção de email o rodou entretanto, a retirada não acontece (404).
     */
    public static function withdrawConfirmed(ProposalRgpdConsent $consent, Request $request, ?string $expectedToken = null): string
    {
        $consent->refresh();
        self::assertCurrentPublicToken($consent, $expectedToken);
        if ($consent->isRejected() || self::isAnonymised($consent)) {
            return self::hasPendingErasure((int) $consent->proposal_id) ? self::RESULT_PENDING_ERASURE : self::RESULT_ALREADY_WITHDRAWN;
        }

        $proposal = $consent->proposal;

        if ($proposal && $proposal->funding()->exists()) {
            // Legal retention (AML 7y, fiscal 10y) wins over RGPD Art. 17, so
            // nothing is erased. What rested on consent alone still stops
            // (LF-252, André 26/10): marketing, WhatsApp and the Mida.
            return self::withdrawPartially($consent, $proposal, $expectedToken);
        }

        // Snapshot identity + bank-simulations flag BEFORE the transaction so
        // the post-transaction notifiers can still address the client by name
        // and tell them whether to chase the banks.
        $context = [
            'client_name' => $consent->client_name,
            // LF-100646: the holder's address today; a corrected email leaves
            // the snapshot pointing at the old mailbox.
            'client_email' => $consent->currentEmail(),
            // LF-252: the bank notice names the titular the way the bank knows
            // him; the tx anonymises both, so they are captured here.
            'client_nif' => $consent->client_nif,
            'bank_recipients' => $proposal ? self::bankRecipients($proposal) : [],
            'sent_at' => optional($consent->sent_at)->format('Y-m-d H:i'),
            // Os bancos têm dados do cliente se houve mapa de simulações OU se o
            // dossier lhes foi enviado (o envio não cria mapa).
            'had_bank_simulations' => $proposal
                ? (DB::table('funding_simulation_maps')->where('proposal_id', $proposal->id)->exists()
                    || DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->where('email_type_key', 'documents_sent_to_bank')->exists())
                : false,
            // Captured for the same reason as the co-holders below: the tx
            // stamps 'Recusado RGPD' over it. A withdrawal can arrive long after
            // acceptance, so this is often "Documentos em validação" or
            // "Documentos Aprovados" — not the 'RGPD enviado' the co-holder
            // email used to state unconditionally.
            'old_stage' => $proposal?->stage,
            // Signed co-holders (excluding the one withdrawing) captured here
            // because anonymiseAllConsents() wipes their name/email in the tx.
            'co_holders' => $proposal
                ? $proposal->proposalRgpdConsents()
                    ->whereNotNull('signed_at')
                    ->whereNull('rejected_at')
                    ->whereNull('superseded_at')
                    ->where('id', '!=', $consent->id)
                    ->get(['account_holder_id', 'client_email', 'client_name'])
                    ->map(fn ($c) => ['email' => $c->currentEmail(), 'name' => $c->client_name])
                    ->all()
                : [],
        ];

        // The primary transaction records the legal decision and its recoverable
        // cleanup intent before any auxiliary connection or advisory lock is used.
        $recorded = DB::transaction(function () use ($proposal, $consent, $request, $expectedToken): bool {
            if ($proposal) {
                $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->firstOrFail();
                $proposal->setRawAttributes($locked->getAttributes(), true);
            }
            $consent->refresh();
            self::assertCurrentPublicToken($consent, $expectedToken);
            if ($consent->isRejected() || self::isAnonymised($consent)
                || ($proposal && self::hasPendingErasure((int) $proposal->id))) {
                return false;
            }
            if ($proposal) {
                DB::table('rgpd_withdrawal_erasures')->insert([
                    'proposal_id' => $proposal->id, 'consent_id' => $consent->id,
                    'mida_plan' => json_encode(self::midaPurgePlan($proposal), JSON_THROW_ON_ERROR),
                    'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            self::deleteMarketingConsents($proposal, $consent);
            if ($proposal) {
                $proposal->proposalRgpdConsents()->where('marketing_consent', true)->update(['marketing_consent' => false]);
                $proposal->loadProposalDetails();
                if ($proposal->proposalDetails) {
                    AccountHolder::where('funding_proposal_id', $proposal->proposalDetails->id)->update(['whatsapp_opt_in' => false]);
                }
                self::moveProposalToRejected($proposal, $consent);
            }
            self::markConsentRejected($consent, $request);

            return true;
        }, 3);
        if (! $recorded) {
            return self::hasPendingErasure((int) $consent->proposal_id) ? self::RESULT_PENDING_ERASURE : self::RESULT_ALREADY_WITHDRAWN;
        }
        try {
            if ($proposal) {
                // Keep recovery evidence until notifications and their late logs are clean.
                self::reconcileWithdrawal((int) $proposal->id, false);
            }
            \App\Models\EmailAiSummary::withProcessLocks($proposal ? [(int) $proposal->id] : [], function () use ($proposal, $consent, $context): void {
                if ($proposal) {
                    // A recovery worker may have completed cleanup before this lock was acquired.
                    if (! self::hasPendingErasure((int) $proposal->id)) {
                        return;
                    }
                } else {
                    self::anonymiseAllConsents($proposal);
                }

                // Best-effort post-transaction notifications.
                $context['banks_notified'] = $proposal !== null && $context['bank_recipients'] !== []
                    && EmailNotificationService::isEnabled(self::BANK_NOTICE_KEY);
                self::notifyClient($consent, $proposal, $context);
                self::notifyStaff($consent, $proposal, $context);
                if ($proposal) {
                    RgpdCancellationNotifier::notify($proposal, $context['co_holders'] ?? [], $context['old_stage'] ?? null);
                    if ($context['banks_notified']) {
                        self::notifyBanks($proposal, $context);
                    }
                }

                // Mail delivery can write the original recipient back after anonymisation.
                self::purgeLateNotificationLogs($proposal, $context);
                // LF-100657 (validation): a document file a disk refused to
                // delete keeps the erasure intent, so mida:reconcile-erasures
                // retries it instead of leaving the file reachable for good.
                if ($proposal && ! self::documentFilesRemain($proposal)) {
                    DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposal->id)->delete();
                }
            });
        } catch (Throwable $e) {
            if ($proposal) {
                Log::warning('RGPD withdrawal recorded; erasure pending', ['proposal_id' => $proposal->id, 'error_class' => $e::class]);

                return self::RESULT_PENDING_ERASURE;
            }
            throw $e;
        }

        return $proposal && self::hasPendingErasure((int) $proposal->id)
            ? self::RESULT_PENDING_ERASURE
            : self::RESULT_OK;
    }

    /**
     * LF-100657 (validation) — does this process still have a document whose
     * file a disk refused to delete during the purge (row unpurged, path kept)?
     * While it does, the erasure is not complete and its intent must stay.
     */
    private static function documentFilesRemain(Proposal $proposal): bool
    {
        return Document::ofProcess($proposal)
            ->whereNull('purged_at')
            ->whereNotNull('path')
            ->exists();
    }

    public static function hasPendingErasure(int $proposalId): bool
    {
        return DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->exists();
    }

    /** Idempotent recovery uses primary durable intent; auxiliary failures leave it intact. */
    public static function reconcileWithdrawal(int $proposalId, bool $complete = true): void
    {
        if (! self::hasPendingErasure($proposalId)) {
            return;
        }
        DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)
            ->increment('attempts', 1, ['updated_at' => now()]);

        // Clean core data without auxiliary locks; transactional summaries go first
        // so a later MyISAM source change cannot leave their private bytes behind.
        \App\Models\EmailAiSummary::purgeProposal($proposalId);
        DB::transaction(function () use ($proposalId): void {
            $intent = DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->lockForUpdate()->first();
            if (! $intent) {
                return;
            }
            $proposal = Proposal::whereKey($proposalId)->lockForUpdate()->first();
            $consent = ProposalRgpdConsent::find($intent->consent_id);
            if ($proposal && ! $consent) {
                throw new \RuntimeException('RGPD withdrawal evidence unavailable; erasure remains pending.');
            }
            if ($proposal && $consent) {
                $proposal->loadProposalDetails();
                self::cleanupWithdrawal($proposal, $consent);
            }
        }, 3);
        \App\Models\EmailAiSummary::withProcessLocks([$proposalId], function () use ($proposalId, $complete): void {
            // Catch a summary publication which raced the initial primary cleanup.
            \App\Models\EmailAiSummary::purgeProposal($proposalId);
            $store = app(\App\Services\Mida\MidaFragmentStore::class);
            if ($store->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $proposalId)->whereNotNull('pending_erasure')->exists()) {
                // Older discovery may be the only surviving link to already removed sources.
                $store->reconcileErasure($proposalId);
            }
            DB::transaction(function () use ($proposalId, $complete, $store): void {
                $intent = DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->lockForUpdate()->first();
                if (! $intent) {
                    return;
                }
                $plan = json_decode($intent->mida_plan, true, 512, JSON_THROW_ON_ERROR);
                $proposal = Proposal::whereKey($proposalId)->lockForUpdate()->first();
                $consent = ProposalRgpdConsent::find($intent->consent_id);
                if ($proposal && ! $consent) {
                    throw new \RuntimeException('RGPD withdrawal evidence unavailable; erasure remains pending.');
                }
                // Publish permanent receipt tombstones only after the primary
                // legal decision is durable. Physical cleanup alone would let
                // a late provider reuse old ciphertext once this intent is gone.
                $store->beginWithdrawal($proposalId, $plan);
                if (! $store->retryWithdrawalPurge($proposalId)) {
                    throw new \RuntimeException('RGPD withdrawal recorded; MIDA erasure remains pending.');
                }
                if ($proposal && $consent) {
                    $proposal->loadProposalDetails();
                    self::purgeMidaMessages($proposal, $consent);
                }
                // LF-100657 (validation): not while a refused document file is still on disk.
                if ($complete && ! ($proposal && self::documentFilesRemain($proposal))) {
                    DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->delete();
                }
            }, 3);
        });
    }

    private static function cleanupWithdrawal(Proposal $proposal, ProposalRgpdConsent $consent): void
    {
        // First, while the emails are still readable: the two steps below
        // replace them with placeholders, and marketing_consents is keyed
        // by email.
        self::deleteMarketingConsents($proposal, $consent);
        // Also before the anonymisation: older Mida conversations are found
        // by the holders' names, which the next two steps overwrite.
        self::anonymiseAllConsents($proposal);
        // Before anonymiseAccountHolders(), which is what it reads to tell
        // a row addressed to the client from one addressed to a bank.
        self::anonymiseEmailLogs($proposal);
        // Also before anonymiseAccountHolders(): the holders' real phone
        // numbers are the only link from this proposal to the inbound
        // WhatsApp messages that never matched a process.
        self::anonymiseWhatsAppMessages($proposal);
        self::purgeProcessEmails($proposal);
        self::anonymiseAccountHolders($proposal);
        self::purgeDocuments($proposal);
        self::purgeFines($proposal);
        self::deleteBankSendDrafts($proposal);
        self::deleteAgendaEntries($proposal);
        self::purgeClientReport($proposal);
        self::anonymiseProcessFreeText($proposal);
        self::anonymiseOriginatingLeads($proposal);
        self::anonymiseProcessNotes($proposal);
        self::anonymiseStatusHistories($proposal);
        self::deleteSimulationMaps($proposal);
        self::deletePortalRobotRuns($proposal);
        self::deleteMidaPhoneCalls($proposal);
        self::anonymiseSupportTickets($proposal);
        self::deleteStaffNotifications($proposal);
    }

    /**
     * Quando a retirada que apagou este processo aconteceu: o `rejected_at` do
     * titular que a fez (só uma data, nenhum dado pessoal). Null se não houver.
     */
    public static function withdrawnAt(ProposalRgpdConsent $consent): ?\Illuminate\Support\Carbon
    {
        $at = ProposalRgpdConsent::where('proposal_id', $consent->proposal_id)->whereNotNull('rejected_at')->max('rejected_at');

        return $at ? \Illuminate\Support\Carbon::parse($at) : null;
    }

    public static function isAnonymised(ProposalRgpdConsent $consent): bool
    {
        return $consent->client_name === self::PURGED_PLACEHOLDER
            && $consent->client_nif === null;
    }

    private static function markConsentRejected(ProposalRgpdConsent $consent, Request $request): void
    {
        $consent->update([
            'rejected_at' => now(),
            'rejected_ip' => $request->ip(),
            'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);
    }

    /**
     * Marketing opt-ins are a separate register, keyed by email rather than by
     * proposal, so the anonymisation the rest of this service does would leave
     * them untouched — a standing record of the person, with their email, IP
     * and user agent, surviving a withdrawal.
     *
     * These rows are deleted rather than anonymised: nothing references their
     * id, so unlike documents (kept with purged_at so the audit chain holds)
     * there is no chain to preserve, and an anonymised row could no longer
     * serve as the suppression list that was the reason to keep declines.
     *
     * MUST run before anonymiseAllConsents()/anonymiseAccountHolders(), which
     * overwrite the very emails this looks up.
     */
    private static function deleteMarketingConsents(?Proposal $proposal, ProposalRgpdConsent $consent): void
    {
        $normalise = fn ($email) => mb_strtolower(trim((string) $email));

        $emails = collect([$consent->client_email]);

        if ($proposal) {
            $emails = $emails->merge(
                $proposal->proposalRgpdConsents()->pluck('client_email')
            );

            $proposal->loadProposalDetails();
            $emails = $emails->merge(
                collect($proposal->proposalDetails?->accountHolders ?? [])->pluck('email')
            );
        }

        $emails = $emails->map($normalise)->filter()->unique()->values();

        if ($emails->isEmpty() && ! $proposal) {
            return;
        }

        MarketingConsent::query()
            ->where(function ($q) use ($emails, $proposal) {
                if ($emails->isNotEmpty()) {
                    $q->whereIn('email', $emails->all());
                }

                // The financing form links the row to the proposal itself, so
                // catch it even if the email has since changed. Grouped so the
                // orWhere cannot widen the delete beyond this proposal.
                if ($proposal) {
                    $q->orWhere(function ($inner) use ($proposal) {
                        $inner->where('consentable_type', $proposal->getMorphClass())
                            ->where('consentable_id', $proposal->getKey());
                    });

                    // E o registado contra a lead que originou o processo (o
                    // simulador grava-o na Lead), mesmo que o email seja outro.
                    $leadIds = \App\Models\Lead::where('proposal_id', $proposal->id)->pluck('id');
                    if ($leadIds->isNotEmpty()) {
                        $q->orWhere(function ($inner) use ($leadIds) {
                            $inner->where('consentable_type', (new \App\Models\Lead)->getMorphClass())
                                ->whereIn('consentable_id', $leadIds->all());
                        });
                    }
                }
            })
            ->delete();
    }

    /**
     * Strips identifying data from every consent row tied to the proposal
     * (covers the case where a 2nd holder also has a consent record). Keeps
     * timestamps (signed_at, rejected_at) + IPs as legal proof that the
     * acceptance and the withdrawal both took place.
     *
     * client_nif goes too: it is a national identifier, the sibling column on
     * account_holders is already nulled here, and it was surfacing in clear
     * text in the consent-proof dialog on a process reported as erased. The
     * NIF is only needed to authenticate the withdrawal itself, and withdraw()
     * returns ALREADY_WITHDRAWN before it ever reaches that check on a consent
     * that has been through here.
     */
    private static function anonymiseAllConsents(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->each(function ($c) {
            $c->update(self::consentAnonymisationChanges($c));
        });
    }

    /**
     * Os valores que a retirada escreve numa linha de consentimento. Público
     * para o rgpd:backfill-purged-consents (LF-100502) deixar as linhas
     * purgadas antes de 31/08 iguais às de hoje sem copiar a lista.
     *
     * @return array<string, mixed>
     */
    public static function consentAnonymisationChanges(ProposalRgpdConsent $c): array
    {
        $changes = [
            'client_name'        => self::PURGED_PLACEHOLDER,
            'client_email'       => self::PURGED_PLACEHOLDER,
            'client_nif'         => null,
            'client_phone'       => null,
            'signed_user_agent'  => null,
            // LF-1494: the company a managing partner signed for. On a small
            // company its email is often the partner's own address.
            'company_name'       => $c->company_name !== null ? self::PURGED_PLACEHOLDER : null,
            'company_nif'        => null,
            'company_email'      => null,
        ];

        // A full Art. 17 withdrawal revokes every consent, including the
        // optional marketing one — otherwise the proof would keep asserting
        // "Autorizado" for a withdrawn titular.
        //
        // But ONLY a granted consent is demoted. A `null` means the titular
        // was never asked (the consent predates the granular-marketing
        // feature), and writing `false` there would make the proof print
        // "Não Autorizado" — an answer nobody ever gave. That fabricated
        // value is the very thing this column exists to remove, and today
        // `null` is the common case, not the exception.
        //
        // And `marketing_consent_at` is NOT touched: it is the Art. 7 record
        // of WHEN the consent was given. Overwriting it with the withdrawal
        // time destroys it, whereas signed_at/rejected_at/the IPs are kept
        // above precisely because they are legal proof. The withdrawal has
        // its own stamp in `rejected_at`.
        if ($c->marketing_consent === true) {
            $changes['marketing_consent'] = false;
        }

        return $changes;
    }

    /**
     * Both titulares — even the one who did not withdraw — get anonymised, by
     * design: the proposal can't continue without RGPD from all holders, so
     * we treat the cancellation as a clean break for everyone involved.
     */
    private static function anonymiseAccountHolders(?Proposal $proposal): void
    {
        if (! $proposal || ! $proposal->proposalDetails) {
            return;
        }
        // LF-1494: the company of a company-type process goes with its partners.
        if ($proposal->proposalDetails->company_name !== null) {
            $proposal->proposalDetails->forceFill([
                'company_name'  => self::PURGED_PLACEHOLDER,
                'company_nif'   => null,
                'company_email' => null,
            ])->save();
        }
        AccountHolder::where('funding_proposal_id', $proposal->proposalDetails->id)
            ->each(function ($holder) {
                $holder->name = self::PURGED_PLACEHOLDER;
                $holder->email = 'removido@removido.local';
                $holder->phone_number = self::PURGED_PLACEHOLDER;
                $holder->nif = null;
                $holder->birth_date = null;
                $holder->whatsapp_opt_in = false;
                // The evidence goes with the consent it evidences (fase 1).
                // whatsapp_opt_in_text especially: it is the only column that
                // would survive the purge still asserting, in words, that a
                // person now called "Removido" authorised contact by WhatsApp.
                $holder->whatsapp_opt_in_at = null;
                $holder->whatsapp_opt_in_by = null;
                $holder->whatsapp_opt_in_source = null;
                $holder->whatsapp_opt_in_text = null;
                $holder->whatsapp_opt_in_ip = null;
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
        if (! $proposal) {
            return;
        }
        // LF-100657 (auditoria #66): também os documentos ligados só a um
        // titular deste processo (proposal_id nulo). Os titulares já foram
        // anonimizados mas mantêm o id, por isso a seleção ainda os encontra.
        self::purgeDocumentRows(Document::ofProcess($proposal));

        // LF-1101 — o título dos pedidos «Outros documentos» é escrito pela
        // gestora para ESTE cliente e pode nomeá-lo («CV da Joana»). A linha
        // fica (os ficheiros expurgados apontam para ela), o texto não.
        \App\Models\FundingRequiredDocument::where('proposal_id', $proposal->id)
            ->update(['title' => self::PURGED_PLACEHOLDER, 'subtitle' => null]);

        // LF-1792 — o formulário anexado a esses pedidos pode vir já
        // preenchido com os dados do cliente: o ficheiro sai do disco e a linha
        // deixa de apontar para ele. Um delete recusado (os discos não lançam)
        // deixa o caminho, para a próxima passagem ou o «Eliminar processo» o
        // encontrar; o nome do ficheiro sai sempre.
        \App\Models\FundingRequiredDocument::where('proposal_id', $proposal->id)
            ->whereNotNull('template_path')
            ->each(function ($request) {
                $deleted = DocumentStorageService::deleteFile($request->template_path);
                if (! $deleted) {
                    Log::warning('RGPD withdraw: extra-request template kept on disk', ['request_id' => $request->id]);
                }
                $request->update([
                    'template_path' => $deleted ? null : $request->template_path,
                    'template_name' => null,
                ]);
            });

        // Files the Gestora de Crédito attached by hand to an email for a bank
        // live outside the `documents` table, so walking that table alone left
        // client paperwork on disk after a withdrawal. They carry no row to
        // flag, so the whole directory goes.
        \App\Http\Controllers\ProcessManagementController::purgeBankEmailAttachments($proposal);

        // Mesma lacuna, mesmo remédio (LF-1146): a simulação de seguro que a GC
        // carregou para o relatório vive no disco privado, fora da tabela
        // `documents`, e traz o nome e os números do cliente.
        \App\Http\Controllers\ProcessManagementController::purgeClientReportInsurance($proposal);

        // LF-1459: os anexos carregados para os emails ao cliente vivem na
        // pasta do processo, fora da tabela `documents`; o texto e o link de
        // resposta morrem com eles. (Os documentos anexados por id e as
        // respostas do cliente são linhas de `documents` e já saíram acima.)
        \App\Services\ProcessClientEmailService::purgeFor($proposal);

        // Rows that already ran (or were cancelled before) keep their audit
        // skeleton — status, when — but not their text: the note is whatever
        // the GC wrote about the client, the subject carries the holders' full
        // name and NIF (LF-100095), and a failure `error` can name the
        // client's own files — the dossier-incompleto message lists them
        // (LF-1119). None of it may survive a withdrawal. This runs BEFORE the
        // pending-rows cancellation so it cannot blank the RGPD marker that
        // cancellation is about to write.
        \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
            ->where('status', '!=', 'pending')
            ->update([
                'note' => self::PURGED_PLACEHOLDER,
                'subject' => self::PURGED_PLACEHOLDER,
                'error' => null,
                // `attachments` guarda [{path, name, mime}] dos ficheiros que
                // foram anexados: o `name` é o nome do ficheiro do cliente
                // ("CC Joana Martins.pdf") e o `path` aponta para bytes que o
                // purgeBankEmailAttachments() acima já apagou. O que fica é a
                // linha do histórico — banco, quando, estado —, não a lista dos
                // papéis do cliente.
                'attachments' => null,
            ]);

        // Nothing may still be queued to go out to a bank from a process whose
        // consent was withdrawn — and the queued text goes with it.
        \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'cancelled',
                'attachments' => null,
                'error' => 'Consentimento RGPD retirado.',
                'note' => self::PURGED_PLACEHOLDER,
                'subject' => self::PURGED_PLACEHOLDER,
            ]);
    }

    /**
     * The document loop of the purge, shared with the insurance RGPD erasure
     * (LF-1773): the file leaves both disks and the row stays blanked with
     * `purged_at`; a disk that refuses the delete (disks do not throw) leaves
     * the path and a null `purged_at`, logged, so the next pass finds the file.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Document>  $documents
     */
    public static function purgeDocumentRows($documents): void
    {
        $documents
            ->whereNull('purged_at')
            ->each(function ($doc) {
                $deleted = true;
                if ($doc->path) {
                    try {
                        // Both disks: an erasure that left the pre-LF-100089
                        // public copy in place would keep serving the document
                        // at /storage/... after the client withdrew consent.
                        // Disks do not throw: a refused delete is a false.
                        $deleted = DocumentStorageService::deleteFile($doc->path);
                    } catch (Throwable $e) {
                        $deleted = false;
                        Log::warning('RGPD withdraw: failed to delete document file', [
                            'document_id' => $doc->id,
                            'error_class' => $e::class,
                        ]);
                    }
                }
                if (! $deleted) {
                    // LF-100657: the file is still on disk, so the row must not
                    // say it was purged. The name and note go now; the path and
                    // a null purged_at stay, so the next purge or process delete
                    // still finds the file.
                    Log::warning('RGPD withdraw: document file kept, row left unpurged', ['document_id' => $doc->id]);
                    $doc->update(['name' => self::PURGED_PLACEHOLDER, 'review_note' => null]);

                    return;
                }
                $doc->update([
                    'name' => self::PURGED_PLACEHOLDER,
                    'path' => null,
                    'url' => null,
                    // Why the GC rejected the file ("CC da Joana caducado") is
                    // about the person, not the process; the review status stays.
                    'review_note' => null,
                    'purged_at' => now(),
                ]);
            });
    }

    /**
     * FINEs (LF-100183).
     *
     * A FINE — Ficha de Informação Normalizada Europeia — is the bank's own
     * offer document, and it carries the client's NAME, NIF, loan amount, term
     * and rates. It lives in its own table (`bank_fines`), outside `documents`,
     * with the PDF on the private disk, so `purgeDocuments()` never saw it: a
     * withdrawal reported a complete erasure while the file and the row stayed.
     * `fine_extractions` is the same data a second time — the model's reading
     * of the PDF (name, NIF, amounts, rates) in `extracted`/`mapped`/
     * `scenarios`/`raw_response`, plus the uploaded filename — and it exists
     * even for a FINE the GC only analysed and never submitted.
     *
     * The rows are kept, not deleted, following `purgeDocuments()`: `purged_at`
     * says the FINE existed and was expurged for RGPD reasons, and what stays
     * (which bank, which rate scenario, when) is a fact about the process, not
     * about the person — the same line `anonymiseEmailLogs()` draws when it
     * keeps `bank_name` and drops everything else.
     */
    private static function purgeFines(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        // Bytes first, and by directory: every FINE of the process — submitted
        // or merely analysed — is stored under the same per-process folder, so
        // one delete covers both tables plus any file whose row is already gone.
        \App\Http\Controllers\ProcessManagementController::purgeFines($proposal);

        // LF-100380: os nomes das ofertas a mais, lidos antes de serem
        // apagados — para reduzir o banco escolhido pelo cliente, lá em baixo.
        $offerBanks = \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->whereNotNull('offer_label')
            ->get(['bank_name', 'offer_label'])
            ->mapWithKeys(fn ($f) => [\App\Support\BankNameMatcher::normalize($f->offer_label) => $f->bank_name])
            ->all();
        $fineBanks = \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->pluck('bank_name')
            ->map(fn ($name) => \App\Support\BankNameMatcher::normalize($name))
            ->all();

        // `whereNull('purged_at')` as in purgeDocuments(): a second withdrawal
        // must not restamp a row that was already expurged.
        \App\Models\BankFine::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->update([
                // O nome do ficheiro é escolhido pelo banco ou pela GC e traz,
                // quase sempre, o nome do cliente.
                'original_name' => self::PURGED_PLACEHOLDER,
                // LF-100380: o nome da oferta é texto livre da GC e pode citar
                // o cliente («CGD – obras da casa da Maria»).
                'offer_label' => null,
                'path' => null,
                'size' => null,
                'purged_at' => now(),
            ]);

        \App\Models\FineExtraction::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->update([
                'original_filename' => self::PURGED_PLACEHOLDER,
                'stored_path' => null,
                // Tudo o que o modelo leu da FINE: nome, NIF, montante, prazo,
                // taxas — em três formatos (normalizado, mapeado para o Mapa de
                // Simulações, por cenário) mais a resposta em bruto.
                'extracted' => null,
                'confidence' => null,
                'mapped' => null,
                'scenarios' => null,
                'raw_response' => null,
                // A mensagem de erro de uma extração falhada cita o ficheiro.
                'error_message' => null,
                'purged_at' => now(),
            ]);

        // LF-100380: o banco escolhido pelo cliente é o cabeçalho da coluna, e
        // o de uma oferta a mais é texto livre da GC («CGD – obras da casa da
        // Maria»). Fica só o banco — é esse o facto que se guarda: o nome da
        // FINE dessa oferta, o código de um banco conhecido, ou o marcador.
        $chosen = trim((string) $proposal->selected_bank_name);
        if ($chosen !== '' && ! isset(\App\Support\BankNameMatcher::lookup()[\App\Support\BankNameMatcher::normalize($chosen)])) {
            $norm = \App\Support\BankNameMatcher::normalize($chosen);
            $offerBank = collect($offerBanks)->first(fn ($bank, $label) => $label === $norm);
            $code = \App\Support\BankNameMatcher::canonical($chosen);
            $known = array_key_exists($code, \App\Support\BankNameMatcher::ALIASES);
            $reduced = $offerBank ?: ($known ? $code : null);
            // Um banco fora da tabela: fica quando é o nome de um banco de
            // uma FINE do processo (o cabeçalho era o próprio banco).
            if ($reduced === null && in_array($norm, $fineBanks, true)) {
                $reduced = $chosen;
            }
            if ($reduced !== $chosen) {
                Proposal::whereKey($proposal->id)->update(['selected_bank_name' => $reduced ?? self::PURGED_PLACEHOLDER]);
            }
        }
    }

    /**
     * `bank_send_drafts` (LF-100186).
     *
     * The draft of the note the Gestora de Crédito is writing to the banks,
     * saved per process until it is sent or discarded. The text is free-form
     * and routinely names the client and describes their financial situation.
     *
     * Deleted, not anonymised: a draft is something that never happened. It has
     * no audit value — nothing references its id, and the record of what WAS
     * sent lives in `proposal_email_logs` and `scheduled_bank_sends`, both of
     * which this service purges and keeps. Same reasoning as
     * `deleteMarketingConsents()`.
     *
     * The row holds no file paths of its own: `document_ids` points at
     * `documents` rows, whose bytes `purgeDocuments()` has already deleted.
     */
    private static function deleteBankSendDrafts(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->delete();
    }

    /**
     * LF-1712 — as entradas de agenda ligadas ao processo e às leads que o
     * originaram (as mesmas que o anonymiseOriginatingLeads() anonimiza): o
     * título é escrito pela equipa e pode nomear o cliente. Apagadas (não
     * anonimizadas): uma reunião sem o registo não tem valor.
     */
    private static function deleteAgendaEntries(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        $leadIds = \App\Models\Lead::where('proposal_id', $proposal->id)->pluck('id');
        \App\Models\AgendaEntry::where(function ($q) use ($proposal, $leadIds) {
            $q->where(fn ($p) => $p->where('subject_type', 'processo')->where('subject_id', $proposal->id));
            if ($leadIds->isNotEmpty()) {
                $q->orWhere(fn ($l) => $l->where('subject_type', 'lead')->whereIn('subject_id', $leadIds->all()));
            }
        })->delete();
    }

    /**
     * The client report (LF-1158) — the most sensitive text in the process.
     *
     * `body` is what the Gestora de Crédito writes to the client about their
     * situation; `ai_draft` is Mida's version of the same, and
     * `ai_draft_recommendation` the bank, monthly total and rule it was bound
     * to. LF-1146 already purged the attached insurance PDF, but the text in
     * the database stayed behind.
     *
     * The row is kept with `purged_at`, like a document or a FINE: what stays
     * (whether a report existed, whether and when it was sent, which model
     * drafted it) is a fact about the process.
     */
    private static function purgeClientReport(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        \App\Models\ProposalClientReport::where('proposal_id', $proposal->id)
            ->whereNull('purged_at')
            ->update([
                'body' => self::PURGED_PLACEHOLDER,
                'ai_draft' => null,
                'ai_draft_recommendation' => null,
                'purged_at' => now(),
            ]);
    }

    /**
     * Free text about the client that lives on the process itself rather than
     * in a table of its own (LF-1158, LF-100199):
     *  - `funding_proposals.notes`, the team's notes on the process;
     *  - `proposals.docs_last_rejection_note`, the message the GC sent back with
     *    the documents ("Joana, falta o IRS de 2025");
     *  - `proposals.process_notes`, the legacy free-text column the process
     *    notes table replaced.
     *
     * Only filled columns are replaced: a "Removido" where there never was
     * anything would suggest text that did not exist.
     */
    private static function anonymiseProcessFreeText(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        DB::table('funding_proposals')
            ->where('proposal_id', $proposal->id)
            ->whereNotNull('notes')
            ->update([
                'notes' => self::PURGED_PLACEHOLDER,
                'updated_at' => now(),
            ]);

        foreach (['docs_last_rejection_note', 'process_notes'] as $column) {
            DB::table('proposals')
                ->where('id', $proposal->id)
                ->whereNotNull($column)
                ->update([$column => self::PURGED_PLACEHOLDER]);
        }

        // Os dois links públicos do processo e o que o cliente deixou ao usá-los.
        //
        // `bank_selected_confirmed_ip` é o endereço IP do titular, gravado
        // quando ele escolheu o banco na página pública — o mesmo tipo de dado
        // que já se apaga em `real_estate_leads.ip_address` e em
        // `proposal_rgpd_consents.signed_user_agent`. Os tokens vão atrás: são
        // as chaves que abrem essas páginas a quem tiver o email, e um processo
        // expurgado não tem página nenhuma para abrir (a guarda do
        // DocumentUploadController fecha a porta; isto tira-lhe a chave).
        DB::table('proposals')
            ->where('id', $proposal->id)
            ->update([
                'bank_selected_confirmed_ip' => null,
                'docs_request_token'         => null,
                'bank_choice_token'          => null,
                // LF-100522: o cenário sem tipo é identificado pelo nome livre
                // do separador (pode ser o do cliente); o mapa vai-se, a
                // impressão vai com ele.
                'bank_choice_scenario_fingerprint'   => null,
                'bank_selected_scenario_fingerprint' => null,
            ]);
    }

    /**
     * The lead this process was converted from (LF-1158) is the same person who
     * withdrew: their name, email, phone and the notes about them go, on the
     * lead, on its timeline, and on the real-estate site inquiry it came from.
     *
     * What stays is the sales funnel — source, status, who worked it, when — so
     * the Centro de Leads numbers still add up. Timeline notes are replaced
     * rather than sorted: some are structural ("Estado: Novo → Contactado"),
     * but the note and attempt entries are whatever the consultant typed. The
     * `meta` column is kept: it holds states, the source, staff ids/names and
     * the proposal number, never the client.
     *
     * Once the lead matches no one, the lead capture's dedupe cannot reattach
     * a returning person to it, which is the point.
     */
    public static function anonymiseOriginatingLeads(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        $leads = \App\Models\Lead::where('proposal_id', $proposal->id)->get(['id', 'name', 'email', 'phone', 'real_estate_lead_id']);
        if ($leads->isEmpty()) {
            return;
        }

        // LF-100644, revisão #80 — o pedido ligado à lead pode ser de outra
        // pessoa (o dedupe liga-o por um contacto partilhado): só sai se for da
        // pessoa da lead (RealEstateLead::isPersonOfLead), comparado ANTES de a
        // lead ser anonimizada aqui em baixo. Os outros ficam e vão para o log.
        $inquiries = [];
        $review = [];
        foreach ($leads->whereNotNull('real_estate_lead_id') as $lead) {
            $row = DB::table('real_estate_leads')->where('id', $lead->real_estate_lead_id)
                ->where(fn ($q) => $q->whereNotNull('name')->orWhereNotNull('email')->orWhereNotNull('phone')
                    ->orWhereNotNull('notes')->orWhereNotNull('ip_address')->orWhereNotNull('user_agent'))
                ->first(['id', 'name', 'email', 'phone']);
            if (! $row) {
                continue;
            }
            if (\App\Models\RealEstateLead::isPersonOfLead($row, $lead, mb_strtolower(trim((string) $lead->email)), \App\Models\Lead::normalisePhone($lead->phone), linked: true)) {
                $inquiries[] = (int) $row->id;
            } else {
                $review[] = (int) $row->id;
            }
        }
        if ($review !== []) {
            Log::warning('LF-100644: pedidos imobiliários ligados às leads do processo retirado ficaram por confirmar (a identidade não está provada)', [
                'proposal_id' => $proposal->id,
                'real_estate_lead_ids' => $review,
            ]);
        }

        DB::table('leads')
            ->whereIn('id', $leads->pluck('id'))
            ->update([
                'name' => self::PURGED_PLACEHOLDER,
                'email' => null,
                'phone' => null,
                'phone_normalized' => null,
                'notes' => null,
                'updated_at' => now(),
            ]);

        DB::table('lead_activities')
            ->whereIn('lead_id', $leads->pluck('id'))
            ->whereNotNull('note')
            ->update([
                'note' => self::PURGED_PLACEHOLDER,
                'updated_at' => now(),
            ]);

        // O `meta` da linha do tempo é quase todo funil (estados, origem, ids da
        // equipa, montantes) e fica. Mas cada submissão do Simulador de Crédito
        // escreve lá também as datas de nascimento dos proponentes e os contactos
        // que a pessoa deu nessa submissão (CreditSimulatorController::
        // logSimulation), e o Centro de Leads mostra-os: essas chaves saem.
        DB::table('lead_activities')
            ->whereIn('lead_id', $leads->pluck('id'))
            ->whereNotNull('meta')
            ->get(['id', 'meta'])
            ->each(function ($activity) {
                $meta = json_decode((string) $activity->meta, true);
                if (! is_array($meta)) {
                    return;
                }
                $kept = array_diff_key($meta, array_flip(self::LEAD_ACTIVITY_PERSONAL_META_KEYS));
                if ($kept !== $meta) {
                    DB::table('lead_activities')->where('id', $activity->id)->update([
                        'meta' => json_encode($kept, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);
                }
            });

        // A simulação que trouxe a lead (#286, 1:1 com a lead): as datas de
        // nascimento dos proponentes são da pessoa e saem, como saem as dos
        // titulares em anonymiseAccountHolders(). Montante, valor de aquisição,
        // prazo, tipo de financiamento e os consentimentos dados ficam: são os
        // números do funil e a prova do que foi aceite, sem a pessoa.
        DB::table('lead_credit_simulations')
            ->whereIn('lead_id', $leads->pluck('id'))
            ->update([
                'birth_date_1' => null,
                'birth_date_2' => null,
                'updated_at' => now(),
            ]);

        self::anonymiseLeadPeople($leads->pluck('id'));

        // Os alertas internos sobre a lead (nova lead do simulador, lead
        // atribuída, pedido de financiamento) guardam no `data` o nome, o email e
        // o telefone da pessoa, e apontam para a Lead, não para o processo — o
        // deleteStaffNotifications() não os via. Mesmo par que o
        // LeadController::purgeStaffNotifications() apaga.
        DB::table('notifications')
            ->where('data->related_model_type', (new \App\Models\Lead)->getMorphClass())
            ->whereIn('data->related_model_id', $leads->pluck('id')->all())
            ->delete();

        // As simulações de seguro ligadas à lead (LF-100249) guardam o email, o
        // telefone e o NIF (colunas, form_data e a resposta da seguradora), e os
        // alertas sobre elas apontam para a Simulation. Saem as duas, como no
        // LeadController::purgeLinkedSimulations().
        $simulationIds = \App\Models\Simulation::idsForErasedLeads($leads->pluck('id'));
        if ($simulationIds->isNotEmpty()) {
            DB::table('notifications')
                ->where('data->related_model_type', (new \App\Models\Simulation)->getMorphClass())
                ->whereIn('data->related_model_id', $simulationIds->all())
                ->delete();
            DB::table('simulations')->whereIn('id', $simulationIds->all())->delete();
        }

        if ($inquiries !== []) {
            DB::table('real_estate_leads')
                ->whereIn('id', $inquiries)
                ->update([
                    'name' => null,
                    'email' => null,
                    'phone' => null,
                    'notes' => null,
                    'ip_address' => null,
                    'user_agent' => null,
                    // Revisão 17/11 (#916) — como no apagamento da lead: a marca e
                    // os nulos no mesmo UPDATE, o trigger não deixa repô-los.
                    'erased_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * A PESSOA por trás da lead (LF-1137 / #286).
     *
     * O #286 guarda o nome, o email e o telefone da pessoa em `lead_people` e
     * deixa em `leads.person_id` o ponteiro (toda a lead nova nasce ligada à sua
     * pessoa — Lead::booted). Limpar só as colunas da lead deixava a pessoa com
     * os contactos intactos, e o dedupe da captura voltava a colar-lhe a
     * próxima lead.
     *
     * A pessoa é anonimizada mesmo quando tem OUTRAS leads: quem pediu para ser
     * esquecido é a pessoa, e é o mesmo raciocínio do deleteMarketingConsents(),
     * que já apaga o registo de marketing por email, fora deste processo. Fica
     * registado no log quando isso aconteceu, porque afeta leads que não são
     * deste processo — decisão a confirmar pela L&F, como as outras do LF-1158.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $leadIds
     */
    private static function anonymiseLeadPeople($leadIds): void
    {
        $personIds = DB::table('leads')
            ->whereIn('id', $leadIds)
            ->whereNotNull('person_id')
            ->pluck('person_id')
            ->unique();

        if ($personIds->isEmpty()) {
            return;
        }

        $otherLeads = DB::table('leads')
            ->whereIn('person_id', $personIds)
            ->whereNotIn('id', $leadIds)
            ->count();

        DB::table('lead_people')
            ->whereIn('id', $personIds)
            ->update([
                'name' => self::PURGED_PLACEHOLDER,
                'email' => null,
                'phone' => null,
                'phone_normalized' => null,
                'updated_at' => now(),
            ]);

        if ($otherLeads > 0) {
            Log::info('Expurgo RGPD: pessoa da lead anonimizada com leads noutros processos', [
                'people' => $personIds->count(),
                'other_leads' => $otherLeads,
            ]);
        }
    }

    /**
     * Mida conversations (LF-100199). `get_process` returns the process notes
     * and the assistant's reply repeats them; the question is where the user
     * writes about the client. Both are stored in `mida_messages`, which has no
     * key to the process, so the withdrawal could not find them.
     *
     * Two ways in:
     *  - `mida_message_proposals`, which MidaChatService fills for every turn a
     *    process tool read or wrote;
     *  - for conversations older than that link, the text itself: the process
     *    number, or a holder's FULL name. A first name alone would catch other
     *    people, and a number made only of digits would catch amounts, so
     *    neither is used. The match is on word boundaries (LFS.09.901 does not
     *    match LFS.09.9010).
     *
     * The message rows stay, with the text replaced, so the conversation keeps
     * its shape. A conversation's title is replaced when it names the process
     * or a holder, or when it was taken from a purged question (that is how
     * MidaChatService titles a new conversation).
     *
     * MUST run before anonymiseAllConsents()/anonymiseAccountHolders(), which
     * overwrite the names this looks for.
     */
    public static function purgeMidaMessages(?Proposal $proposal, ?ProposalRgpdConsent $consent = null): void
    {
        \App\Services\Mida\MidaPrivateQueries::run(fn () => self::purgeMidaContent($proposal, $consent));
    }

    /** Capture discovery before holders/source disappear; persist IDs, never their text. */
    public static function midaPurgePlan(Proposal $proposal, ?AccountHolder $holder = null): array
    {
        return \App\Services\Mida\MidaPrivateQueries::run(function () use ($proposal, $holder): array {
            [$numbers, $names] = self::midaSearchTerms($proposal, null);
            // LF-101119: what tells these people from a namesake in a Mida tool call.
            $people = collect($proposal->proposalDetails?->accountHolders ?? []);
            $identifiers = $people->flatMap(fn ($person) => [$person->nif, $person->email, $person->phone_number])
                ->merge($proposal->proposalRgpdConsents()->get(['client_nif', 'client_email'])->flatMap(fn ($c) => [$c->client_nif, $c->client_email]));
            // LF-101144: each person's own NIFs, the consent's (taken at signing) too, so a
            // NIF corrected since still counts as theirs; a person with none proves nothing.
            $consents = $proposal->proposalRgpdConsents()->get(['account_holder_id', 'client_nif', 'client_email']);
            $belongs = fn ($consent, $person) => (int) $consent->account_holder_id === (int) $person->id
                || ($consent->account_holder_id === null && $consent->client_email !== null && mb_strtolower((string) $consent->client_email) === mb_strtolower((string) $person->email));
            $nifsOf = fn ($person) => array_merge([$person->nif], $consents->filter(fn ($c) => $belongs($c, $person))->pluck('client_nif')->all());
            $personNifs = $people->map($nifsOf)->values()->all();
            // A consent of nobody on the process now (holder removed) is a person of its own.
            foreach ($consents->reject(fn ($c) => $people->contains(fn ($person) => $belongs($c, $person))) as $consent) {
                $personNifs[] = [$consent->client_nif];
            }
            if ($holder) {
                $name = trim(preg_replace('/\s+/u', ' ', (string) $holder->name));
                $names = count(explode(' ', $name)) >= 2 ? [$name] : [];
                $identifiers = collect([$holder->nif, $holder->email, $holder->phone_number]);
                $personNifs = [$nifsOf($holder)];
            }
            $personNifs = array_map(fn ($nifs) => array_values(array_filter($nifs, fn ($nif) => trim((string) $nif) !== '' && $nif !== self::PURGED_PLACEHOLDER)), $personNifs);
            $identifiers = $identifiers->filter(fn ($value) => trim((string) $value) !== '' && $value !== self::PURGED_PLACEHOLDER)->map(fn ($value) => (string) $value)->values()->all();
            $linked = DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->pluck('mida_message_id');
            $byNumber = self::midaMessagesMatching($numbers);
            $scoped = DB::table('mida_messages')->whereIn('id', $linked->merge($byNumber)->unique())->pluck('conversation_id')
                ->merge(self::midaConversationsTitled($numbers))->unique()->values();
            $ids = $linked->merge($byNumber)->merge(self::midaMessagesMatching($names, $scoped))->unique()->values();
            // Tool receipts keep encrypted arguments, not searchable client text.
            // Their server-owned lead anchors must participate in physical purge.
            $leadIds = DB::table('leads')->where('proposal_id', $proposal->id)->pluck('id')->all();
            if ($leadIds !== []) {
                $receiptIds = DB::table('mida_messages')->where(function ($query) use ($leadIds) {
                    foreach ($leadIds as $leadId) {
                        $query->orWhereJsonContains('tool_calls->tool_lead_ids', (int) $leadId);
                    }
                })->pluck('id');
                $ids = $ids->merge($receiptIds)->unique()->values();
            }
            $memoryIds = self::midaMemoryIds($numbers, $names, $scoped);
            // A holder edit invalidates proven derivatives; it does not erase
            // the still-authorized process or establish provenance for old rows.
            if ($holder === null) {
                $ids = $ids->merge(self::midaOpaqueLegacyIdsForMemories($memoryIds))->unique()->values();
            }
            $messages = DB::table('mida_messages')->whereIn('id', $ids)->get(['id', 'role', 'content', 'conversation_id']);
            $derived = $messages->where('role', 'user')->map(fn ($message) => [$message->conversation_id, Str::limit(trim((string) $message->content), 48)]);
            $titles = DB::table('mida_conversations')->whereIn('id', $scoped)->get(['id', 'title'])
                ->filter(fn ($chat) => self::mentionsAny((string) $chat->title, array_merge($numbers, $names))
                    || $derived->contains(fn ($title) => $title[0] === $chat->id && $title[1] === $chat->title))->pluck('id');

            return ['message_ids' => $ids->map(fn ($id) => (int) $id)->all(), 'title_ids' => $titles->map(fn ($id) => (int) $id)->all(),
                'memory_ids' => $memoryIds->map(fn ($id) => (int) $id)->all(), 'lead_ids' => array_map('intval', $leadIds)]
                + app(\App\Services\Mida\MidaToolEvidence::class)->argumentPurgePlan($names, $identifiers, $numbers, $personNifs);
        });
    }

    /** Idempotent cleanup survives deletion/rollback of the source and MyISAM failures. */
    public static function applyMidaPurgePlan(int $proposalId, array $plan, bool $keepErasure = false, bool $eraseMemories = true): void
    {
        \App\Services\Mida\MidaPrivateQueries::run(function () use ($proposalId, $plan, $keepErasure, $eraseMemories): void {
            $store = app(\App\Services\Mida\MidaFragmentStore::class);
            $store->purge($proposalId, false, $keepErasure);
            $store->purgeLeadEvidence($plan['message_ids'], $plan['lead_ids'] ?? []);
            app(\App\Services\Mida\MidaToolEvidence::class)->purgeArguments($plan['argument_message_ids'] ?? [], $plan['argument_receipts'] ?? []);
            $memoryIds = $plan['memory_ids'];
            if ($eraseMemories && $memoryIds !== []) {
                $store->mutateMemories($memoryIds, fn () => DB::table('mida_memories')->whereIn('id', $memoryIds)->delete());
            }
            // Fragment metadata is still needed by independent surviving sources.
            DB::table('mida_messages')->whereIn('id', $plan['message_ids'])->where('content_format', 'legacy')->update(['content' => self::PURGED_PLACEHOLDER, 'tool_calls' => null]);
            DB::table('mida_conversations')->whereIn('id', $plan['title_ids'])->update(['title' => self::PURGED_PLACEHOLDER]);
            DB::table('mida_message_proposals')->where('proposal_id', $proposalId)->delete();
            // LF-1661: o plano duradouro é o caminho que a retirada e a
            // eliminação do processo percorrem de facto: os ficheiros anexados
            // às mensagens do plano e o CC ligado a um titular do processo.
            \App\Services\Mida\Attachments\MidaAttachmentStore::purgeForMessages($plan['message_ids']);
            \App\Services\Mida\Attachments\MidaAttachmentStore::purgeForProposal($proposalId);
        });
    }

    private static function purgeMidaContent(?Proposal $proposal, ?ProposalRgpdConsent $consent): void
    {
        if (! $proposal) {
            return;
        }

        [$numbers, $names] = self::midaSearchTerms($proposal, $consent);

        // 1. O que está ligado: os turnos em que uma ferramenta leu ou escreveu
        //    este processo (MidaChatService) — a única pista que não depende do
        //    texto.
        $linked = DB::table('mida_message_proposals')
            ->where('proposal_id', $proposal->id)
            ->pluck('mida_message_id');

        // Retain discovery links until legacy memory/title cleanup also succeeds.
        // A MyISAM partial failure must not lose the owners needed by a retry.

        // 2. O NÚMERO do processo é preciso e vale em qualquer conversa.
        $byNumber = self::midaMessagesMatching($numbers);

        // 3. O nome do titular NÃO vale em qualquer conversa: há homónimos, e
        //    apagar "a Maria Silva da academia entregou o contrato?" numa
        //    conversa que nunca falou deste processo é apagar trabalho de outra
        //    pessoa sobre OUTRA pessoa. O nome só conta dentro das conversas que
        //    já sabemos serem deste processo — as que têm ligação registada, ou
        //    onde o número aparece numa mensagem ou no título.
        $scopedConversations = MidaMessage::whereIn('id', $linked->merge($byNumber)->unique())
            ->pluck('conversation_id')
            ->merge(self::midaConversationsTitled($numbers))
            ->unique()
            ->values();

        $byName = self::midaMessagesMatching($names, $scopedConversations);

        // Legacy rows have no reliable process provenance.  Once a conversation
        // is proven to contain a withdrawn memory, redact only its opaque rows:
        // rows with an explicit memory_ids key (including []) remain governed by
        // their recorded dependency, and linked rows are handled separately.
        $memoryIds = self::midaMemoryIds($numbers, $names, $scopedConversations);
        $opaqueLegacy = self::midaOpaqueLegacyIdsForMemories($memoryIds);

        // Destroy ambiguous bytes before revoking/clearing their discovery
        // anchors. A partial failure can therefore retry without losing the
        // only evidence that made these rows unsafe to preserve.
        app(\App\Services\Mida\MidaFragmentStore::class)->purge($proposal->id, false, false,
            ['message_ids' => $opaqueLegacy->map(fn ($id) => (int) $id)->all(), 'memory_ids' => $memoryIds->map(fn ($id) => (int) $id)->all()]);

        self::deleteMidaMemories($numbers, $names, $scopedConversations);

        $ids = $linked->merge($byNumber)->merge($byName)->merge($opaqueLegacy)->unique()->values();

        // Read the persisted bytes directly.  MidaMessage::content is a
        // deliberate presentation accessor: an archived (Inactive) owner, a
        // revoked process, or an invalid memory fence is rendered as
        // "Removido".  Using that accessor here would make withdrawal think
        // the row was already clean while the original client text remained
        // in the database.  Purge is the source-of-truth operation and must
        // therefore inspect the raw column, independently of current
        // visibility.
        $messages = DB::table('mida_messages')
            ->whereIn('id', $ids)
            ->where('content', '!=', self::PURGED_PLACEHOLDER)
            ->get(['id', 'conversation_id', 'role', 'content']);

        $derivedTitles = $messages->where('role', 'user')
            ->map(fn ($m) => [$m->conversation_id, Str::limit(trim((string) $m->content), 48)])
            ->values();

        if ($messages->isNotEmpty()) {
            DB::table('mida_messages')->whereIn('id', $messages->pluck('id'))->update([
                'content' => self::PURGED_PLACEHOLDER,
                'tool_calls' => null,
            ]);
        }

        // O título só se apaga nas conversas deste processo: ou foi tirado de uma
        // pergunta que acabou de ser expurgada (é assim que o MidaChatService
        // batiza uma conversa nova), ou nomeia o processo/titular. O título de
        // uma conversa que nada teve a ver com isto fica.
        $conversations = MidaConversation::whereIn('id', $messages->pluck('conversation_id')->unique())
            ->get(['id', 'title']);

        foreach ($conversations as $conversation) {
            // Presentation may quarantine the title. Erasure must match the
            // actual stored bytes, including titles now hidden by the accessor.
            $storedTitle = $conversation->getRawOriginal('title');
            $fromQuestion = $derivedTitles->contains(fn ($t) => $t[0] === $conversation->id && $t[1] === $storedTitle);

            if ($fromQuestion || self::mentionsAny((string) $storedTitle, array_merge($numbers, $names))) {
                $conversation->update(['title' => self::PURGED_PLACEHOLDER]);
            }
        }

        DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->delete();

        // O que a heurística de texto levou fica registado: é a parte do expurgo
        // que decide por semelhança e não por chave, e sem isto ninguém saberia
        // dizer, depois, porque é que uma mensagem desapareceu.
        if ($byNumber->isNotEmpty() || $byName->isNotEmpty()) {
            Log::info('Expurgo RGPD: mensagens da Mida apanhadas pelo texto', [
                'proposal_id' => $proposal->id,
                'by_process_number' => $byNumber->count(),
                'by_holder_name' => $byName->count(),
                'linked' => $linked->count(),
            ]);
        }
    }

    /**
     * A memória da Mida (`mida_memories`, por utilizador) recusa identificadores
     * e contactos, mas não um nome solto: «a Joana Martins prefere manhãs»
     * sobrevivia à retirada. Apaga-se a memória que cita o NÚMERO do processo
     * (em qualquer utilizador — é preciso) ou o nome completo de um titular, este
     * só nas memórias de quem teve conversas deste processo — a mesma regra dos
     * homónimos das mensagens. É uma preferência de trabalho, não um registo:
     * apagar a linha não perde rasto nenhum.
     *
     * @param  array<int, string>  $numbers
     * @param  array<int, string>  $names
     * @param  \Illuminate\Support\Collection<int, int>  $scopedConversations
     */
    public static function deleteMidaMemories(array $numbers, array $names, $scopedConversations): void
    {
        $ids = self::midaMemoryIds($numbers, $names, $scopedConversations);
        if ($ids->isNotEmpty()) {
            app(\App\Services\Mida\MidaFragmentStore::class)->mutateMemories($ids->all(), fn () => DB::table('mida_memories')->whereIn('id', $ids)->delete());
        }
    }

    /**
     * Legacy messages predate provenance links.  They are only ambiguous when
     * they sit in a conversation that explicitly used a memory being erased;
     * redact those rows conservatively, while preserving rows with an explicit
     * memory_ids key (even an empty list) and rows linked to another process.
     */
    private static function midaOpaqueLegacyIdsForMemories($memoryIds)
    {
        if ($memoryIds->isEmpty()) {
            return collect();
        }

        $conversationIds = DB::table('mida_messages')
            ->where(function ($q) use ($memoryIds) {
                foreach ($memoryIds as $memoryId) {
                    $q->orWhereJsonContains('tool_calls->memory_ids', (int) $memoryId);
                }
            })
            ->pluck('conversation_id')
            ->unique();

        if ($conversationIds->isEmpty()) {
            return collect();
        }

        return DB::table('mida_messages')
            ->whereIn('conversation_id', $conversationIds)
            // Any process link is provenance, even when it belongs to a
            // different proposal. Never redact a row that can be attributed.
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('mida_message_proposals as provenance')
                    ->whereColumn('provenance.mida_message_id', 'mida_messages.id');
            })
            ->get(['id', 'tool_calls', 'content_format'])
            ->filter(function ($message) {
                $toolCalls = json_decode((string) $message->tool_calls, true);

                return ($message->content_format ?? 'legacy') === 'legacy'
                    && (! is_array($toolCalls) || ! array_key_exists('memory_ids', $toolCalls));
            })
            ->pluck('id');
    }

    /**
     * LF-100644 — o apagamento no Centro de Leads usa a mesma procura de
     * memórias: identificadores exatos (email/telefone) em qualquer conta, o
     * nome só nas contas das conversas que leram a lead.
     * Quem chama garante que os termos são só desta pessoa
     * (LeadController::midaMemoryTerms).
     *
     * Devolve [a apagar, a confirmar]: uma memória que a procura apanhou só
     * pelo nome sem provar que é desta pessoa fica, e vai para confirmação.
     *
     * @return array{0: \Illuminate\Support\Collection<int, int>, 1: \Illuminate\Support\Collection<int, int>}
     */
    public static function midaMemoryIdsMentioning(array $identifiers, array $names, $scopedConversations): array
    {
        $ids = self::midaMemoryIds($identifiers, $names, $scopedConversations);
        if ($names === [] || $ids->isEmpty()) {
            return [$ids, collect()];
        }

        $confirmed = DB::table('mida_memories')->whereIn('id', $ids)->get(['id', 'value'])
            ->filter(fn ($memory) => self::mentionsAny((string) $memory->value, $identifiers)
                || self::mentionsWholeName((string) $memory->value, $names))
            ->pluck('id')->values();

        return [$confirmed, $ids->diff($confirmed)->values()];
    }

    /**
     * «Ana Silva» não é «Ana Silva Costa», «Ana Silva-Costa», «Ana Silva e
     * Costa» nem «Maria Ana Silva». Sem separar nomes de frases, uma palavra com
     * maiúscula colada ao nome (ou ligada por de/da/do/dos/das/e, hífen ou
     * apóstrofo) conta como parte de um nome mais longo. «Cliente Ana Silva»
     * também cai aqui: uma memória que fica é reparável, uma apagada não.
     *
     * Essa regra só se lê com as maiúsculas de um nome: em «ana silva costa» ou
     * «ANA SILVA COSTA» não se distingue a continuação do nome de uma frase
     * («ana silva amanhã»). Sem «Ana Silva» escrito como nome, o texto não
     * prova a identidade e a memória fica.
     *
     * @param  array<int, string>  $names
     */
    private static function mentionsWholeName(string $text, array $names): bool
    {
        $text = Str::ascii($text);

        foreach ($names as $name) {
            $words = array_map(fn ($w) => preg_quote($w, '/'), preg_split('/\s+/u', Str::ascii($name), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if ($words === [] || ! preg_match_all('/(?<![\p{L}\p{N}])'.implode('\s+', $words).'(?![\p{L}\p{N}])/iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches[0] as [$match, $offset]) {
                if (! preg_match('/^(?:[A-Z][a-z]\S*|[A-Z]|d[aeo]s?|e)(?:\s+(?:[A-Z][a-z]\S*|[A-Z]|d[aeo]s?|e))*$/', $match)) {
                    continue;
                }
                $before = substr($text, 0, $offset);
                $after = substr($text, $offset + strlen($match));
                if (! preg_match('/^(?:\s+(?:(?:d[aeo]s?|e)\s+|d[\'`])?[A-Z]|\s*[-\'`]\s*\p{L})/u', $after)
                    && ! preg_match('/(?:(?:^|[^\p{L}])[A-Z]\p{L}*\s+(?:d[aeo]s?\s+)?|\p{L}\s*[-\'`]\s*)$/u', $before)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function midaMemoryIds(array $numbers, array $names, $scopedConversations): \Illuminate\Support\Collection
    {
        if (($numbers === [] && $names === []) || ! \Illuminate\Support\Facades\Schema::hasTable('mida_memories')) {
            return collect();
        }

        $owners = MidaConversation::whereIn('id', $scopedConversations)->pluck('user_id')->unique();

        return DB::table('mida_memories')
            ->where(function ($q) use ($numbers, $names) {
                foreach (array_merge($numbers, $names) as $term) {
                    $q->orWhere(function ($inner) use ($term) {
                        foreach (preg_split('/\s+/u', $term) as $word) {
                            $inner->where('value', 'like', '%'.self::escapeLike($word).'%');
                        }
                    });
                }
            })
            ->get(['id', 'user_id', 'value'])
            ->filter(fn ($m) => self::mentionsAny((string) $m->value, $numbers)
                || ($owners->contains($m->user_id) && self::mentionsAny((string) $m->value, $names)))
            ->pluck('id');

    }

    /**
     * Conversas cujo TÍTULO cita um dos termos (com as mesmas regras de acentos,
     * espaços e fronteira de palavra do conteúdo).
     *
     * @param  array<int, string>  $terms
     * @return \Illuminate\Support\Collection<int, int>
     */
    private static function midaConversationsTitled(array $terms)
    {
        if ($terms === []) {
            return collect();
        }

        return MidaConversation::where(function ($q) use ($terms) {
            foreach ($terms as $term) {
                $q->orWhere('title', 'like', '%'.self::escapeLike($term).'%');
            }
        })
            ->get(['id', 'title'])
            ->filter(fn ($c) => self::mentionsAny((string) $c->title, $terms))
            ->pluck('id');
    }

    /**
     * Mensagens cujo conteúdo menciona um dos termos, opcionalmente limitadas a
     * um conjunto de conversas.
     *
     * O SQL é só uma pré-filtragem — por PALAVRA, porque um `LIKE '%Joana
     * Martins%'` não apanha "Joana\nMartins" nem "Joana  Martins". A decisão é
     * em PHP, sobre texto sem acentos e com os espaços normalizados dos dois
     * lados: a collation `_ci` do MySQL ignora acentos e a expressão regular
     * não, e era por aí que "Joao Goncalves" escapava a "João Gonçalves".
     *
     * @param  array<int, string>  $terms
     * @param  \Illuminate\Support\Collection<int, int>|null  $conversationIds
     * @return \Illuminate\Support\Collection<int, int>
     */
    public static function midaMessagesMatching(array $terms, $conversationIds = null)
    {
        if ($terms === [] || ($conversationIds !== null && $conversationIds->isEmpty())) {
            return collect();
        }

        // Query the persisted content directly.  MidaMessage::content is a
        // visibility accessor and returns the placeholder for Inactive or
        // deleted owners, which would make this RGPD search miss their raw
        // client data.
        return DB::table('mida_messages')
            ->when($conversationIds !== null, fn ($q) => $q->whereIn('conversation_id', $conversationIds))
            ->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->orWhere(function ($inner) use ($term) {
                        foreach (preg_split('/\s+/u', $term) as $word) {
                            $inner->where('content', 'like', '%'.self::escapeLike($word).'%');
                        }
                    });
                }
            })
            ->get(['id', 'content'])
            ->filter(fn ($m) => self::mentionsAny((string) $m->content, $terms))
            ->pluck('id');
    }

    /**
     * Os termos de pesquisa, separados por precisão: o NÚMERO do processo
     * (quando não é só dígitos — "9001" tanto é o processo como 9001 €) e os
     * nomes COMPLETOS dos titulares, das folhas de consentimento e dos titulares
     * da conta. Um primeiro nome sozinho nunca entra: apanharia outras pessoas.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function midaSearchTerms(Proposal $proposal, ?ProposalRgpdConsent $consent): array
    {
        $proposal->loadProposalDetails();

        $numbers = collect([$proposal->number])
            ->map(fn ($n) => trim((string) $n))
            ->filter(fn ($n) => mb_strlen($n) >= 6 && preg_match('/\D/', $n))
            ->values()
            ->all();

        $names = collect([$consent?->client_name])
            ->merge($proposal->proposalRgpdConsents()->pluck('client_name'))
            ->merge(collect($proposal->proposalDetails?->accountHolders ?? [])->pluck('name'))
            ->map(fn ($n) => trim(preg_replace('/\s+/u', ' ', (string) $n)))
            ->filter(fn ($n) => $n !== self::PURGED_PLACEHOLDER && count(explode(' ', $n)) >= 2)
            ->unique(fn ($n) => self::fold($n))
            ->values()
            ->all();

        return [$numbers, $names];
    }

    /**
     * O texto menciona um dos termos, com fronteira de palavra (para
     * `LFS.09.901` não apanhar `LFS.09.9010`), sem acentos e com os espaços
     * normalizados dos dois lados.
     *
     * @param  array<int, string>  $needles
     */
    public static function mentionsAny(string $text, array $needles): bool
    {
        $haystack = self::fold($text);

        foreach ($needles as $needle) {
            // As palavras do nome são ligadas por \s+: "Joana\nMartins" e
            // "Joana  Martins" são o mesmo nome.
            $words = array_map(
                fn ($w) => preg_quote($w, '/'),
                preg_split('/\s+/u', self::fold($needle), -1, PREG_SPLIT_NO_EMPTY) ?: []
            );

            if ($words === []) {
                continue;
            }

            $pattern = '/(?<![\p{L}\p{N}])'.implode('\s+', $words).'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $haystack)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Minúsculas, sem acentos e com os espaços normalizados — a forma em que os
     * dois lados da comparação são postos antes de se olhar para eles. A
     * collation `_ci` da base de dados já ignora maiúsculas e acentos; isto põe
     * o PHP de acordo com ela, senão o filtro descartava linhas que o SQL tinha
     * apanhado bem.
     */
    private static function fold(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower(Str::ascii($value))));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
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
        if (! $proposal) {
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
        // `failed` marks an attempt that never left (LF-1118) — a fact about
        // the process's own plumbing, not about the person. Its sibling
        // `failure_reason` can quote the raw SMTP dialogue, so it is dropped.
        $keepContextKeys = self::EMAIL_LOG_KEEP_CONTEXT_KEYS;

        $proposal->loadProposalDetails();
        $holderEmails = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->pluck('email')
            ->filter()
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->all();

        self::purgeEmailLogRows($proposal, $holderEmails, $keepContextKeys);
    }

    /**
     * Strip one sweep of email-log rows. Split out of anonymiseEmailLogs()
     * because the same rule has to be applied a second time, after the
     * post-transaction notifiers have written their own rows.
     *
     * @param  array<int, string>  $clientEmails  lowercased, trimmed
     * @param  array<int, string>  $keepContextKeys
     * @param  array<int, string>  $clientTypeKeys  More email types always addressed to the client (insurance).
     */
    public static function purgeEmailLogRows(Proposal $proposal, array $clientEmails, array $keepContextKeys, array $clientTypeKeys = []): void
    {
        DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->orderBy('id')
            ->each(function ($row) use ($keepContextKeys, $clientEmails, $clientTypeKeys) {
                $context = [];
                if ($row->context) {
                    $decoded = json_decode((string) $row->context, true);
                    if (is_array($decoded)) {
                        $context = array_intersect_key($decoded, array_flip($keepContextKeys));
                    }
                }

                $update = [
                    'subject' => self::PURGED_PLACEHOLDER,
                    'context' => $context ? json_encode($context) : null,
                    'updated_at' => now(),
                ];

                // A row whose recipient IS the client loses the recipient as
                // well; a row addressed to a bank keeps it.
                // LF-100487: every row of the LF-1459 client email goes too,
                // whatever the recipient kind — the consultant's cc copy ties
                // the client's process to a named address just the same.
                if (in_array($row->email_type_key, [\App\Services\ProcessClientEmailService::TYPE_KEY, \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE, 'rgpd_consent_rejected', 'funding_cancelled_client', ...$clientTypeKeys], true)
                    || in_array(mb_strtolower(trim((string) $row->recipient_email)), $clientEmails, true)) {
                    $update['recipient_email'] = self::PURGED_PLACEHOLDER;
                    $update['recipient_name'] = self::PURGED_PLACEHOLDER;
                }

                DB::table('proposal_email_logs')->where('id', $row->id)->update($update);
            });
    }

    /**
     * Second pass over the email history, for the rows the withdrawal's own
     * notifications create after the transaction has closed.
     *
     * Uses the addresses captured in $context before anonymisation: by now the
     * account holders read `removido@removido.local`, so the first pass's rule
     * — "does this recipient match a holder?" — can no longer recognise them.
     */
    private static function purgeLateNotificationLogs(?Proposal $proposal, array $context): void
    {
        if (! $proposal) {
            return;
        }

        $clientEmails = collect([$context['client_email'] ?? null])
            ->merge(collect($context['co_holders'] ?? [])->pluck('email'))
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter()
            ->unique()
            ->all();

        if ($clientEmails === []) {
            return;
        }

        // Same keep-list as the first pass: these rows are about the process,
        // never about the person.
        self::purgeEmailLogRows($proposal, $clientEmails, self::EMAIL_LOG_KEEP_CONTEXT_KEYS);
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
     *
     * @param  array<int, string>|null  $phones  The people's numbers for the
     *     unmatched sweep; null = this credit process's account holders.
     * @param  bool  $withFiles  false: the caller deletes the media files itself, after its transaction.
     */
    public static function anonymiseWhatsAppMessages(?Proposal $proposal, ?array $phones = null, bool $withFiles = true): void
    {
        if (! $proposal) {
            return;
        }

        DB::table('whatsapp_messages')
            ->where('proposal_id', $proposal->id)
            ->update([
                'phone' => self::PURGED_PLACEHOLDER,
                'body' => self::PURGED_PLACEHOLDER,
                // LF-1465 — a transcrição de uma nota de voz é texto do cliente.
                'transcription_status' => null,
                'transcription_attempt' => null,
                'transcription_started_at' => null,
                'transcription_error' => null,
                'transcription' => null,
                'transcribed_at' => null,
                'updated_at' => now(),
            ]);

        // Os ficheiros da conversa (LF-100371): as fotografias, os PDFs e as
        // mensagens de voz que o cliente mandou, e o que a gestora lhe enviou.
        // A pasta inteira do processo sai do disco — também um ficheiro que uma
        // descarga tenha escrito sem chegar a gravar a linha. Das colunas sai o
        // que identifica o ficheiro ou o volta a ir buscar: o caminho, o nome
        // que o cliente lhe deu, o sha256 (a impressão digital de um documento
        // pessoal) e o id na Meta, com o qual o nosso token o voltaria a
        // descarregar durante 30 dias. Fica o facto: que tipo de ficheiro, de
        // que tamanho, quando. A cópia guardada como documento do processo é
        // uma linha de `documents` e sai com purgeDocuments().
        // The insurance erasure deletes the files after its transaction ($withFiles = false).
        if ($withFiles) {
            WhatsAppMediaService::purgeFilesFor((int) $proposal->id);
        }
        DB::table('whatsapp_messages')
            ->where('proposal_id', $proposal->id)
            ->whereNotNull('media_type')
            ->update(WhatsAppMediaService::PURGED_COLUMNS);

        // `error` guarda até 2000 caracteres da resposta da Meta, ou a mensagem
        // de uma exceção: texto que não controlamos e que pode citar o número ou
        // os parâmetros do template (nome do cliente). Fica só o código do erro
        // — o facto de o envio ter falhado e porquê — e nada do texto.
        DB::table('whatsapp_messages')
            ->where('proposal_id', $proposal->id)
            ->whereNotNull('error')
            ->get(['id', 'error'])
            ->each(function ($row) {
                DB::table('whatsapp_messages')->where('id', $row->id)->update([
                    'error' => self::whatsAppErrorCode((string) $row->error),
                ]);
            });

        // Held messages from any of this proposal's holders' numbers. Compared
        // in normalised E.164, which is the form the webhook writes.
        if ($phones === null) {
            $proposal->loadProposalDetails();
            $phones = collect($proposal->proposalDetails?->accountHolders ?? [])->pluck('phone_number')->all();
        }
        $holderPhones = collect($phones)
            ->map(fn ($p) => \App\Support\PhoneNumber::toE164($p))
            ->filter()
            ->unique()
            ->all();

        if ($holderPhones) {
            DB::table('whatsapp_unmatched_messages')
                ->whereIn('phone', $holderPhones)
                ->update([
                    'phone' => self::PURGED_PLACEHOLDER,
                    'body' => self::PURGED_PLACEHOLDER,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * O código de um erro da Meta («Meta #131030»), lido do JSON da resposta ou
     * do «(#131030)» de uma mensagem; sem código, o marcador de expurgo.
     */
    private static function whatsAppErrorCode(string $error): string
    {
        $code = data_get(json_decode($error, true), 'error.code');
        if (is_int($code) || (is_string($code) && ctype_digit($code))) {
            return 'Meta #'.$code;
        }
        if (preg_match('/\(#(\d+)\)/', $error, $m)) {
            return 'Meta #'.$m[1];
        }

        return self::PURGED_PLACEHOLDER;
    }

    private static function anonymiseProcessNotes(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        // DB::table() bypasses Eloquent, so updated_at has to be set by hand —
        // without it a purged note is timestamp-identical to one never touched,
        // and a right-to-erasure action cannot be evidenced from the row.
        // anonymiseEmailLogs() above already does this.
        DB::table('process_notes')
            ->where('proposal_id', $proposal->id)
            ->update([
                'note' => self::PURGED_PLACEHOLDER,
                'updated_at' => now(),
            ]);
    }

    /**
     * Rejection/approval descriptions can contain client-supplied free text
     * (e.g. "Documentação rejeitada. Nota: ..."). Rather than scan for PII we
     * blank the description out — the row stays so the timeline integrity is
     * preserved.
     */
    private static function anonymiseStatusHistories(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        // As in anonymiseProcessNotes(): DB::table() does not stamp updated_at,
        // so the purge would otherwise leave no trace of when it happened.
        DB::table('proposal_status_histories')
            ->where('proposal_id', $proposal->id)
            ->update([
                'description' => self::PURGED_DESCRIPTION_NOTE,
                'updated_at' => now(),
            ]);
    }

    /**
     * LF-1560 — a auditoria do robô dos portais: só ids de documentos, estados
     * e hashes dos PDFs (os ficheiros são `documents`, que o purgeDocuments
     * trata). Sai com o processo: o hash identifica um documento do titular.
     */
    private static function deletePortalRobotRuns(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        DB::table('portal_robot_runs')->where('proposal_id', $proposal->id)->delete();
        // fatia 2: as sessões de login transmitido (ids, portal, estados)
        DB::table('portal_robot_sessions')->where('proposal_id', $proposal->id)->delete();
    }

    /**
     * LF-101089 — as chamadas da Mida ao telefone sobre este processo: a conversa
     * da chamada (cifrada), o titular verificado e o hash do número. Saem com o
     * processo; as de números desconhecidos saem pelo mida-phone:prune (90 d).
     */
    private static function deleteMidaPhoneCalls(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        DB::table('mida_phone_calls')->where('proposal_id', $proposal->id)->delete();
    }

    private static function deleteSimulationMaps(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        DB::table('funding_simulation_maps')
            ->where('proposal_id', $proposal->id)
            ->delete();
    }

    /**
/**
     * `support_tickets` + `support_ticket_comments` (LF-100391).
     *
     * A ticket que o autor ligou a este processo (pelo número) fala, quase
     * sempre, do cliente: o título, a descrição, as respostas e o anexo saem.
     * Fica o facto — que houve um ticket, de que categoria, em que estado, sobre
     * que processo — como fica o número do processo. A página onde foi aberto
     * sai também: o URL pode trazer uma pesquisa pelo nome do cliente.
     *
     * Só os tickets LIGADOS ao processo: um ticket que cite o cliente sem o
     * número não é encontrável, e é por isso que o formulário pede para não
     * escrever dados de clientes. O card no ProjectsTasks nunca levou a
     * descrição nem a conversa (ProjectsTasksTicketSync).
     */
    private static function anonymiseSupportTickets(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        $tickets = SupportTicket::where('proposal_id', $proposal->id)->get(['id', 'attachment_path']);
        if ($tickets->isEmpty()) {
            return;
        }

        // Os bytes primeiro, como em purgeFines(): o disco não volta com um rollback.
        foreach ($tickets as $ticket) {
            DocumentStorageService::deleteFile($ticket->attachment_path);
        }

        $ids = $tickets->pluck('id');

        SupportTicket::whereIn('id', $ids)->update([
            'mida_suggestion' => null,
            // LF-100391 Slice 2: a marker with no data, not NULL. NULL on a deferred ticket reads as
            // «Mida never got to it», and the card fail-safe and the stale recovery would then hand
            // the anonymised ticket to support (alert, card). «purged» leaves every Mida, escalation
            // and card path; a ticket already escalated keeps its card through escalated_at.
            'mida_automation' => json_encode(['state' => 'purged']),
            'title' => self::PURGED_PLACEHOLDER,
            'description' => self::PURGED_DESCRIPTION_NOTE,
            'page_url' => null,
            'attachment_path' => null,
            'attachment_name' => null,
            'attachment_size' => null,
        ]);

        SupportTicketComment::whereIn('support_ticket_id', $ids)
            ->whereNotNull('body')
            ->update(['body' => self::PURGED_PLACEHOLDER, 'mida_provenance' => null]);
    }

    /**
     * Os emails do processo lidos nas caixas das gestoras e enviados por elas
     * (LF-100372), os anexos e os resumos por IA (LF-100393).
     *
     * Mesma convenção do anonymiseEmailLogs e do WhatsApp: a linha do email
     * fica — que houve um email, em que sentido, quando, de que banco —, o
     * conteúdo não: assunto, texto, destinatários, ids de mensagem e o
     * remetente de um email recebido (salvo quando é um banco, contacto
     * profissional; o de um enviado é a própria gestora). Os anexos
     * saem do disco (a pasta inteira do processo) e as linhas ficam só com o
     * tipo e o tamanho. Os resumos por IA são texto sobre o cliente e são
     * apagados. A deduplicação usa o hash do Message-ID, que fica: um email
     * já expurgado que volte a ser lido não volta a entrar (e o poller também
     * recusa processos em «Recusado RGPD»).
     */
    private static function purgeProcessEmails(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }

        DB::table('process_emails')
            ->where('proposal_id', $proposal->id)
            ->update([
                'subject' => self::PURGED_PLACEHOLDER,
                'body_text' => null,
                'from_name' => null,
                'to' => null,
                'cc' => null,
                'message_id' => null,
                'in_reply_to' => null,
                'references' => null,
                'purged_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('process_emails')
            ->where('proposal_id', $proposal->id)
            ->where('direction', 'in')
            ->whereNull('bank_name')
            ->update(['from_email' => self::PURGED_PLACEHOLDER]);

        \App\Services\ProcessEmail\AttachmentStore::purgeFilesFor((int) $proposal->id);

        DB::table('process_email_attachments')
            ->where('proposal_id', $proposal->id)
            ->update([
                'original_name' => null,
                'path' => null,
                'sha256' => null,
                'status' => \App\Models\ProcessEmailAttachment::STATUS_PURGED,
                'updated_at' => now(),
            ]);

        DB::table('process_email_summaries')->where('proposal_id', $proposal->id)->delete();

        // LF-100456 — a triagem dos emails perdidos não sugere mais este
        // processo: a ligação «este email parece do titular X» sai, e o email
        // fica marcado como já triado (none), para nunca voltar ao modelo.
        ProcessEmailSuggestion::forgetProposal((int) $proposal->id);
    }

    /**
     * In-app inbox cleanup: any notification row pointing at this proposal is
     * deleted so the client's name disappears from existing staff inboxes.
     */
    public static function deleteStaffNotifications(?Proposal $proposal): void
    {
        if (! $proposal) {
            return;
        }
        // Notifications store data as JSON. Match either the related_model id
        // or the data->proposal_id payload ÔÇö both forms exist in the codebase.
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
        if (! $proposal) {
            return;
        }
        $statusId = ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id');

        $proposal->stage = 'Recusado RGPD';
        if ($statusId) {
            $proposal->proposal_status_id = $statusId;
        }
        $proposal->save();

        ProposalStatusHistory::create([
            'proposal_id' => $proposal->id,
            'proposal_status_id' => $statusId,
            'user_id' => $consent->consultant_id,
            'description' => 'Cliente retirou consentimento RGPD. Tratamento bloqueado; eliminação dos dados em processamento conforme RGPD Art. 17.',
        ]);
    }

    private static function notifyClient(ProposalRgpdConsent $consent, ?Proposal $proposal, array $context): void
    {
        $clientEmail = $context['client_email'] ?? null;
        if (! $clientEmail || ! filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            EmailNotificationService::send(
                'rgpd_consent_rejected',
                [
                    'client_name' => $context['client_name'] ?? null,
                    'proposal_id' => $consent->proposal_id,
                    'proposal_number' => $proposal?->number,
                    'reason' => 'client_withdrew_post_acceptance',
                    'had_bank_simulations' => (bool) ($context['had_bank_simulations'] ?? false),
                    'banks_notified' => (bool) ($context['banks_notified'] ?? false),
                ],
                $proposal,
                $clientEmail
            );
        } catch (Throwable $e) {
            Log::warning('Failed to send rgpd_consent_rejected after withdrawal', [
                'consent_id' => $consent->id,
                'error_class' => $e::class,
            ]);
        }
    }

    private static function notifyStaff(ProposalRgpdConsent $consent, ?Proposal $proposal, array $context): void
    {
        try {
            EmailNotificationService::send(
                'rgpd_consent_expired',
                [
                    // LF-100375: depois da purga, o aviso à equipa traz só o número
                    // do processo e ids — nunca o nome nem o email do titular
                    // (a linha em `notifications` e o log de emails sobrevivem).
                    'proposal_id' => $consent->proposal_id,
                    'proposal_number' => $proposal?->number,
                    'sent_at' => $context['sent_at'] ?? null,
                    'rejected_at' => optional($consent->fresh()->rejected_at)->format('Y-m-d H:i'),
                    'reason' => 'client_withdrew_post_acceptance',
                    'had_bank_simulations' => (bool) ($context['had_bank_simulations'] ?? false),
                    'banks_notified' => (bool) ($context['banks_notified'] ?? false),
                ],
                $proposal
            );
        } catch (Throwable $e) {
            Log::warning('Failed to notify staff after RGPD withdrawal', [
                'consent_id' => $consent->id,
                'error_class' => $e::class,
            ]);
        }
    }

    /**
     * LF-252 — withdrawal on a FUNDED process. Legal retention (AML 7 years,
     * fiscal 10 years) keeps the data, so nothing is erased and the stage does
     * not move. What rested on the titular's consent alone stops here and now
     * (RGPD art. 7.º, n.º 3 — from the withdrawal on, never retroactively):
     *
     *  - marketing: his marketing opt-ins are withdrawn (not deleted: the
     *    declines and withdrawals are the suppression list);
     *  - WhatsApp: his opt-in is switched off, and staff cannot switch it back
     *    on (AccountHolder::recordWhatsAppOptIn);
     *  - Mida: the process leaves the Mida (MidaFragmentStore::withdrawnProcessIds
     *    reads the record written here).
     *
     * The record in `rgpd_withdrawal_requests` is the proof of the request and
     * what keeps it in force; one row per consent makes it idempotent — a
     * second click neither writes a second request nor warns the team again.
     */
    public static function withdrawPartially(ProposalRgpdConsent $consent, Proposal $proposal, ?string $expectedToken = null): string
    {
        $created = DB::transaction(function () use ($consent, $proposal, $expectedToken): bool {
            Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            $consent->refresh();
            self::assertCurrentPublicToken($consent, $expectedToken);

            $inserted = DB::table('rgpd_withdrawal_requests')->insertOrIgnore([
                'kind' => self::PARTIAL_KIND_CREDIT,
                'consent_id' => $consent->id,
                'proposal_id' => $proposal->id,
                'real_estate_process_id' => null,
                'stopped' => json_encode(self::PARTIAL_STOPPED, JSON_THROW_ON_ERROR),
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]) > 0;
            if (! $inserted) {
                return false;
            }

            $holder = $consent->account_holder_id ? AccountHolder::find($consent->account_holder_id) : null;
            collect([$consent->client_email, $holder?->email])
                ->map(fn ($e) => mb_strtolower(trim((string) $e)))
                ->filter()->unique()
                ->each(fn ($e) => MarketingConsent::withdrawAll($e));

            if ($holder && $holder->whatsapp_opt_in) {
                // Clears the evidence too: a date left on a withdrawn opt-in
                // reads as a permission that still stands.
                $holder->recordWhatsAppOptIn(false, AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, '');
                $holder->save();
            }

            ProposalStatusHistory::create([
                'proposal_id' => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id' => $consent->consultant_id,
                'description' => 'Um titular retirou o consentimento RGPD na página pública. O crédito está escriturado: '
                    .'os dados mantêm-se por obrigação legal (anti-branqueamento 7 anos, fiscal 10 anos), '
                    .'mas o marketing, o WhatsApp e a Mida pararam para este processo.',
            ]);

            return true;
        }, 3);

        if ($created) {
            try {
                EmailNotificationService::send('rgpd_consent_expired', [
                    // Same rule as the full withdrawal (LF-100375): ids only.
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'rejected_at' => now()->format('Y-m-d H:i'),
                    'reason' => 'client_withdrew_partial',
                ], $proposal);
            } catch (Throwable $e) {
                Log::warning('Failed to notify staff after partial RGPD withdrawal', [
                    'consent_id' => $consent->id,
                    'error_class' => $e::class,
                ]);
            }
        }

        return self::RESULT_PARTIAL;
    }

    /** Public bearer callers retain their original token; trusted ID callers keep their existing contract. */
    private static function assertCurrentPublicToken(ProposalRgpdConsent $consent, ?string $expectedToken): void
    {
        if ($expectedToken !== null && ! hash_equals((string) $consent->token, $expectedToken)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(ProposalRgpdConsent::class);
        }
    }

    /** When this consent's partial withdrawal was recorded, or null. */
    public static function partialWithdrawnAt(ProposalRgpdConsent $consent): ?\Illuminate\Support\Carbon
    {
        $at = DB::table('rgpd_withdrawal_requests')
            ->where('kind', self::PARTIAL_KIND_CREDIT)
            ->where('consent_id', $consent->id)
            ->value('requested_at');

        return $at ? \Illuminate\Support\Carbon::parse($at) : null;
    }

    /**
     * Processes a titular partially withdrew from (LF-252). The Mida treats
     * them as withdrawn.
     *
     * @param  int[]  $ids  restrict to these ids; empty = all
     * @return int[]
     */
    public static function partiallyWithdrawnProposalIds(array $ids = []): array
    {
        $query = DB::table('rgpd_withdrawal_requests')
            ->where('kind', self::PARTIAL_KIND_CREDIT)
            ->whereNotNull('proposal_id');
        if ($ids !== []) {
            $query->whereIn('proposal_id', array_map('intval', $ids));
        }

        return $query->distinct()->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
    }

    /** True when this account holder partially withdrew his consent (LF-252). */
    public static function holderPartiallyWithdrew(int $accountHolderId): bool
    {
        return DB::table('rgpd_withdrawal_requests as r')
            ->join('proposal_rgpd_consents as c', 'c.id', '=', 'r.consent_id')
            ->where('r.kind', self::PARTIAL_KIND_CREDIT)
            ->where('c.account_holder_id', $accountHolderId)
            ->exists();
    }

    /**
     * The banks that received this process's dossier (LF-252): the addresses
     * the documents_sent_to_bank rows were sent to. Read before the purge; the
     * bank's address is not the titular's and survives it anyway.
     *
     * @return array<int, array{email: string, bank_name: ?string}>
     */
    public static function bankRecipients(Proposal $proposal): array
    {
        return DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->get(['recipient_email', 'recipient_name', 'context'])
            ->reject(fn ($row) => (bool) ((json_decode((string) $row->context, true) ?: [])['failed'] ?? false))
            ->map(fn ($row) => [
                'email' => mb_strtolower(trim((string) $row->recipient_email)),
                'bank_name' => $row->recipient_name,
            ])
            ->filter(fn ($row) => filter_var($row['email'], FILTER_VALIDATE_EMAIL) !== false)
            ->unique('email')
            ->values()
            ->all();
    }

    /**
     * LF-252 — RGPD art. 17.º, n.º 2, and art. 19.º: tell each bank that got
     * the dossier to stop processing and erase. Only called with the
     * rgpd_withdrawal_bank_notice type switched on (off by default — the
     * caller's `banks_notified`, which also decides the client's wording); each
     * send lands in the process's email history, without the titular's name.
     */
    private static function notifyBanks(Proposal $proposal, array $context): void
    {
        foreach ($context['bank_recipients'] ?? [] as $bank) {
            $data = [
                'client_name' => $context['client_name'] ?? null,
                'client_nif' => $context['client_nif'] ?? null,
                'proposal_id' => $proposal->id,
                'proposal_number' => $proposal->number,
                'bank_name' => $bank['bank_name'] ?? null,
                // LF-1755: L&F's own number at this bank, quoted in the notice.
                'bank_internal_number' => \App\Support\BankInternalNumber::for(null, $bank['bank_name'] ?? null, $proposal->id),
                'withdrawn_at' => now()->format('d-m-Y'),
            ];
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $bank['email'])
                    ->notify(new \App\Notifications\RgpdWithdrawalBankNoticeNotification($data, $proposal));
                \App\Http\Controllers\ProcessManagementController::logBankEmail($proposal, [
                    'recipient_email' => $bank['email'],
                    'recipient_name' => $bank['bank_name'] ?? null,
                    'subject' => self::PURGED_PLACEHOLDER,
                    'context' => ['bank_name' => $bank['bank_name'] ?? null],
                ], null, self::BANK_NOTICE_KEY);
                foreach (EmailNotificationService::copyRecipients(self::BANK_NOTICE_KEY, $proposal, [$bank['email']]) as $copy) {
                    \Illuminate\Support\Facades\Notification::route('mail', $copy['email'])
                        ->notify(new \App\Notifications\RgpdWithdrawalBankNoticeNotification($data, $proposal));
                }
            } catch (Throwable $e) {
                Log::warning('Failed to send the RGPD withdrawal notice to a bank', [
                    'proposal_id' => $proposal->id,
                    'error_class' => $e::class,
                ]);
            }
        }
    }
}
