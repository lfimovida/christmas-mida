<?php

namespace App\Services\Reminders;

use App\Models\Policy;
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
            // LF-190 — the policy's own proposal first (as ClientContactResolver):
            // another proposal on the same NIF — abandoned, refused, a typo —
            // must not move an active policy's birthday. Its record counts first
            // only when it is the policy's holder (same NIF, or no NIF to tell);
            // a record typed for someone else (spouse, company) comes after the
            // NIF match, which also covers policies with no proposal (RVS imports).
            $own = $policy->proposal_id ? ($proposalMap[$policy->proposal_id] ?? []) : [];
            $sameHolder = fn (array $r) => $nif === '' || $r['nif'] === '' || $r['nif'] === $nif;
            $resolved = $this->firstValid(array_filter($own, $sameHolder))
                ?? $this->firstValid($nifMap[$nif] ?? [])
                ?? $this->firstValid($own);
            if (! $resolved) {
                continue;
            }

            $birth = $resolved['parsed'];

            // One reminder per owning consultant per client (a client may hold
            // several policies — we don't want to notify the consultant 3x).
            $key = $policy->user_id . '|' . ($nif !== '' ? $nif : 'p' . $policy->proposal_id);

            // Several active policies of one client with different dates: the
            // most recently captured record answers for the client.
            if (isset($clients[$key]) && $this->newer($resolved, $clients[$key]['_rank'])) {
                $clients[$key]['name'] = $resolved['name'] ?: $policy->holder_name;
                $clients[$key]['client_phone'] = $resolved['phone'] ?? null;
                $clients[$key]['birth_date'] = $birth->format('Y-m-d');
                $clients[$key]['_rank'] = $resolved['rank'];
            }

            if (! isset($clients[$key])) {
                $clients[$key] = [
                    '_rank'         => $resolved['rank'],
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

        return collect(array_values($clients))
            ->map(function (array $client) {
                unset($client['_rank']);

                return $client;
            });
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
     * Candidate birth records, newest first, keyed by NIF and by proposal id.
     *
     * LF-190 — every record is kept, not only the first one found: the same NIF
     * shows up on several policyholders (a second proposal for the same client,
     * a test repeated with the same NIF), and keeping one row meant the oldest
     * birth date answered and a date captured or corrected later was never
     * seen. The caller takes the first candidate whose date parses, so a newer
     * row with an unreadable date falls back to the next one instead of
     * dropping the client.
     *
     * The NIF map leaves out records of refused and cancelled proposals: a
     * proposal that never became a policy is not where the client's data is.
     *
     * @return array{0: array<string,array<int,array>>, 1: array<int,array<int,array>>}
     */
    protected function buildBirthMaps(): array
    {
        $rows = DB::table('policyholders')
            ->leftJoin('insurance_proposals', 'policyholders.insurance_proposal_id', '=', 'insurance_proposals.id')
            ->leftJoin('proposals', 'insurance_proposals.proposal_id', '=', 'proposals.id')
            ->leftJoin('proposal_statuses', 'proposals.proposal_status_id', '=', 'proposal_statuses.id')
            ->whereNotNull('policyholders.birth_date')
            ->where('policyholders.birth_date', '<>', '')
            ->orderByDesc('policyholders.updated_at')
            ->orderByDesc('policyholders.id')
            ->get([
                'policyholders.id', 'policyholders.updated_at', 'policyholders.taxpayer_number',
                'policyholders.birth_date', 'policyholders.name', 'policyholders.phone_number',
                'insurance_proposals.proposal_id', 'proposal_statuses.slug as proposal_status',
            ]);

        $nifMap = [];
        $proposalMap = [];

        foreach ($rows as $row) {
            $nif = trim((string) $row->taxpayer_number);
            $record = [
                'nif'        => $nif,
                'birth_date' => $row->birth_date,
                'name'       => $row->name,
                'phone'      => $row->phone_number,
                'rank'       => [(string) $row->updated_at, (int) $row->id],
            ];

            // proposal_id -> records (the policy's own proposal).
            if ($row->proposal_id) {
                $proposalMap[$row->proposal_id][] = $record;
            }

            // NIF -> records (covers imported policies with no proposal).
            if ($nif !== '' && ! in_array($row->proposal_status, self::DEAD_PROPOSAL_STATUSES, true)) {
                $nifMap[$nif][] = $record;
            }
        }

        return [$nifMap, $proposalMap];
    }

    /** Proposal statuses whose policyholder data never stands for the client. */
    private const DEAD_PROPOSAL_STATUSES = ['insurance-refused', 'insurance-cancelled'];

    /** The first (newest) candidate whose birth date parses, with the date attached. */
    private function firstValid(array $candidates): ?array
    {
        foreach ($candidates as $candidate) {
            if ($parsed = $this->parseBirthDate($candidate['birth_date'])) {
                return $candidate + ['parsed' => $parsed];
            }
        }

        return null;
    }

    /** Whether $candidate was captured after the record ranked $rank. */
    private function newer(array $candidate, array $rank): bool
    {
        return $candidate['rank'] > $rank;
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
