<?php

namespace App\Services\Reminders;

use App\Models\Policy;
use App\Models\Policyholder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lists policies whose payments put them at risk of cancellation, sourced from
 * the data the RVS files already populate (PolicyPayment.payment_status +
 * Policy.current_payment_status). No new ingestion — this is a read over the
 * status the "Sincronização RVS" / commission imports keep fresh.
 */
class AtRiskPolicyService
{
    /** Policy.current_payment_status values that count as "at risk". */
    public const AT_RISK_STATUSES = ['some_overdue', 'in_collection'];

    /** Payment-level statuses that escalate toward cancellation. */
    public const RISK_PAYMENT_STATUSES = ['overdue', 'in_collection', 'pending_cancellation'];

    /**
     * @param int[]|null $ownerUserIds  Restrict to these owners' books (null = all).
     * @param bool       $includeCancelled  Also include already-cancelled policies.
     */
    public function list(?array $ownerUserIds = null, bool $includeCancelled = false): Collection
    {
        $statuses = self::AT_RISK_STATUSES;
        if ($includeCancelled) {
            $statuses[] = 'cancelled';
        }

        $policies = Policy::with([
                'user:id,name,phone_number',
                'insuranceType:id,name,acronym',
                'payments' => fn ($q) => $q->whereIn('payment_status', array_merge(self::RISK_PAYMENT_STATUSES, ['cancelled']))
                    ->orderByDesc('days_overdue'),
            ])
            ->whereIn('current_payment_status', $statuses)
            ->when($ownerUserIds !== null, fn ($q) => $q->whereIn('user_id', $ownerUserIds))
            ->get();

        // Fallback for the client name: holder_name is only populated once an RVS
        // sync imports the Tomador, so it is blank for most policies. Resolve the
        // name the same way the birthday service does — by NIF, then by the
        // proposal chain — batched to avoid N+1.
        [$nameByNif, $nameByProposal] = $this->resolveClientNames($policies);

        return $policies->map(function (Policy $policy) use ($nameByNif, $nameByProposal) {
            $worst = $policy->payments->first();

            $clientName = $policy->holder_name
                ?: ($nameByNif[trim((string) $policy->taxpayer_number)]
                    ?? ($policy->proposal_id ? ($nameByProposal[$policy->proposal_id] ?? null) : null));

            return [
                'policy_id'       => $policy->id,
                'policy_number'   => $policy->number,
                'holder_name'     => $clientName,
                'nif'             => $policy->taxpayer_number,
                'owner_user_id'   => $policy->user_id,
                'owner_name'      => $policy->user->name ?? null,
                'owner_phone'     => $policy->user->phone_number ?? null,
                'insurance_type'  => $policy->insuranceType->acronym ?? ($policy->insuranceType->name ?? null),
                'status'          => $policy->current_payment_status,
                'days_overdue'    => (int) ($worst->days_overdue ?? 0),
                'due_date'        => $worst->due_date ?? null,
                'posicao_sdd'     => $worst->posicao_sdd ?? null,
                'collection_status' => $worst->collection_status ?? null,
                'last_update'     => $policy->last_payment_update,
            ];
        })
        ->sortByDesc('days_overdue')
        ->values();
    }

    /**
     * Build [nameByNif, nameByProposalId] lookups for the policies missing a
     * holder_name, resolving the client name from policyholders (by NIF and by
     * the proposal chain). Two batched queries — no per-row lookups.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    private function resolveClientNames(Collection $policies): array
    {
        $needName = $policies->filter(fn (Policy $p) => empty($p->holder_name));

        if ($needName->isEmpty()) {
            return [collect(), collect()];
        }

        $nifs = $needName->pluck('taxpayer_number')
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->unique()
            ->values();

        $proposalIds = $needName->pluck('proposal_id')->filter()->unique()->values();

        $nameByNif = $nifs->isEmpty() ? collect() : Policyholder::query()
            ->whereIn('taxpayer_number', $nifs->all())
            ->whereNotNull('name')
            ->where('name', '<>', '')
            ->get(['taxpayer_number', 'name'])
            ->keyBy(fn (Policyholder $ph) => trim((string) $ph->taxpayer_number))
            ->map(fn (Policyholder $ph) => $ph->name);

        $nameByProposal = $proposalIds->isEmpty() ? collect() : collect(
            DB::table('policyholders')
                ->join('insurance_proposals', 'policyholders.insurance_proposal_id', '=', 'insurance_proposals.id')
                ->whereIn('insurance_proposals.proposal_id', $proposalIds->all())
                ->whereNotNull('policyholders.name')
                ->where('policyholders.name', '<>', '')
                ->get(['insurance_proposals.proposal_id', 'policyholders.name'])
        )->keyBy('proposal_id')->map(fn ($r) => $r->name);

        return [$nameByNif, $nameByProposal];
    }

    /** Counts for badges/summary. */
    public function counts(?array $ownerUserIds = null): array
    {
        $base = Policy::query()->when($ownerUserIds !== null, fn ($q) => $q->whereIn('user_id', $ownerUserIds));

        return [
            'some_overdue'  => (clone $base)->where('current_payment_status', 'some_overdue')->count(),
            'in_collection' => (clone $base)->where('current_payment_status', 'in_collection')->count(),
            'cancelled'     => (clone $base)->where('current_payment_status', 'cancelled')->count(),
        ];
    }
}
