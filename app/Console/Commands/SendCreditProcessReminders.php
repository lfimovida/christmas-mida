<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Services\EmailNotificationService;
use App\Services\WhatsAppService;
use App\Support\FinancingType;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily reminder emails for the two client-side deadlines of a credit process:
 *
 *  - RGPD consent: the client has 7 days to sign. Reminders on days 2, 4 and 6
 *    plus a final alert on day 7 (last day). Expiry itself stays in
 *    rgpd:check-expired, which fires from day 8 on.
 *  - Document upload: the client has 30 days after "Documentos requisitados".
 *    Reminders on days 5, 10, 15, 20 and 25, then daily on the last 5 days
 *    (26–30, day 30 being the final alert). Expiry itself stays in
 *    docs:check-expired, which cancels the process from day 31 on.
 *
 * Day counting is calendar-based in the CLIENT's timezone (Europe/Lisbon — see
 * Proposal::docsWindowDay), matching the daily cron. Idempotency: each send is
 * recorded in proposal_email_logs with a dedupe_key; a reminder whose key
 * already exists is skipped, so re-runs on the same day (or the dev
 * day-simulator) never double-send.
 */
class SendCreditProcessReminders extends Command
{
    protected $signature = 'reminders:credit-process {--proposal= : Limit to a single proposal id}';

    protected $description = 'Send RGPD-consent and document-upload reminder emails for pending credit processes.';

    public const RGPD_WINDOW_DAYS = 7;
    public const RGPD_REMINDER_DAYS = [2, 4, 6, 7];

    public const DOCS_WINDOW_DAYS = Proposal::DOCS_WINDOW_DAYS;
    public const DOCS_REMINDER_DAYS = [5, 10, 15, 20, 25, 26, 27, 28, 29, 30];

    /** Stages where the client can still upload into the docs link. */
    private const DOCS_PENDING_STAGES = Proposal::DOCS_WINDOW_STAGES;

    /** Stages where the process is closed — never remind. */
    private const TERMINAL_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'];

    public function handle(): int
    {
        $proposalId = $this->option('proposal') ? (int) $this->option('proposal') : null;

        $rgpdSent = $this->sendRgpdReminders($proposalId);
        $docsSent = $this->sendDocsReminders($proposalId);
        $propertySent = $this->sendPropertyDocsReminders($proposalId);

        $this->info("Sent {$rgpdSent} RGPD reminder(s), {$docsSent} documents reminder(s) and {$propertySent} property documents reminder(s).");

        return self::SUCCESS;
    }

    private function sendRgpdReminders(?int $proposalId): int
    {
        $consents = ProposalRgpdConsent::query()
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNull('superseded_at')
            ->whereNotNull('sent_at')
            // Same stage guard as rgpd:check-expired: once the process moved
            // past the RGPD phase, stop nagging the client about a consent
            // deadline that no longer threatens the process.
            ->whereHas('proposal', fn ($q) => $q->whereIn('stage', Proposal::RGPD_PENDING_STAGES))
            ->when($proposalId, fn ($q) => $q->where('proposal_id', $proposalId))
            ->with(['proposal.creator', 'accountHolder'])
            ->get();

        $sent = 0;
        foreach ($consents as $consent) {
            try {
                // LF-100359: both ends of the count are calendar days in the
                // client's timezone, never the app's (tests and some hosts run
                // in UTC, where 00:00-01:00 Lisbon time counts a day too many).
                $tz  = Proposal::DOCS_WINDOW_TIMEZONE;
                $day = (int) $consent->sent_at->copy()->setTimezone($tz)->startOfDay()
                    ->diffInDays(Carbon::now($tz)->startOfDay());
                if (!in_array($day, self::RGPD_REMINDER_DAYS, true)) {
                    continue;
                }

                if (!filter_var($consent->client_email, FILTER_VALIDATE_EMAIL)) {
                    // LF-1133: the 7-day clock keeps running against a client
                    // nobody can reach — the process has to show it. One
                    // pending row per address (attempts++), not one per day.
                    if ($consent->proposal) {
                        ProposalEmailLog::recordClientFailure(
                            $consent->proposal,
                            'rgpd_consent_reminder',
                            $consent->client_email,
                            $consent->client_name,
                            \App\Models\ProposalEmailLog::invalidAddressReason($consent->client_email)
                        );
                    }
                    continue;
                }

                $dedupeKey = "rgpd_reminder:consent:{$consent->id}:day:{$day}";
                if (ProposalEmailLog::where('dedupe_key', $dedupeKey)->exists()) {
                    continue;
                }

                $proposal = $consent->proposal;
                $proposal->loadProposalDetails();
                $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);

                // A titular added mid-process is exempt from the 7-day
                // auto-refusal (see rgpd:check-expired), so his reminder must
                // not threaten a deadline that will never fire — the template
                // drops the "será descontinuado" copy when this is false.
                $expires = !$consent->isLateAddition();

                $ok = EmailNotificationService::send(
                    'rgpd_consent_reminder',
                    [
                        'client_name'       => $consent->client_name,
                        'financing_type'    => $proposal->proposalDetails?->financing_type,
                        'signing_url'       => $signingUrl,
                        'rgpd_withdraw_url' => $signingUrl,
                        'proposal_id'       => $proposal->id,
                        'reminder_day'      => $day,
                        'reminder_window'   => 'rgpd',
                        'days_left'         => max(0, self::RGPD_WINDOW_DAYS - $day),
                        'expires'           => $expires,
                        'is_final_day'      => $expires && $day >= self::RGPD_WINDOW_DAYS,
                        'deadline_date'     => $consent->sent_at->copy()->addDays(self::RGPD_WINDOW_DAYS)->format('d-m-Y'),
                        'consent_id'        => $consent->id,
                        '_dedupe_key'       => $dedupeKey,
                        // Âmbito do consentimento (LF-225): o lembrete mostra o
                        // mesmo que o pedido, senão a segunda vez que pedimos a
                        // assinatura diz menos do que a primeira.
                        'client_email'      => $consent->client_email,
                        'client_nif'        => $consent->client_nif,
                        'client_phone'      => $consent->client_phone,
                        'scope_documents'   => \App\Support\ConsentDocumentScope::forProposal($proposal),
                        'company'           => \App\Models\ProposalRgpdConsent::companyFor($proposal, $consent),
                    ],
                    $proposal,
                    $consent->client_email
                );

                // Same nudge on WhatsApp (LF-152). Outside the $ok guard on
                // purpose: the two channels are independent, and a holder whose
                // email bounces is exactly the one for whom WhatsApp is worth
                // having — the same reasoning dispatchForHolder already applies
                // to the original request.
                //
                // No deadline in the message: a template has a FIXED number of
                // variables and cannot drop one, but `expires` is false for a
                // titular added mid-process, who has no deadline to be told about.
                $financingLabel = FinancingType::labelOrGeneric($proposal->proposalDetails?->financing_type);
                WhatsAppService::sendToHolder(
                    $consent->accountHolder,
                    $proposal,
                    'rgpd_consent_reminder',
                    [$consent->client_name, WhatsAppService::processLabel($financingLabel, $proposal), $signingUrl],
                    "Olá {$consent->client_name}, falta assinar o seu consentimento RGPD no processo de "
                        . WhatsAppService::processLabel($financingLabel, $proposal)
                        . " no Grupo L&F. Assine aqui: {$signingUrl} Obrigado.",
                );

                if ($ok) {
                    $sent++;
                    $this->line("RGPD reminder (day {$day}) → proposal {$proposal->id}, {$consent->client_email}");
                }
            } catch (\Throwable $e) {
                Log::error('Failed to send RGPD consent reminder', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    private function sendDocsReminders(?int $proposalId): int
    {
        // Only while the ball is on the client's side: documents requested and
        // not yet approved. A partial submission counts — the client submitted
        // some slots and still owes the rest, which is precisely when he is
        // most likely to forget. A rejection rolls docs_submitted_at back to
        // null, so the remaining schedule resumes automatically.
        $proposals = Proposal::query()
            ->whereIn('stage', self::DOCS_PENDING_STAGES)
            ->whereNotNull('docs_request_sent_at')
            ->whereNotNull('docs_request_token')
            ->whereNull('docs_approved_at')
            ->when($proposalId, fn ($q) => $q->where('id', $proposalId))
            ->get();

        $sent = 0;
        foreach ($proposals as $proposal) {
            try {
                $isPartial = $proposal->docs_submitted_at !== null;
                $day = (int) $proposal->docsWindowDay();
                if (!in_array($day, self::DOCS_REMINDER_DAYS, true)) {
                    continue;
                }

                // Only a first send, a deliberate return or a resend after a failed
                // send restarts docs_request_sent_at (LF-100450) — the anchor date
                // in the key keeps cycles apart.
                $anchor = $proposal->docs_request_sent_at->format('Ymd');
                $dedupeKey = "docs_reminder:proposal:{$proposal->id}:anchor:{$anchor}:day:{$day}";
                if (ProposalEmailLog::where('dedupe_key', $dedupeKey)->exists()) {
                    continue;
                }

                $proposal->loadProposalDetails();
                $details = $proposal->proposalDetails;
                $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                    ?? $details?->accountHolders()->first();

                if (!$firstHolder) {
                    continue;
                }
                if (!filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
                    // LF-1133: same as the RGPD loop — the 30-day clock (and
                    // the day-31 cancellation) runs against a client nobody
                    // can reach; the process has to show it.
                    ProposalEmailLog::recordClientFailure(
                        $proposal,
                        'funding_documents_reminder',
                        $firstHolder->email,
                        $firstHolder->name,
                        \App\Models\ProposalEmailLog::invalidAddressReason($firstHolder->email)
                    );
                    continue;
                }

                // What the credit team has actually received (submittedOnly):
                // a file sitting on the link but never submitted has not
                // reached anyone, so it still counts as missing — the email
                // says so explicitly through has_pending_uploads.
                $missing = $proposal->fundingMissingDocumentSlots(true);

                // The client completed the set and the team simply hasn't
                // closed the validation yet — nothing left to ask him for.
                if ($isPartial && empty($missing)) {
                    continue;
                }

                $ok = EmailNotificationService::send(
                    'funding_documents_reminder',
                    self::documentsReminderPayload($proposal, $firstHolder, $details, $day, $isPartial, $missing)
                        + ['_dedupe_key' => $dedupeKey],
                    $proposal,
                    $firstHolder->email
                );

                self::sendDocumentsReminderWhatsApp($proposal, $firstHolder, $details);

                if ($ok) {
                    $sent++;
                    $this->line("Docs reminder (day {$day}) → proposal {$proposal->id}, {$firstHolder->email}");
                }
            } catch (\Throwable $e) {
                Log::error('Failed to send funding documents reminder', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * LF-1460 — documentos do imóvel em falta: um lembrete ao 30.º dia de
     * calendário depois do pedido (Lisboa), só com o que falta. Sem prazo e sem
     * cancelamento: este pedido não tem janela que feche o processo. O dia
     * conta-se a partir do último envio, por isso um reenvio recomeça a contagem.
     */
    private function sendPropertyDocsReminders(?int $proposalId): int
    {
        $proposals = Proposal::query()
            ->where('business_sector_id', 2)
            ->whereNotNull('property_docs_requested_at')
            ->whereNotIn('stage', self::TERMINAL_STAGES)
            ->when($proposalId, fn ($q) => $q->where('id', $proposalId))
            ->get();

        $sent = 0;
        foreach ($proposals as $proposal) {
            try {
                if (\App\Services\PropertyDocumentRequestService::daysSinceRequest($proposal)
                    !== \App\Services\PropertyDocumentRequestService::REMINDER_DAY) {
                    continue;
                }

                // A mesma chave por dia que o «Lembrar cliente» da gestora: o
                // dia 30 nunca leva dois lembretes.
                if (\App\Services\PropertyDocumentRequestService::sendReminder($proposal)
                    === \App\Services\PropertyDocumentRequestService::REMINDER_SENT) {
                    $sent++;
                    $this->line("Property docs reminder → proposal {$proposal->id}");
                }
            } catch (\Throwable $e) {
                Log::error('Failed to send property documents reminder', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    /**
     * Split docs_last_rejection_note into display lines.
     *
     * buildRejectionNote() writes one bullet per (holder, justification); the
     * leading marker is dropped here because the template renders its own gold
     * bullet, the same way it renders the missing-documents list.
     *
     * The strip is a /u regex, not ltrim(): ltrim's character list is a set of
     * BYTES, and "\u{2022}" is three of them (E2 80 A2) — the same E2 80 that
     * opens the em dash these lines are full of ("Joao Silva — Recibos: ...").
     * A holder-less line starting with one would have been eaten.
     */
    public static function rejectionNoteLines(?string $note): array
    {
        return collect(preg_split('/\r\n|\r|\n/', (string) $note))
            ->map(fn ($line) => trim(preg_replace('/^[\x{2022}\s]+/u', '', trim($line))))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The funding_documents_reminder payload, shared by this command and the
     * staff-triggered reminder on the proposal detail page so both channels
     * always send exactly the same email.
     *
     * The deadline copy fires whenever the process really is on the cancelling
     * track — which, since LF-100081, includes partial submissions: they lost
     * their exemption, so telling a client who sent four documents out of twelve
     * that there is no deadline would now be the lie. is_partial only changes
     * WHAT is asked for (the rest of the set, not a first submission).
     *
     * A returned process is a third case. Its slots all still hold a file — a
     * rejected upload is a filled slot — so the missing list comes back empty
     * and the template used to fall back to "aguarda a submissao dos
     * documentos", asking a client who already sent everything to send it
     * again, right next to a deadline threat that never said what to fix.
     * is_returned + rejection_lines carry the corrections the devolution email
     * already asked for, so every reminder in that window repeats them.
     */
    /**
     * The funding_documents_reminder WhatsApp message, shared by this command
     * and the staff-triggered reminder on the proposal detail page — the same
     * reason documentsReminderPayload() is shared: the two entry points must
     * never end up telling the client different things.
     *
     * No deadline and no missing-document list in the message. A template has a
     * FIXED number of variables and cannot drop one, and the deadline does not
     * always apply (docsWindowExpires()); the list is what the link is for.
     */
    public static function sendDocumentsReminderWhatsApp(Proposal $proposal, $firstHolder, $details): void
    {
        $financingLabel = FinancingType::labelOrGeneric($details?->financing_type);
        $uploadUrl = route('public.docs.show', ['token' => $proposal->docs_request_token]);

        WhatsAppService::sendToHolder(
            $firstHolder,
            $proposal,
            'funding_documents_reminder',
            [$firstHolder?->name, WhatsAppService::processLabel($financingLabel, $proposal), $uploadUrl],
            "Olá {$firstHolder?->name}, continuam em falta documentos no seu processo de "
                . WhatsAppService::processLabel($financingLabel, $proposal)
                . " no Grupo L&F. Pode enviá-los aqui: {$uploadUrl} Obrigado.",
        );
    }

    public static function documentsReminderPayload(
        Proposal $proposal,
        $firstHolder,
        $details,
        int $day,
        bool $isPartial,
        array $missing
    ): array {
        $summary = $proposal->fundingDocumentSlotSummary(true);

        // The deadline copy is only true when the process actually matches
        // docs:check-expired's own filter — the SAME predicate, so the two can
        // never drift into promising one thing and doing another. A complete
        // set awaiting validation, or a stage moved past documentation by hand,
        // is not on the cancelling track and must not be told it expires.
        //
        // $summary is handed over because the predicate would otherwise walk the
        // slots a second time — three more queries per reminder email.
        $canExpire = $proposal->docsWindowExpires($summary);

        // The documentation was sent back and has not come in again — exactly
        // the window between the devolution and the next submission.
        $isReturned = $proposal->docsReturnedToClient();

        return [
            'client_name'         => $firstHolder->name,
            'financing_type'      => $details?->financing_type,
            'upload_url'          => route('public.docs.show', ['token' => $proposal->docs_request_token]),
            'rgpd_withdraw_url'   => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
            'proposal_id'         => $proposal->id,
            'reminder_day'        => $day,
            'reminder_window'     => 'docs',
            'days_left'           => $canExpire ? max(0, self::DOCS_WINDOW_DAYS - $day) : null,
            'is_final_day'        => $canExpire && $day >= self::DOCS_WINDOW_DAYS,
            'can_expire'          => $canExpire,
            'is_partial'          => $isPartial,
            'is_returned'         => $isReturned,
            // The stored note verbatim, one entry per justification — the same
            // text the devolution email carried.
            'rejection_lines'     => $isReturned
                ? self::rejectionNoteLines($proposal->docs_last_rejection_note)
                : [],
            'deadline_date'       => $canExpire
                ? $proposal->docsWindowDeadline()?->format('d-m-Y')
                : null,
            'documents_filled'    => $summary['filled'],
            'documents_total'     => $summary['total'],
            'missing_documents'   => array_map(fn ($slot) => $slot['label'], $missing),
            // Files uploaded on the link but never submitted: the team has not
            // received them, so they show as missing — this tells him why.
            'has_pending_uploads' => $proposal->hasPendingFundingUploads(),
        ];
    }
}
