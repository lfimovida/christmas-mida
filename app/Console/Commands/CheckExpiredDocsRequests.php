<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use Illuminate\Console\Command;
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
 */
class CheckExpiredDocsRequests extends Command
{
    protected $signature = 'docs:check-expired
        {--days= : Number of days the client has to submit the documents}
        {--proposal= : Limit to a single proposal id (used by the dev reminder simulator)}';

    protected $description = 'Cancel credit processes whose documentation was not completed within the 30-day window, notifying client and staff.';

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : Proposal::DOCS_WINDOW_DAYS;
        $proposalId = $this->option('proposal') ? (int) $this->option('proposal') : null;

        // Coarse SQL pre-filter (UTC, one day of slack) — the exact day is
        // decided per process in Lisbon time below, where a partial submission
        // no longer buys an exemption but a complete one does.
        $candidates = Proposal::query()
            ->whereIn('stage', Proposal::DOCS_WINDOW_STAGES)
            ->whereNotNull('docs_request_sent_at')
            ->whereNull('docs_approved_at')
            ->where('docs_request_sent_at', '<=', now()->subDays($days))
            ->when($proposalId, fn ($q) => $q->where('id', $proposalId))
            ->get();

        $processed = 0;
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

                // Notify client (process cancelled)
                if ($firstHolder && filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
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
                        'proposal_detail_url' => url("/processos/detalhe/{$proposal->id}"),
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

        if ($processed === 0) {
            $this->info('No expired docs requests.');

            return self::SUCCESS;
        }

        $this->info("Processed {$processed} expired docs request(s).");

        return self::SUCCESS;
    }
}
