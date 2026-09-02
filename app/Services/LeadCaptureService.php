<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\RealEstateLead;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Automatic Lead capture from the public entry points (site simulator / funding
 * form / contact form / real-estate interest). Every path is de-duplicated so a
 * returning visitor never spawns a second card — an existing match just gets a
 * fresh timeline note instead. All capture is best-effort: a failure here must
 * never break the public submission it hangs off, so the callers wrap it and
 * swallow exceptions.
 */
class LeadCaptureService
{
    /**
     * Find-or-create a Lead from a public submission.
     *
     * @param array{
     *   source:string, interest:string, name:?string, email:?string, phone:?string,
     *   notes:?string, assigned_consultant_id:?int, real_estate_lead_id:?int, proposal_id:?int
     * } $data
     */
    public static function capture(array $data): ?Lead
    {
        try {
            // Accept legacy origins too and normalise into the XD taxonomy.
            $source = Lead::normaliseSource($data['source'] ?? null);
            $interest = in_array($data['interest'] ?? null, Lead::INTERESTS, true) ? $data['interest'] : 'seguro';
            $name = trim((string) ($data['name'] ?? '')) ?: 'Sem nome';
            $email = ! empty($data['email']) ? Str::lower(trim($data['email'])) : null;
            $phone = ! empty($data['phone']) ? trim($data['phone']) : null;

            if (! $email && ! $phone && empty($data['real_estate_lead_id'])) {
                // Nothing to key on — a contactless card is noise. Skip.
                return null;
            }

            $existing = self::findDuplicate($email, $phone, $data['real_estate_lead_id'] ?? null);

            if ($existing) {
                // Reconcile: enrich blanks and record the fresh touch, never duplicate.
                $dirty = false;
                if (! $existing->email && $email) { $existing->email = $email; $dirty = true; }
                if (! $existing->phone && $phone) { $existing->phone = $phone; $dirty = true; }
                if (! $existing->real_estate_lead_id && ! empty($data['real_estate_lead_id'])) {
                    $existing->real_estate_lead_id = $data['real_estate_lead_id'];
                    $dirty = true;
                }
                if (! $existing->proposal_id && ! empty($data['proposal_id'])) {
                    $existing->proposal_id = $data['proposal_id'];
                    $dirty = true;
                }
                if ($dirty) {
                    $existing->save();
                }
                $existing->logActivity('note', null, 'Novo contacto via ' . self::sourceLabel($source) . '.', [
                    'source' => $source,
                ]);

                return $existing;
            }

            $lead = new Lead([
                'source' => $source,
                'name' => $name,
                'email' => $email,
                'interest' => $interest,
                'status' => 'novo',
                'notes' => $data['notes'] ?? null,
                'assigned_consultant_id' => $data['assigned_consultant_id'] ?? null,
                'real_estate_lead_id' => $data['real_estate_lead_id'] ?? null,
                'proposal_id' => $data['proposal_id'] ?? null,
            ]);
            // A captured lead nobody is responsible for goes into the central
            // pool, so every user sees it on the board and any consultant can
            // take it (capped like any other pool lead). Without this it sat at
            // pool_state 'none' with no owner and no assignee — visible only to
            // the company-wide roles, which is nobody who actually works leads.
            // A real-estate capture already carries the property's agent, so it
            // has an owner and stays out of the pool.
            if (! $lead->assigned_consultant_id) {
                $lead->pool_state = 'pool';
            }
            // Set through the mutator so phone/phone_normalized are normalised.
            $lead->phone = $phone;
            $lead->save();

            $lead->logActivity('created', null, 'Lead captada automaticamente (' . self::sourceLabel($source) . ').', [
                'source' => $source,
            ]);

            return $lead;
        } catch (\Throwable $e) {
            Log::warning('LeadCaptureService::capture failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Reconcile a RealEstateLead into the general pipeline. Keyed first on the
     * real_estate_lead_id link (so re-submissions of the same real-estate lead
     * never double-create), then on phone/email.
     */
    public static function captureFromRealEstate(RealEstateLead $rel, ?string $fallbackName = null): ?Lead
    {
        return self::capture([
            'source' => 'imobiliario',
            'interest' => 'imobiliario',
            'name' => $rel->name ?: $fallbackName ?: 'Interesse imobiliário',
            'email' => $rel->email,
            'phone' => $rel->phone,
            'assigned_consultant_id' => $rel->agent_id,
            'real_estate_lead_id' => $rel->id,
            'notes' => $rel->notes,
        ]);
    }

    /** An existing Lead matching this real-estate link, email or phone. */
    private static function findDuplicate(?string $email, ?string $phone, ?int $realEstateLeadId): ?Lead
    {
        if ($realEstateLeadId) {
            $byLink = Lead::where('real_estate_lead_id', $realEstateLeadId)->first();
            if ($byLink) {
                return $byLink;
            }
        }

        $normalized = Lead::normalisePhone($phone);

        return Lead::query()
            ->where(function ($q) use ($email, $normalized) {
                $matched = false;
                if ($email) {
                    $q->orWhere('email', $email);
                    $matched = true;
                }
                if ($normalized) {
                    $q->orWhere('phone_normalized', $normalized);
                    $matched = true;
                }
                if (! $matched) {
                    // Guard against an all-OR-empty clause matching everything.
                    $q->whereRaw('1 = 0');
                }
            })
            ->latest('id')
            ->first();
    }

    private static function sourceLabel(string $source): string
    {
        return Lead::sourceLabel($source);
    }
}
