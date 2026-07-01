<?php

namespace App\Services\Reminders;

use App\Models\Policy;
use Illuminate\Support\Collection;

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
     * @param int|null $ownerUserId  Restrict to one consultant's book (null = all).
     * @param bool     $includeCancelled  Also include already-cancelled policies.
     */
    public function list(?int $ownerUserId = null, bool $includeCancelled = false): Collection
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
            ->when($ownerUserId, fn ($q) => $q->where('user_id', $ownerUserId))
            ->get();

        return $policies->map(function (Policy $policy) {
            $worst = $policy->payments->first();

            return [
                'policy_id'       => $policy->id,
                'policy_number'   => $policy->number,
                'holder_name'     => $policy->holder_name,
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

    /** Counts for badges/summary. */
    public function counts(?int $ownerUserId = null): array
    {
        $base = Policy::query()->when($ownerUserId, fn ($q) => $q->where('user_id', $ownerUserId));

        return [
            'some_overdue'  => (clone $base)->where('current_payment_status', 'some_overdue')->count(),
            'in_collection' => (clone $base)->where('current_payment_status', 'in_collection')->count(),
            'cancelled'     => (clone $base)->where('current_payment_status', 'cancelled')->count(),
        ];
    }
}
