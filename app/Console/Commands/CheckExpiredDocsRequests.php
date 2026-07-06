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
 * "Documentos requisitados" to upload and submit the documentation; when the
 * window lapses the process is cancelled automatically (stage → Cancelado,
 * mirroring the manual cancellation flow) and both the client and the staff
 * are notified.
 *
 * Calendar-day arithmetic, matching reminders:credit-process — day 30 gets the
 * "último dia" reminder, expiry fires from day 31 on. A "devolver ao cliente"
 * rejection restarts the clock (reject() re-stamps docs_request_sent_at).
 */
class CheckExpiredDocsRequests extends Command
{
    protected $signature = 'docs:check-expired
        {--days=30 : Number of days the client has to submit the documents}
        {--proposal= : Limit to a single proposal id (used by the dev reminder simulator)}';

    protected $description = 'Cancel credit processes whose documents were not submitted within the configured window, notifying client and staff.';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $proposalId = $this->option('proposal') ? (int) $this->option('proposal') : null;

        $expired = Proposal::query()
            ->where('stage', 'Documentos requisitados')
            ->whereNotNull('docs_request_sent_at')
            ->whereNull('docs_submitted_at')
            ->whereNull('docs_approved_at')
            ->whereDate('docs_request_sent_at', '<=', today()->subDays($days + 1))
            ->when($proposalId, fn ($q) => $q->where('id', $proposalId))
            ->get();

        if ($expired->isEmpty()) {
            $this->info('No expired docs requests.');
            return self::SUCCESS;
        }

        $processed = 0;
        foreach ($expired as $proposal) {
            try {
                $daysElapsed = (int) $proposal->docs_request_sent_at->copy()->startOfDay()->diffInDays(today());

                DB::transaction(function () use ($proposal, $daysElapsed) {
                    $proposal->stage = 'Cancelado';
                    $proposal->save();

                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => $proposal->creator_id,
                        'description'        => 'Documentação não recebida em ' . $daysElapsed . ' dias — processo cancelado automaticamente.',
                    ]);
                });

                $proposal->loadProposalDetails();
                $details = $proposal->proposalDetails;
                $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                    ?? $details?->accountHolders()->first();

                $sharedPayload = [
                    'client_name'       => $firstHolder?->name,
                    'proposal_id'       => $proposal->id,
                    'proposal_number'   => $proposal->number,
                    'financing_type'    => $details?->financing_type,
                    'window_days'       => (int) $this->option('days'),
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

        $this->info("Processed {$processed} expired docs request(s).");
        return self::SUCCESS;
    }
}
