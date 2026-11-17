<?php

namespace App\Support;

use App\Models\RvsSnapshotReceipt;
use App\Services\Reminders\AtRiskPolicyService;
use Illuminate\Support\Collection;

/**
 * LF-1140 — the receipts Real Vida still has open, with the Multibanco
 * reference (entidade + referência) the client pays them with.
 *
 * Read from the RVS snapshot (rvs_snapshot_receipts), never from the ledger:
 * the reference is only useful while the receipt can still be paid, and the
 * snapshot is exactly "what Real Vida says is open now". Each sync replaces
 * it, so an old import is never rewritten and the next one fills it in.
 *
 * This class does NOT decide who may see a receipt. Each caller is a page
 * that already gates on the receipt's policy or owner (the policy detail, the
 * CEO/FD cancellation-debt page); it only narrows to the rows those pages
 * already show. A null pair is «sem referência MB» on screen.
 */
class PolicyMbReceipts
{
    /** Reports whose receipts are still unpaid. «Recibos cobrados» are not. */
    public const OPEN_REPORTS = ['in_collection', 'overdue', 'pending_cancellation', 'cancelled'];

    /** The cancelled side, for the cancellation-debt page (LF-100025 / LF-274). */
    public const CANCELLATION_REPORTS = ['pending_cancellation', 'cancelled'];

    /** Hard cap for the per-agent list — a page, not an export. */
    private const OWNER_LIMIT = 200;

    /** Open receipts of one policy. */
    public static function for(int $policyId): array
    {
        $rows = RvsSnapshotReceipt::query()
            ->where('policy_id', $policyId)
            ->whereIn('report', self::OPEN_REPORTS)
            ->orderBy('due_date')
            ->orderBy('receipt_number')
            ->get();

        return self::shape($rows, withPolicy: false);
    }

    /** Receipts of one agent's book in the cancellation reports. */
    public static function forOwner(int $userId): array
    {
        $rows = RvsSnapshotReceipt::query()
            ->where('owner_user_id', $userId)
            ->whereIn('report', self::CANCELLATION_REPORTS)
            ->orderBy('due_date')
            ->orderBy('policy_number')
            ->orderBy('receipt_number')
            ->limit(self::OWNER_LIMIT)
            ->get();

        return self::shape($rows, withPolicy: true);
    }

    /** @param Collection<int,RvsSnapshotReceipt> $rows */
    private static function shape(Collection $rows, bool $withPolicy): array
    {
        return $rows->map(function (RvsSnapshotReceipt $r) use ($withPolicy) {
            $row = [
                'receipt_number' => $r->receipt_number,
                'report'         => $r->report,
                'report_label'   => AtRiskPolicyService::CARDS[$r->report] ?? $r->report,
                'amount'         => $r->premium_total !== null ? round((float) $r->premium_total, 2) : null,
                'due_date'       => $r->due_date?->format('Y-m-d'),
                // Both or neither — the importer never stores half a pair.
                'entity_mb'      => $r->entity_mb,
                'reference_mb'   => $r->reference_mb,
            ];

            if ($withPolicy) {
                $row['policy_id'] = $r->policy_id;
                $row['policy_number'] = $r->policy_number;
                $row['holder_name'] = $r->holder_name;
            }

            return $row;
        })->values()->all();
    }
}
