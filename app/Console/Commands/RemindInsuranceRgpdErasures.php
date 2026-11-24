<?php

namespace App\Console\Commands;

use App\Models\InsuranceRgpdConsent;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\Insurance\InsuranceRgpdErasure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-1773 (A, 19/11) — an insurance proposal cancelled by an RGPD refusal
 * whose erasure the team has not confirmed 7 days later: ONE email to the
 * creator and the assigned user (Email Settings type
 * insurance_rgpd_erasure_reminder), then `rgpd_erasure_reminded_at` so it
 * never goes again. Nothing with INSURANCE_RGPD_CONSENT_ENABLED off.
 */
class RemindInsuranceRgpdErasures extends Command
{
    protected $signature = 'insurance:remind-rgpd-erasures';

    protected $description = 'LF-1773: one reminder 7 days after an insurance RGPD refusal whose data the team has not yet erased; retries contested CC copies';

    public function handle(): int
    {
        if (! InsuranceRgpdConsent::enabled()) {
            return self::SUCCESS;
        }

        $due = DB::table('insurance_proposals')
            ->whereNotNull('rgpd_erasure_requested_at')
            ->whereNull('rgpd_erasure_completed_at')
            ->whereNull('rgpd_erasure_reminded_at')
            ->where('rgpd_erasure_requested_at', '<=', now()->subDays(InsuranceRgpdErasure::REMINDER_DAYS))
            ->pluck('proposal_id');

        foreach ($due as $proposalId) {
            $proposal = Proposal::find($proposalId);
            // Claimed first, so two runs never send twice.
            $claimed = DB::table('insurance_proposals')->where('proposal_id', $proposalId)->whereNull('rgpd_erasure_reminded_at')
                ->update(['rgpd_erasure_reminded_at' => now()]);
            if (! $proposal || ! $claimed || ! InsuranceRgpdErasure::pending($proposal)) {
                continue;
            }
            $summary = InsuranceRgpdErasure::pendingSummary($proposal);
            try {
                EmailNotificationService::send('insurance_rgpd_erasure_reminder', [
                    'proposal_number' => $proposal->number ?: 'Nº '.$proposal->id,
                    'role' => $summary['role'] ?? 'Uma pessoa',
                    'withdrawn' => (bool) ($summary['withdrawn'] ?? false),
                    'date' => $summary['date'] ?? null,
                    'detail_url' => route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'pessoas']),
                ], $proposal);
            } catch (\Throwable $e) {
                Log::warning('insurance_rgpd_erasure_reminder não enviado', ['proposal_id' => $proposalId, 'error' => $e->getMessage()]);
            }
        }

        $this->retryContestedCopies();

        return self::SUCCESS;
    }

    /**
     * LF-1773 (D, review F3): a CC copy a disk refused to delete after the
     * person contested the emission reading is retried here, every day.
     */
    private function retryContestedCopies(): void
    {
        // U1: only the copies recorded at the contest — never a later upload.
        InsuranceRgpdConsent::whereNotNull('emission_cc_read_contested_at')->whereNotNull('contested_cc_copies')->each(function (InsuranceRgpdConsent $consent) {
            if (($consent->contested_cc_copies['pending'] ?? []) !== []) {
                $consent->purgeContestedCopies();
            }
        });
    }
}
