<?php

namespace App\Services\Rvs;

use App\Imports\PaidReceiptsImport;
use App\Imports\OverduePaymentsImport;
use App\Imports\InCollectionPaymentsImport;
use App\Imports\CancellationProcessImport;
use App\Imports\CancelledReceiptsImport;
use App\Imports\RealVidaPdfImport;
use App\Models\GeneralSetting;
use App\Models\Policy;
use App\Services\Reminders\AtRiskPolicyService;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Single source of truth for ingesting RVS files into policy_payments + policy
 * status. Both commission generation (CommissionController / the
 * commission:generate-from-files command) and the new status-only
 * "Sincronização RVS" upload run THROUGH this service, so there is exactly one
 * parser path — generation simply continues afterwards while the sync stops here.
 *
 * It also reports which policies newly fell into an at-risk payment status during
 * the import, so callers can fire the "apólice em risco" notifications.
 */
class RvsImportService
{
    /** Map of option key => [importer class, human label]. */
    public const FILE_MAP = [
        'paid-receipts'        => [PaidReceiptsImport::class, 'Recibos cobrados'],
        'overdue'              => [OverduePaymentsImport::class, 'Apólices com atraso'],
        'in-collection'        => [InCollectionPaymentsImport::class, 'Apólices em cobrança'],
        'cancellation-process' => [CancellationProcessImport::class, 'Apólices em anulação'],
        'cancelled-receipts'   => [CancelledReceiptsImport::class, 'Recibos anulados'],
    ];

    /**
     * Run the RVS importers for the given month/year.
     *
     * @param array<string,string> $files  option key => filesystem path. May include 'extract-pdf'.
     * @return array{
     *   stats: array<string,array>, unmatched: array, matched_user_ids: int[],
     *   has_conflicts: bool, policies_matched: int, payments_written: int,
     *   unmatched_count: int, file_labels: string[], newly_at_risk_policy_ids: int[]
     * }
     */
    public function import(array $files, int $month, int $year): array
    {
        // Snapshot payment status so we can detect new at-risk transitions.
        $before = Policy::query()->pluck('current_payment_status', 'id');

        $commissionSource = GeneralSetting::getCommissionSource();
        $pdfPath = $files['extract-pdf'] ?? null;
        $usePdf = $pdfPath && in_array($commissionSource, ['pdf', 'hybrid'], true);

        $stats = [];
        $unmatched = [];
        $matchedUserIds = [];
        $fileLabels = [];
        $hasConflicts = false;
        $paymentsWritten = 0;
        $policiesMatched = 0;

        // PDF first — its lançadas section covers Recibos cobrados, so the
        // paid-receipts xls is then dropped (mirrors the commission flow).
        if ($usePdf) {
            $pdf = new RealVidaPdfImport();
            $pdf->setTargetMonth($month, $year);
            $pdf->import($pdfPath);

            $s = $pdf->getStats();
            $stats['extract-pdf'] = $s;
            $fileLabels[] = 'Extrato RVS (PDF)';
            $unmatched = array_merge($unmatched, $pdf->getUnmatched());
            $matchedUserIds = array_merge($matchedUserIds, $pdf->getMatchedUserIds());
            $hasConflicts = $hasConflicts || $pdf->hasConflicts();
            $paymentsWritten += (int) ($s['payments_created'] ?? 0) + (int) ($s['payments_updated'] ?? 0);
            $policiesMatched += (int) ($s['policies_matched'] ?? 0);
        }

        foreach (self::FILE_MAP as $key => [$class, $label]) {
            if ($usePdf && $key === 'paid-receipts') {
                continue;
            }
            $path = $files[$key] ?? null;
            if (! $path) {
                continue;
            }

            $importer = new $class();
            $importer->setTargetMonth($month, $year);

            // PhpSpreadsheet emits E_WARNING/E_NOTICE on binary XLS quirks.
            set_error_handler(function ($errno) {
                return in_array($errno, [E_WARNING, E_NOTICE, E_DEPRECATED], true);
            });
            try {
                Excel::import($importer, $path);
            } finally {
                restore_error_handler();
            }

            $s = $importer->getStats();
            $stats[$key] = $s;
            $fileLabels[] = $label;
            $unmatched = array_merge($unmatched, $importer->getUnmatched());
            $matchedUserIds = array_merge($matchedUserIds, $importer->getMatchedUserIds());
            $hasConflicts = $hasConflicts || $importer->hasConflicts();
            $paymentsWritten += (int) ($s['payments_created'] ?? 0) + (int) ($s['payments_updated'] ?? 0);
            $policiesMatched += (int) ($s['policies_matched'] ?? 0);
        }

        $newlyAtRisk = $this->detectNewlyAtRisk($before);

        Log::info('RvsImportService completed', [
            'month' => $month, 'year' => $year,
            'policies_matched' => $policiesMatched,
            'payments_written' => $paymentsWritten,
            'unmatched' => count($unmatched),
            'newly_at_risk' => count($newlyAtRisk),
        ]);

        return [
            'stats' => $stats,
            'unmatched' => $unmatched,
            'matched_user_ids' => array_values(array_unique($matchedUserIds)),
            'has_conflicts' => $hasConflicts,
            'policies_matched' => $policiesMatched,
            'payments_written' => $paymentsWritten,
            'unmatched_count' => count($unmatched),
            'file_labels' => $fileLabels,
            'newly_at_risk_policy_ids' => $newlyAtRisk,
        ];
    }

    /**
     * Policies that were healthy ('all_paid' or unknown) before the import and
     * are now in an at-risk status.
     *
     * @param \Illuminate\Support\Collection<int,string> $before  id => status before
     * @return int[]
     */
    protected function detectNewlyAtRisk($before): array
    {
        $after = Policy::query()
            ->whereIn('current_payment_status', AtRiskPolicyService::AT_RISK_STATUSES)
            ->pluck('current_payment_status', 'id');

        $newly = [];
        foreach ($after as $id => $status) {
            $prev = $before[$id] ?? 'all_paid';
            if (! in_array($prev, AtRiskPolicyService::AT_RISK_STATUSES, true)) {
                $newly[] = (int) $id;
            }
        }

        return $newly;
    }
}
