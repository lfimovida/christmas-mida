<?php

namespace App\Console\Commands;

use App\Models\Policy;
use Illuminate\Console\Command;

/**
 * LF-100097 — detect cancelled policies that generate NO clawback because they
 * have no `cancelled` PolicyPayment (report / dry-run only).
 *
 * The first-year cancellation clawback is derived entirely from PolicyPayment
 * rows with payment_status = 'cancelled' matched to the policy's
 * cancellation_cycle_year/month (see ConsultantCommission::calculateTotalCancelledInMonth).
 * If a policy was cancelled but that cancelled receipt never landed in the import,
 * the calculator never sees it: no row, no clawback, no money returned. The
 * formula is correct for the data it sees — the data is simply missing.
 *
 * Two known cases were found by accident while validating PR #196. An import gap
 * rarely stops at exactly two rows, so this command counts the WHOLE population
 * precisely and gives a repeatable way to detect the divergence in future
 * instead of stumbling on it during a review.
 *
 * It is read-only. Backfilling the missing cancelled receipts (or re-importing
 * from the RVS portal — see LF-100044) moves money and is a data operation that
 * needs sign-off; it is deliberately not performed here.
 */
class DetectMissingCancellations extends Command
{
    protected $signature = 'commissions:detect-missing-cancellations
                            {--json : Emit machine-readable JSON instead of tables}';

    protected $description = 'Report cancelled policies that have no cancelled PolicyPayment, so no clawback is generated (LF-100097)';

    public function handle(): int
    {
        // Category A — staged for a cancellation cycle but with no cancelled
        // receipt. These are the ones the monthly close SHOULD have clawed back
        // (it filters on cancellation_cycle_year/month) and silently did not.
        $stagedNoReceipt = Policy::query()
            ->whereNotNull('cancellation_cycle_year')
            ->whereNotNull('cancellation_cycle_month')
            ->whereDoesntHave('payments', fn ($q) => $q->where('payment_status', 'cancelled'))
            ->with('insuranceType', 'user')
            ->get();

        // Category B — a cancel_date is set but the policy was never staged into
        // a cancellation cycle AND has no cancelled receipt. Cancelled in the real
        // world, invisible to the clawback on both counts.
        //
        // ONLY the ACTIONABLE ones (MED M3): a clawback exists only for a
        // FIRST-YEAR cancellation on a policy that ACTUALLY PAID commission. A
        // policy cancelled after 12 months, or one that never collected a paid
        // premium (so no commission was ever awarded), yields nothing to claw back
        // and would only inflate the count (42 raw → the handful that matter).
        $cancelledUnstaged = Policy::query()
            ->whereNotNull('cancel_date')
            ->whereNull('cancellation_cycle_year')
            ->whereNotNull('start_date')
            ->whereDoesntHave('payments', fn ($q) => $q->where('payment_status', 'cancelled'))
            // First-year: cancelled within 12 months of the start date.
            ->whereRaw('cancel_date <= DATE_ADD(start_date, INTERVAL 12 MONTH)')
            // Commission was actually paid: at least one paid premium receipt.
            ->whereHas('payments', fn ($q) => $q->where('payment_status', 'paid')->where('premium_total', '>', 0))
            ->with('insuranceType', 'user')
            ->get();

        if ($this->option('json')) {
            $this->line(json_encode([
                'staged_no_cancelled_receipt' => $stagedNoReceipt->count(),
                'cancelled_unstaged_no_receipt' => $cancelledUnstaged->count(),
                'total' => $stagedNoReceipt->count() + $cancelledUnstaged->count(),
                'staged_policies' => $this->serialize($stagedNoReceipt),
                'unstaged_policies' => $this->serialize($cancelledUnstaged),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $this->info('LF-100097 — cancelled policies with no "cancelled" PolicyPayment');
        $this->newLine();

        $this->line("Category A — staged for a cancellation cycle, no cancelled receipt (SHOULD claw back, does not):");
        $this->renderTable($stagedNoReceipt);
        $this->newLine();

        $this->line("Category B — cancel_date set but never staged into a cycle, no cancelled receipt:");
        $this->renderTable($cancelledUnstaged);
        $this->newLine();

        $this->warn("Category A (missing clawback): {$stagedNoReceipt->count()}");
        $this->warn("Category B (cancelled, unstaged): {$cancelledUnstaged->count()}");
        $this->warn("Total affected policies: " . ($stagedNoReceipt->count() + $cancelledUnstaged->count()));
        $this->newLine();
        $this->line('Report only — nothing was created. Backfilling the missing cancelled receipts (or re-importing');
        $this->line('from RVS, LF-100044) moves money and needs sign-off. Run this after any import to catch new gaps.');

        return self::SUCCESS;
    }

    private function serialize($policies): array
    {
        return $policies->map(fn ($p) => [
            'policy_id' => $p->id,
            'policy_number' => $p->number,
            'user_id' => $p->user_id,
            'user_name' => $p->user->name ?? null,
            'insurance_type' => $p->insuranceType->acronym ?? null,
            // Policy has no `date` cast on start_date, so read it as the raw
            // string (optional()->toDateString() would yield null) — MED M2.
            'start_date' => $p->start_date ? (string) $p->start_date : null,
            'cancel_date' => $p->cancel_date ? (string) $p->cancel_date : null,
            'cancellation_cycle_year' => $p->cancellation_cycle_year,
            'cancellation_cycle_month' => $p->cancellation_cycle_month,
        ])->values()->all();
    }

    private function renderTable($policies): void
    {
        if ($policies->isEmpty()) {
            $this->line('  (none)');
            return;
        }
        $this->table(
            ['Policy ID', 'Number', 'User', 'Type', 'Start', 'Cancel date', 'Cycle Y/M'],
            $policies->map(fn ($p) => [
                $p->id,
                $p->number,
                $p->user->name ?? $p->user_id,
                $p->insuranceType->acronym ?? 'N/A',
                $p->start_date ? (string) $p->start_date : '—',
                $p->cancel_date ? (string) $p->cancel_date : '—',
                ($p->cancellation_cycle_year && $p->cancellation_cycle_month)
                    ? "{$p->cancellation_cycle_year}/{$p->cancellation_cycle_month}"
                    : '—',
            ])->all()
        );
    }
}
