<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\RgpdCancellationNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckExpiredRgpdConsents extends Command
{
    protected $signature = 'rgpd:check-expired
        {--days=7 : Number of days after which an unsigned consent expires}
        {--proposal= : Limit to a single proposal id (used by the dev reminder simulator)}';

    protected $description = 'Mark unsigned RGPD consent requests as rejected after the configured number of days, notify the client and the consultant.';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $rejectedStatusId = ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id');

        if (!$rejectedStatusId) {
            $this->error("ProposalStatus with slug 'funding-rgpd-rejected' not found. Run ProposalStatusSeeder.");
            return self::FAILURE;
        }

        $proposalId = $this->option('proposal') ? (int) $this->option('proposal') : null;

        $expired = ProposalRgpdConsent::expiredUnsigned($days)
            // Only refuse processes still inside the RGPD phase. A stale
            // unsigned consent on a process that advanced past RGPD or already
            // closed (Cancelado/Descontinuado) is skipped — the 2026-07-23
            // first live run refused such processes and emailed their clients,
            // which the client explicitly does not want.
            ->whereHas('proposal', fn ($q) => $q->whereIn('stage', Proposal::RGPD_PENDING_STAGES))
            ->when($proposalId, fn ($q) => $q->where('proposal_id', $proposalId))
            ->with(['proposal', 'accountHolder'])
            ->get()
            // A titular added to a process already under way (LF-100084) is
            // exempt: this deadline exists so a brand-new process doesn't sit
            // unsigned forever, and firing it here would close a process
            // already deep in the funnel — possibly with the 1st titular's
            // documentation approved — because the titular who was just added
            // took a week to click. His consent stays pending and the
            // gestor(a) chases him, or removes him.
            ->reject(fn (ProposalRgpdConsent $consent) => $consent->isLateAddition())
            ->values();

        if ($expired->isEmpty()) {
            $this->info('No expired RGPD consents.');
            return self::SUCCESS;
        }

        $processed = 0;
        // Tracks proposals already warned so a proposal with two expired
        // consents doesn't email its signed co-holders twice.
        $notified = collect();
        foreach ($expired as $consent) {
            try {
                // Read before the transaction stamps 'Recusado RGPD' over it —
                // the co-holder email states where the process was when it closed.
                $stageBeforeCancellation = $consent->proposal?->stage;

                DB::transaction(function () use ($consent, $rejectedStatusId) {
                    $consent->update(['rejected_at' => now()]);

                    if ($consent->proposal) {
                        $consent->proposal->proposal_status_id = $rejectedStatusId;
                        // Stamp the funnel stage too so the existing
                        // ProcessManagement dashboard machinery (active
                        // filters, "Concluídos" tiles) treats RGPD-expired
                        // proposals like any other terminal stage.
                        $consent->proposal->stage = 'Recusado RGPD';
                        $consent->proposal->save();

                        $daysElapsed = (int) abs($consent->sent_at->diffInDays(now()));
                        ProposalStatusHistory::create([
                            'proposal_id'        => $consent->proposal->id,
                            'proposal_status_id' => $rejectedStatusId,
                            'user_id'            => $consent->consultant_id,
                            'description'        => 'Consentimento RGPD não recebido em ' . $daysElapsed . ' dias',
                        ]);
                    }
                });

                // Notify client (rejection)
                EmailNotificationService::send(
                    'rgpd_consent_rejected',
                    [
                        'client_name' => $consent->client_name,
                        'proposal_id' => $consent->proposal_id,
                        'proposal_number' => $consent->proposal?->number,
                    ],
                    $consent->proposal,
                    $consent->client_email
                );

                // Notify consultant (internal)
                EmailNotificationService::send(
                    'rgpd_consent_expired',
                    [
                        // LF-100504: o aviso à equipa leva o número do processo e
                        // ids, nunca o nome nem o email do titular (o sino fica).
                        'proposal_id' => $consent->proposal_id,
                        'proposal_number' => $consent->proposal?->number,
                        'sent_at' => optional($consent->sent_at)->format('Y-m-d H:i'),
                        'rejected_at' => optional($consent->rejected_at)->format('Y-m-d H:i'),
                    ],
                    $consent->proposal
                );

                // Warn co-holders who DID sign that the process was closed
                // because RGPD wasn't completed by all holders.
                if ($consent->proposal && !$notified->contains($consent->proposal_id)) {
                    $signed = $consent->proposal->proposalRgpdConsents()
                        ->whereNotNull('signed_at')
                        ->whereNull('rejected_at')
                        ->whereNull('superseded_at')
                        ->get(['account_holder_id', 'client_email', 'client_name']);

                    if ($signed->isNotEmpty()) {
                        RgpdCancellationNotifier::notify(
                            $consent->proposal,
                            // LF-100646: o endereço actual; o do consentimento fica como prova.
                            $signed->map(fn ($c) => ['email' => $c->currentEmail(), 'name' => $c->client_name])->all(),
                            $stageBeforeCancellation
                        );
                        $notified->push($consent->proposal_id);
                    }
                }

                $processed++;
            } catch (\Throwable $e) {
                Log::error('Failed to process expired RGPD consent', [
                    'consent_id' => $consent->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Processed {$processed} expired RGPD consent(s).");
        return self::SUCCESS;
    }
}
