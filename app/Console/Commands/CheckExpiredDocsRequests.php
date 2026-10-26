<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Docs-window counterpart of rgpd:check-expired. The client has 30 days after
 * the document request to deliver the documentation; when the window lapses
 * without a COMPLETE set the process is cancelled automatically (stage →
 * Cancelado, mirroring the manual cancellation flow) and both the client and
 * the staff are notified.
 *
 * LF-100081 (L&F decision 20/08, PDF #13) replaced the calendar this command
 * used to serve. The rule is now flat:
 *
 *   30 days from the document request. Documentation incomplete → cancelled.
 *
 * The exemption that partial submissions used to enjoy — and the 90-day weekly
 * reminder tail built on top of it — is gone: "quando um cliente recebe o
 * pedido de documentos contamos 30 dias, depois disto se não tivermos a
 * documentação toda, o processo é cancelado automaticamente". Sending four
 * documents out of twelve no longer buys another two months.
 *
 * What still stops the clock is a COMPLETE submission awaiting validation: the
 * ball is on the credit team's side and the client cannot be punished for the
 * team's queue. That, and the stage: only the two documental stages are in
 * scope, so a process that already moved on is never touched.
 *
 * A "devolver ao cliente" rejection restarts the clock — reject() re-stamps
 * docs_request_sent_at, opening a full fresh window with its own reminder
 * ladder, whose day 25+ copy truthfully warns the process will be discontinued.
 *
 * The day arithmetic runs in Europe/Lisbon (Proposal::docsWindowDay), not in
 * the server's UTC: a request sent at 00:30 Lisbon is stored on the previous
 * UTC date, and counting it in UTC would cancel the process a day early.
 *
 * Boundary: the window closes when 30 days have actually elapsed, so the first
 * daily run that can cancel is day 31's — day 30 is still the client's, and it
 * is the day he gets the "último dia" reminder. Cancelling on the day-30 run
 * would take the process at 07:05, i.e. before 30 full days had passed.
 *
 * Nothing is destroyed: the documents, the verdicts and the history all stay,
 * only the stage changes and both sides are emailed.
 *
 * TWO GUARDS keep the promise that the cancellation is never a surprise, and
 * both matter on the day this ships. The reminder ladder only reaches days 5 to
 * 30, so a process already PAST day 30 when the rule goes live would get no
 * warning at all and then a cancellation email — precisely what the copy swears
 * cannot happen. A process is therefore cancelled only when:
 *
 *   1. its day 30 falls on or after the enforcement cutoff (--not-before, or
 *      config reminders.docs.cancel_not_before / DOCS_CANCEL_NOT_BEFORE). The
 *      operator sets this to the deploy date, so no window that closed under
 *      the old 90-day rule is ever taken; and
 *   2. its deadline is at most --grace-days (7) in the past. This one needs no
 *      configuration and is what makes the DEFAULT safe: a process cancelled
 *      normally is 1 day past its deadline, so one 17 days past is a process
 *      this command was never watching. It also survives a cron outage of up to
 *      a week without exempting legitimate processes.
 *
 * Both skips are reported rather than silent, so --dry-run tells the operator
 * exactly what is being held back and why — those processes need a human, not a
 * cron. Run `docs:check-expired --dry-run` against production before the first
 * scheduled run: it writes nothing and sends nothing.
 */
class CheckExpiredDocsRequests extends Command
{
    protected $signature = 'docs:check-expired
        {--days= : Number of days the client has to submit the documents}
        {--proposal= : Limit to a single proposal id (used by the dev reminder simulator)}
        {--dry-run : List what would be cancelled without changing anything or sending any email}
        {--not-before= : Only cancel windows whose last day (day 30) falls on or after this date (Y-m-d)}
        {--grace-days= : Skip processes more than this many days past their deadline (default 7)}';

    protected $description = 'Cancel credit processes whose documentation was not completed within the 30-day window, notifying client and staff.';

    /**
     * How far past its deadline a process may be and still be cancelled by the
     * cron. Beyond this it predates the rule — or the cron has been down long
     * enough that a human should look — and it is left alone.
     */
    public const LEGACY_GRACE_DAYS = 7;

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : Proposal::DOCS_WINDOW_DAYS;
        $proposalId = $this->option('proposal') ? (int) $this->option('proposal') : null;
        $dryRun = (bool) $this->option('dry-run');
        $graceDays = $this->option('grace-days') !== null
            ? (int) $this->option('grace-days')
            : self::LEGACY_GRACE_DAYS;

        $notBefore = $this->resolveNotBefore();
        if ($notBefore === false) {
            $this->error('--not-before (or DOCS_CANCEL_NOT_BEFORE) must be a date in Y-m-d format.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('DRY RUN — nothing is changed and no email is sent.');
        }
        if ($notBefore) {
            $this->line('Vigência: só cancela janelas que terminem em ' . $notBefore->format('d-m-Y') . ' ou depois.');
        }

        // Coarse SQL pre-filter (UTC, one day of slack) — the exact day is
        // decided per process in Lisbon time below, where a partial submission
        // no longer buys an exemption but a complete one does.
        $candidates = Proposal::query()
            // Funding only. The documental flow exists nowhere else, and
            // documentsSubmissionComplete() returns false on an empty slot list
            // — so a stray non-funding row carrying these columns would read as
            // "incomplete" and be cancelled.
            ->where('business_sector_id', 2)
            ->whereIn('stage', Proposal::DOCS_WINDOW_STAGES)
            ->whereNotNull('docs_request_sent_at')
            ->whereNull('docs_approved_at')
            ->where('docs_request_sent_at', '<=', now()->subDays($days))
            ->when($proposalId, fn ($q) => $q->where('id', $proposalId))
            ->get();

        $processed = 0;
        $held = 0;
        foreach ($candidates as $proposal) {
            try {
                $daysElapsed = $proposal->docsWindowDay();
                if ($daysElapsed === null || $daysElapsed <= $days) {
                    continue;
                }

                $proposal->loadProposalDetails();
                if (!$proposal->docsWindowExpires()) {
                    continue;
                }

                $deadline = $proposal->docsWindowDeadline();

                if ($notBefore && $deadline && $deadline->lt($notBefore)) {
                    $held++;
                    $this->warn("Retido (anterior à vigência): processo {$proposal->id} — dia {$daysElapsed}, prazo terminou em {$deadline->format('d-m-Y')}. Precisa de decisão manual.");
                    continue;
                }

                $daysPastDeadline = $daysElapsed - $days;
                if ($daysPastDeadline > $graceDays) {
                    $held++;
                    $this->warn("Retido ({$daysPastDeadline} dias após o prazo, limite {$graceDays}): processo {$proposal->id} — dia {$daysElapsed}. Não recebeu o aviso do dia 30; precisa de decisão manual.");
                    continue;
                }

                if ($dryRun) {
                    $processed++;
                    $this->line("[dry-run] Cancelaria o processo {$proposal->id} ({$proposal->number}) — dia {$daysElapsed}, prazo " . ($deadline?->format('d-m-Y') ?? '?') . '.');
                    continue;
                }

                DB::transaction(function () use ($proposal, $daysElapsed) {
                    $proposal->stage = 'Cancelado';
                    $proposal->save();

                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => $proposal->creator_id,
                        'description'        => 'Documentação não recebida em ' . $daysElapsed . ' dias — processo cancelado automaticamente. Os documentos já submetidos foram mantidos.',
                    ]);
                });

                $details = $proposal->proposalDetails;
                $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                    ?? $details?->accountHolders()->first();

                $sharedPayload = [
                    'client_name'       => $firstHolder?->name,
                    'proposal_id'       => $proposal->id,
                    'proposal_number'   => $proposal->number,
                    'financing_type'    => $details?->financing_type,
                    'window_days'       => $days,
                    'requested_at'      => $proposal->docs_request_sent_at?->format('d-m-Y'),
                ];

                // Notify client (process cancelled). LF-1133: the address goes
                // as it is — an invalid one is recorded by the service as a
                // visible failure on the process, like a relay rejection.
                if ($firstHolder) {
                    EmailNotificationService::send(
                        'funding_documents_expired',
                        $sharedPayload + [
                            'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
                        ],
                        $proposal,
                        $firstHolder->email
                    );
                }

                // Notify consultant / credit team (internal)
                EmailNotificationService::send(
                    'funding_documents_expired_consultant',
                    $sharedPayload + [
                        'client_email'        => $firstHolder?->email,
                        'proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                    ],
                    $proposal
                );

                $processed++;
                $this->line("Docs window expired → proposal {$proposal->id} cancelled ({$daysElapsed} days).");
            } catch (\Throwable $e) {
                Log::error('Failed to process expired docs request', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if ($held > 0) {
            $this->warn("{$held} processo(s) retido(s) — fora da vigência ou demasiado depois do prazo. Nenhum foi cancelado.");
        }

        if ($processed === 0) {
            $this->info('No expired docs requests.');

            return self::SUCCESS;
        }

        $this->info($dryRun
            ? "[dry-run] {$processed} processo(s) seriam cancelados."
            : "Processed {$processed} expired docs request(s).");

        return self::SUCCESS;
    }

    /**
     * The enforcement cutoff: the option wins over the config, and an empty
     * value means "no cutoff" (the grace window is then the only guard).
     *
     * Returns false — not null — on an unparseable date, so a typo in the
     * deploy config fails the run loudly instead of quietly cancelling
     * everything it was meant to protect.
     *
     * @return Carbon|null|false
     */
    private function resolveNotBefore()
    {
        $raw = $this->option('not-before') ?: config('reminders.docs.cancel_not_before');
        $raw = is_string($raw) ? trim($raw) : $raw;
        if (empty($raw)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('Y-m-d', $raw, Proposal::DOCS_WINDOW_TIMEZONE)->startOfDay();

            // createFromFormat rolls "2026-13-45" over into a real date instead
            // of refusing it; round-tripping is what catches that.
            return $date->format('Y-m-d') === $raw ? $date : false;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
