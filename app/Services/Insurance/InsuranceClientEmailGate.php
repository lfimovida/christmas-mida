<?php

namespace App\Services\Insurance;

use App\Models\ClientContactConsent;
use App\Models\InsuranceClientEmailLog;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * LF-1773 — the one place that decides whether an automatic email may reach an
 * insurance client, and that records what happened to it.
 *
 * Called from EmailNotificationService::send for every type below, so a new
 * insurance client email only has to be listed here to follow the client's
 * answer. «Não» holds the email back; «Sim» and «not asked» (proposals created
 * before LF-1773) send as before.
 *
 * Not listed on purpose: the insurance RGPD request (LF-1113) and the
 * «proposta recebida» message that replaces it for the holder (19/11). They
 * ask for the legal authorisation to process the data and the contact choice
 * itself, and must reach the client whatever the contact preference
 * (Ricardo, 18/11/2026).
 */
class InsuranceClientEmailGate
{
    public const CLIENT_TYPES = [
        'policy_created_client',
        // LF-1778 (#1095): the overdue payment notice to the client.
        'policy_payment_overdue_client',
    ];

    /** Off with INSURANCE_CONTACT_CONSENT_ENABLED: nothing held back, nothing logged (as before). */
    public static function covers(string $typeKey): bool
    {
        return ClientContactConsent::insuranceEnabled() && in_array($typeKey, self::CLIENT_TYPES, true);
    }

    /** True when the client of this policy/proposal answered «Não» to email. */
    public static function blocks(string $typeKey, ?Model $related): bool
    {
        if (! self::covers($typeKey)) {
            return false;
        }

        $holder = self::policyholderFor($related);

        return $holder !== null
            && ClientContactConsent::currentFor($holder)[ClientContactConsent::CHANNEL_EMAIL] === false;
    }

    public static function policyholderFor(?Model $related): ?Policyholder
    {
        return match (true) {
            $related instanceof Policyholder => $related,
            $related instanceof Policy => Policyholder::forPolicy($related),
            $related instanceof Proposal => $related->insuranceProposal?->policyHolder,
            default => null,
        };
    }

    public static function record(string $typeKey, ?Model $related, ?string $email, string $status, ?string $reason = null): void
    {
        if (! self::covers($typeKey)) {
            return;
        }

        try {
            $policy = $related instanceof Policy ? $related : null;
            if ($policy === null && $related instanceof Proposal) {
                $policy = Policy::where('proposal_id', $related->id)->orderByDesc('id')->first();
            }

            InsuranceClientEmailLog::create([
                'policy_id' => $policy?->id,
                'policyholder_id' => self::policyholderFor($related)?->id,
                'email_type_key' => $typeKey,
                'recipient_email' => (string) $email,
                'status' => $status,
                'reason' => $reason,
                'sent_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Best effort, like every email log: never break the send.
            Log::warning('Insurance client email log not written', [
                'type' => $typeKey,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
