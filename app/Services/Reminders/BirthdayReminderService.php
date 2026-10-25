<?php

namespace App\Services\Reminders;

use App\Models\Policy;
use App\Models\Policyholder;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves client birthdays for active policies and turns them into anniversary
 * lists + scheduled-reminder due-lists.
 *
 * Birth dates are NOT carried by the RVS commission files. They live on
 * policyholders captured through the in-app proposal flow. We reach them two ways
 * (per product decision "proposal link + NIF match"):
 *   1. Proposal chain: Policy -> Proposal -> InsuranceProposal -> Policyholder
 *   2. NIF match:      policyholders.taxpayer_number == policies.taxpayer_number
 * NIF match covers imported (carteira/RVS) policies that have no proposal link.
 */
class BirthdayReminderService
{
    /**
     * Build the de-duplicated client list (one entry per owner+client) for all
     * active policies whose client birthday we can resolve.
     *
     * @return Collection<int,array>
     */
    public function clients(): Collection
    {
        [$nifMap, $proposalMap] = $this->buildBirthMaps();

        // Active book only: a cancelled policy is not someone we still call.
        $policies = Policy::with(['user:id,name,phone_number', 'insuranceType:id,name,acronym'])
            ->whereNull('cancel_date')
            ->get(['id', 'number', 'taxpayer_number', 'holder_name', 'user_id', 'proposal_id', 'insurance_type_id', 'current_payment_status']);

        $clients = [];

        foreach ($policies as $policy) {
            $nif = trim((string) $policy->taxpayer_number);
            $resolved = $nifMap[$nif] ?? ($policy->proposal_id ? ($proposalMap[$policy->proposal_id] ?? null) : null);
            if (! $resolved) {
                continue;
            }

            $birth = $this->parseBirthDate($resolved['birth_date']);
            if (! $birth) {
                continue;
            }

            // One reminder per owning consultant per client (a client may hold
            // several policies — we don't want to notify the consultant 3x).
            $key = $policy->user_id . '|' . ($nif !== '' ? $nif : 'p' . $policy->proposal_id);

            if (! isset($clients[$key])) {
                $clients[$key] = [
                    'owner_user_id' => $policy->user_id,
                    'owner_name'    => $policy->user->name ?? null,
                    'owner_phone'   => $policy->user->phone_number ?? null,
                    'nif'           => $nif,
                    // Stable per-client identifier for the reminder ledger: the NIF
                    // when present, otherwise a proposal-based key so NIF-less
                    // clients still de-duplicate correctly (max 50 chars to fit the
                    // reminder_logs.client_nif column).
                    'client_key'    => $nif !== '' ? $nif : 'p' . $policy->proposal_id,
                    'name'          => $resolved['name'] ?: $policy->holder_name,
                    // The Real Vida name, which can be fuller than the one typed
                    // in the proposal — the homepage pop-up picks the fuller one.
                    'holder_name'   => $policy->holder_name,
                    'client_phone'  => $resolved['phone'] ?? null,
                    'birth_date'    => $birth->format('Y-m-d'),
                    'policies'      => [],
                ];
            }

            $clients[$key]['policies'][] = [
                'id'             => $policy->id,
                'number'         => $policy->number,
                'insurance_type' => $policy->insuranceType->acronym ?? ($policy->insuranceType->name ?? null),
                'payment_status' => $policy->current_payment_status,
            ];
        }

        return collect(array_values($clients));
    }

    /**
     * Upcoming birthdays within $days, each with the weekend/holiday-shifted
     * "observed" reminder date and the age the client will turn.
     */
    public function upcoming(?int $days = null, ?Carbon $from = null): Collection
    {
        $days = $days ?? (int) config('reminders.birthday.upcoming_window_days', 15);
        $today = ($from ?? Carbon::now($this->tz()))->copy()->startOfDay();
        $limit = $today->copy()->addDays($days);

        return $this->clients()
            ->map(function (array $client) use ($today, $limit) {
                $birth = Carbon::parse($client['birth_date']);
                $occurrence = $this->nextOccurrence($birth, $today);

                $client['next_birthday'] = $occurrence->format('Y-m-d');
                $client['observed_date'] = BusinessDayHelper::previousBusinessDay($occurrence)->format('Y-m-d');
                $client['days_until'] = (int) $today->diffInDays($occurrence, false);
                $client['turning_age'] = $occurrence->year - $birth->year;
                $client['is_weekend_or_holiday'] = $client['observed_date'] !== $client['next_birthday'];

                return $client;
            })
            ->filter(fn (array $c) => Carbon::parse($c['next_birthday'])->betweenIncluded($today, $limit))
            ->sortBy('next_birthday')
            ->values();
    }

    /**
     * Reminders that should be SENT on $date, honouring the weekend/holiday
     * "previous business day" shift and the configured lead + day-of offsets.
     * Caller is responsible for de-duplication via the reminder_logs ledger.
     *
     * @return Collection<int,array> each: client + occurrence_date + offset_days
     */
    public function dueOn(Carbon $date, ?array $offsets = null): Collection
    {
        $date = $date->copy()->startOfDay();
        $offsets = $offsets ?? $this->offsets();

        $due = collect();

        foreach ($this->clients() as $client) {
            $birth = Carbon::parse($client['birth_date']);

            // Check this year's and next year's occurrence to cover the Dec→Jan
            // boundary where a lead reminder precedes the year rollover.
            foreach ([$date->year, $date->year + 1] as $year) {
                $occurrence = $this->occurrenceInYear($birth, $year);

                foreach ($offsets as $offset) {
                    $reminderDate = BusinessDayHelper::previousBusinessDay(
                        $occurrence->copy()->subDays($offset)
                    );

                    if ($reminderDate->isSameDay($date)) {
                        $due->push(array_merge($client, [
                            'occurrence_date' => $occurrence->format('Y-m-d'),
                            'offset_days'     => $offset,
                        ]));
                    }
                }
            }
        }

        return $due;
    }

    /** Configured reminder offsets: [lead_days, 0], de-duplicated & sorted desc. */
    public function offsets(): array
    {
        $lead = (int) config('reminders.birthday.lead_days', 7);
        $offsets = $lead > 0 ? [$lead, 0] : [0];

        return array_values(array_unique($offsets));
    }

    public function tz(): string
    {
        return config('reminders.timezone', 'Europe/Lisbon');
    }

    /**
     * @return array{0: array<string,array>, 1: array<int,array>}
     */
    protected function buildBirthMaps(): array
    {
        // LF-190 — the most recent record wins, in both maps. The same NIF shows
        // up on several policyholders (a second proposal for the same client, a
        // test repeated with the same NIF); keeping the first row found meant
        // the oldest birth date answered for every policy of that client, and a
        // birth date captured — or corrected — on the new proposal was never
        // seen: the client did not show up on «Aniversários» nor got a reminder.
        // NIF -> birth/name (covers imported policies with no proposal).
        $nifMap = [];
        Policyholder::query()
            ->whereNotNull('birth_date')
            ->where('birth_date', '<>', '')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get(['taxpayer_number', 'birth_date', 'name', 'phone_number'])
            ->each(function (Policyholder $ph) use (&$nifMap) {
                $nif = trim((string) $ph->taxpayer_number);
                if ($nif === '' || isset($nifMap[$nif])) {
                    return;
                }
                $nifMap[$nif] = ['birth_date' => $ph->birth_date, 'name' => $ph->name, 'phone' => $ph->phone_number];
            });

        // proposal_id -> birth/name (covers cases where the policy NIF differs
        // from the policyholder NIF but the proposal link is intact).
        $proposalMap = [];
        DB::table('policyholders')
            ->join('insurance_proposals', 'policyholders.insurance_proposal_id', '=', 'insurance_proposals.id')
            ->whereNotNull('policyholders.birth_date')
            ->where('policyholders.birth_date', '<>', '')
            ->whereNotNull('insurance_proposals.proposal_id')
            ->orderByDesc('policyholders.updated_at')
            ->orderByDesc('policyholders.id')
            ->get(['insurance_proposals.proposal_id', 'policyholders.birth_date', 'policyholders.name', 'policyholders.phone_number'])
            ->each(function ($row) use (&$proposalMap) {
                if (isset($proposalMap[$row->proposal_id])) {
                    return;
                }
                $proposalMap[$row->proposal_id] = ['birth_date' => $row->birth_date, 'name' => $row->name, 'phone' => $row->phone_number];
            });

        return [$nifMap, $proposalMap];
    }

    public function parseBirthDate(?string $value): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            // Accept both YYYY-MM-DD and DD/MM/YYYY.
            $date = str_contains($value, '/')
                ? Carbon::createFromFormat('d/m/Y', $value)
                : Carbon::parse($value);
            // Guard against absurd values.
            if ($date->year < 1900 || $date->year > (int) date('Y')) {
                return null;
            }
            return $date->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The birthday occurrence in a specific year (handles 29-Feb safely). */
    protected function occurrenceInYear(Carbon $birth, int $year): Carbon
    {
        $month = (int) $birth->month;
        $day = (int) $birth->day;
        if ($month === 2 && $day === 29 && ! Carbon::create($year, 1, 1)->isLeapYear()) {
            $day = 28;
        }
        return Carbon::create($year, $month, $day, 0, 0, 0);
    }

    /** Next birthday on/after $from. */
    protected function nextOccurrence(Carbon $birth, Carbon $from): Carbon
    {
        $occ = $this->occurrenceInYear($birth, $from->year);
        if ($occ->lt($from)) {
            $occ = $this->occurrenceInYear($birth, $from->year + 1);
        }
        return $occ;
    }
}
