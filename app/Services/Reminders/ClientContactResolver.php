<?php

namespace App\Services\Reminders;

use Illuminate\Support\Facades\DB;

/**
 * Client name and phone for policies whose data comes from Real Vida.
 *
 * The RVS exports carry the holder's name ("Tomador") and NIF but no phone. A
 * phone only exists on policyholders captured through the in-app proposal flow,
 * reached the same two ways BirthdayReminderService reaches birth dates:
 *   1. Proposal chain: policy -> insurance_proposals.proposal_id -> policyholders
 *   2. NIF match:      policyholders.taxpayer_number == NIF
 *
 * Built in bulk (two queries) for a batch of rows, then read per row.
 */
class ClientContactResolver
{
    /** @var array<string,array{name:?string,phone:?string,birth_date:?string}> */
    private array $byNif = [];

    /** @var array<int,array{name:?string,phone:?string,birth_date:?string}> */
    private array $byPolicy = [];

    /**
     * @param iterable<string|null> $nifs
     * @param iterable<int|null>    $policyIds
     */
    public static function for(iterable $nifs, iterable $policyIds): self
    {
        $resolver = new self();

        $nifs = collect($nifs)->map(fn ($n) => trim((string) $n))->filter()->unique()->values();
        $policyIds = collect($policyIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();

        if ($nifs->isNotEmpty()) {
            DB::table('policyholders')
                ->whereIn('taxpayer_number', $nifs->all())
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get(['taxpayer_number', 'name', 'phone_number', 'birth_date'])
                ->each(function ($ph) use ($resolver) {
                    $resolver->byNif[trim((string) $ph->taxpayer_number)] = self::merge(
                        $resolver->byNif[trim((string) $ph->taxpayer_number)] ?? null,
                        $ph->name,
                        $ph->phone_number,
                        $ph->birth_date,
                    );
                });
        }

        if ($policyIds->isNotEmpty()) {
            DB::table('policies')
                ->join('insurance_proposals', 'insurance_proposals.proposal_id', '=', 'policies.proposal_id')
                ->join('policyholders', 'policyholders.insurance_proposal_id', '=', 'insurance_proposals.id')
                ->whereIn('policies.id', $policyIds->all())
                ->orderByDesc('policyholders.updated_at')
                ->orderByDesc('policyholders.id')
                ->get(['policies.id as policy_id', 'policyholders.name', 'policyholders.phone_number', 'policyholders.birth_date'])
                ->each(function ($row) use ($resolver) {
                    $resolver->byPolicy[(int) $row->policy_id] = self::merge(
                        $resolver->byPolicy[(int) $row->policy_id] ?? null,
                        $row->name,
                        $row->phone_number,
                        $row->birth_date,
                    );
                });
        }

        return $resolver;
    }

    /**
     * birth_date is the chosen record's raw value, so a caller that already
     * picked a person by birth date can check it is the same record.
     *
     * @return array{name:?string,phone:?string,birth_date:?string}
     */
    public function contact(?string $nif, ?int $policyId, ?string $holderName): array
    {
        // The policy's own proposal first: a NIF can be shared by records typed
        // for someone else (a company, a spouse filling in the proposal). Name
        // and phone always come from ONE record, never mixed across people; the
        // NIF match is used only when the policy has no record of its own.
        $record = ($policyId ? ($this->byPolicy[$policyId] ?? null) : null)
            ?? ($this->byNif[trim((string) $nif)] ?? null);

        return [
            // Real Vida's holder name is the same policy's holder, so it may
            // compete with the record's name on completeness.
            'name'  => self::fullerName($record['name'] ?? null, $holderName),
            'phone' => $record['phone'] ?? null,
            'birth_date' => $record['birth_date'] ?? null,
        ];
    }

    /**
     * The most complete of the candidate names — the one with most words.
     *
     * A proposal typed with just "Ana" must not hide the full name Real Vida
     * has, while a tie keeps the earlier candidate: the in-app name is written
     * with proper casing and accents, the RVS one in capitals without them.
     */
    public static function fullerName(?string ...$names): ?string
    {
        $best = null;
        $bestWords = 0;

        foreach ($names as $name) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
            $words = $name === '' ? 0 : count(explode(' ', $name));
            if ($words > $bestWords) {
                $best = $name;
                $bestWords = $words;
            }
        }

        return $best;
    }

    /**
     * Rows arrive freshest first: keep the freshest record, unless it has no
     * phone and an older one does — then the older record wins WHOLE (name and
     * phone together), so the two never belong to different people.
     *
     * @return array{name:?string,phone:?string,birth_date:?string}
     */
    private static function merge(?array $current, ?string $name, ?string $phone, ?string $birthDate): array
    {
        $name = trim((string) $name);
        $phone = trim((string) $phone);
        $birthDate = trim((string) $birthDate);
        $candidate = [
            'name' => $name !== '' ? $name : null,
            'phone' => $phone !== '' ? $phone : null,
            'birth_date' => $birthDate !== '' ? $birthDate : null,
        ];

        if ($current === null || (($current['phone'] ?? null) === null && $candidate['phone'] !== null)) {
            return $candidate;
        }

        return $current;
    }
}
