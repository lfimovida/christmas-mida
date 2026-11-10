<?php

namespace App\Services\Commissions;

use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\Policy;
use App\Models\PolicyStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

abstract class BaseCommissionCalculator implements CommissionInterface
{
    protected User $user;
    protected int $month;
    protected int $year;
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;

    /**
     * Users already walked in this team calculation, root included, shared by
     * reference down the recursion in calculate() (LF-100119).
     */
    protected array $visitedUserIds = [];

    /**
     * Compute the retention fund to withhold this month, honouring the
     * accumulated cap. Returns 0 when the user is already at or over the
     * cap; returns the partial amount when withholding the full 5% would
     * push the accumulated total past the cap.
     *
     * Note: excludes the current month's Commission row from the accumulated
     * sum (in case this is a regeneration) so we don't double-count.
     */
    public static function computeRetentionFund(float $grossCommission, int $userId, int $month, int $year, ?Carbon $date = null): float
    {
        if ($grossCommission <= 0) {
            return 0.0;
        }

        $cap = CommissionSetting::getRetentionFundCap($date);
        if ($cap <= 0) {
            // No cap configured — fall back to legacy unconditional 5%.
            return round($grossCommission * CommissionSetting::getRetentionPercentage($date), 2);
        }

        // Accumulated = historical opening (imported from Liliana's Saldos workbook)
        // + sum of retention_fund on prior commissions.
        $openingRetention = (float) (User::where('id', $userId)->value('opening_retention_fund') ?? 0);
        $priorRetention = (float) Commission::where('user_id', $userId)
            ->where(function ($q) use ($month, $year) {
                $q->where('year', '<', $year)
                  ->orWhere(function ($q2) use ($month, $year) {
                      $q2->where('year', $year)->where('month', '<', $month);
                  });
            })
            ->sum('retention_fund');
        $accumulated = $openingRetention + $priorRetention;

        $remaining = max(0.0, $cap - $accumulated);
        if ($remaining <= 0) {
            return 0.0;
        }

        $withThisMonth = round($grossCommission * CommissionSetting::getRetentionPercentage($date), 2);
        return (float) min($withThisMonth, round($remaining, 2));
    }

    /**
     * Constrain a fundings query to a commission month.
     *
     * Prefers the explicit commission_month/commission_year chosen by the financeira
     * when marking the credit as available for commission. For older fundings that
     * predate those columns (commission_month NULL), falls back to the legacy rule:
     * the month the proposal's status changed to "funding-deeded". Keeps existing
     * fundings behaving exactly as before while letting new ones pick their month.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\Relation|\Illuminate\Database\Eloquent\Builder  $query
     */
    public static function applyFundingMonthFilter($query, $deededStatus, int $year, int $month)
    {
        return $query->where(function ($q) use ($deededStatus, $year, $month) {
            $q->where(function ($explicit) use ($year, $month) {
                $explicit->where('commission_year', $year)
                    ->where('commission_month', $month);
            })->orWhere(function ($legacy) use ($deededStatus, $year, $month) {
                $legacy->whereNull('commission_month')
                    ->whereHas('proposal.proposalStatusHistory', function ($h) use ($deededStatus, $year, $month) {
                        // LF-1646: log lines (WhatsApp consent, portal robot) carry the
                        // stage at the time but are not a stage change: they must not
                        // become the commission month.
                        \App\Services\WhatsAppConsentHistory::excludePrefixes($h, [
                            \App\Services\WhatsAppConsentHistory::PREFIX,
                            \App\Services\PortalRobot\PortalRobotHistory::PREFIX,
                        ]);
                        $h->where('proposal_status_id', $deededStatus->id)
                            ->whereYear('created_at', $year)
                            ->whereMonth('created_at', $month);
                    });
            });
        });
    }

    public function __construct(User $user, int $month, int $year)
    {
        $this->user = $user;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    abstract protected function getCommissionRole(): string;

    /**
     * Months of the policy the client ACTUALLY paid, derived from the imported
     * RVS receipts (policy_payments). Cancellation clawbacks must be
     * proportional to what was really collected — date arithmetic overstates
     * it whenever SDD collections failed or the policy was re-issued (e.g. a
     * policy "3 months old" with a single paid receipt must refund 11/12 of
     * the annual commission, not 9/12).
     *
     * A receipt counts the months its period spans (mensal = 1, trimestral =
     * 3, anual = 12). Rows without a positive premium are ignored — the
     * extrato import records bookkeeping rows (estornos/anulações) with NULL
     * premium that must never count as collected months.
     *
     * Returns null when the policy has no usable receipt data (legacy
     * policies predating the RVS imports) so callers can fall back to the old
     * date arithmetic.
     */
    /**
     * Rappel clawback for first-year cancellations, computed on the SAME basis
     * the monthly rappel is AWARDED on: the annualized API of the policies
     * EMITTED in a month (não os recibos cobrados — o caminho antigo usava a
     * base de cobranças e devolvia sempre 0€). Per emission month, the refund
     * is the tier difference between the rappel as awarded (with the now-
     * cancelled policies) and the rappel recomputed without them. Cancelled
     * policies of the same month are removed TOGETHER — excluding them one by
     * one would claw back the same tier drop once per policy.
     *
     * The refund is the FULL tier delta (not proportional to months): the
     * rappel is an emission bonus, and a first-year cancellation voids it
     * (regra confirmada com exemplo do Francisco: 2 apólices VH de fevereiro,
     * rappel 100€ do escalão 1.000 → devolve 100€).
     */
    public static function rappelRefundForCancelledPolicies($ownerUser, $cancelledPolicies, string $roleForSettings): float
    {
        $allowedSlugs = CommissionSetting::getRappelInsuranceSlugs($roleForSettings);
        $tiers = CommissionSetting::getRappelTiers($roleForSettings);
        if (empty($allowedSlugs) || empty($tiers)) {
            return 0.0;
        }

        $tierFor = function (float $api) use ($tiers): float {
            if ($api <= 0) {
                return 0.0;
            }
            return (float) (collect($tiers)->filter(fn ($value, $key) => $api >= $key)->max() ?? 0);
        };

        $eligible = collect($cancelledPolicies)->filter(
            fn ($p) => $p->start_date && $p->insuranceType && in_array($p->insuranceType->slug, $allowedSlugs, true)
        );
        if ($eligible->isEmpty()) {
            return 0.0;
        }

        $refund = 0.0;
        foreach ($eligible->groupBy(fn ($p) => Carbon::parse($p->start_date)->format('Y-m')) as $ym => $group) {
            [$year, $month] = array_map('intval', explode('-', $ym));
            $cancelledIds = $group->pluck('id')->all();

            // Every rappel-eligible policy the user emitted that month, as it
            // counted for the award: currently-active ones + the policies being
            // clawed back now. Policies cancelled in earlier cycles are out —
            // their rappel was (or should have been) clawed back back then.
            $emitted = $ownerUser->policies()
                ->whereYear('start_date', $year)
                ->whereMonth('start_date', $month)
                ->whereHas('insuranceType', fn ($q) => $q->whereIn('slug', $allowedSlugs))
                ->where(function ($q) use ($cancelledIds) {
                    $q->where(function ($active) {
                        $active->whereNull('cancellation_cycle_year')->whereNull('cancel_date');
                    })->orWhereIn('id', $cancelledIds);
                })
                ->with('insuranceType')
                ->get();

            $originalApi = 0.0;
            $cancelledApi = 0.0;
            foreach ($emitted as $p) {
                $api = (float) $p->totalApiAt(Carbon::parse($p->start_date));
                $originalApi += $api;
                if (in_array($p->id, $cancelledIds, true)) {
                    $cancelledApi += $api;
                }
            }

            $monthRefund = round($tierFor($originalApi) - $tierFor($originalApi - $cancelledApi), 2);
            if ($monthRefund > 0) {
                $refund += $monthRefund;
                Log::info("Rappel clawback {$ym}: original API {$originalApi} -> refund EUR {$monthRefund}");
            }
        }

        return $refund;
    }

    /**
     * Reactivation compensation (LF-150): the net first-year devolution still
     * owed back to a commission owner for each reactivated policy.
     *
     * LF-100262: the net owed is every prior 'C' minus every prior 'R', except
     *   - nothing when the latest status row (timeline order: effective_date,
     *     id) is 'active' — that is the import lifting a FALSE cancellation,
     *     which is not a recovery, even when an older real reactivation exists;
     *   - a 'C' clawed for a FALSE cancellation never counts: one dated (its
     *     cancel_date, else the commission month) inside a [cancelled, active]
     *     window of the timeline. Only those windows bound the sum: a C of an
     *     older REAL cycle whose 'R' was never emitted (no run fell inside the
     *     short active window) is still owed (review E of #540, MED-1);
     *   - a 'C' dated after the month of the latest 'reactivated' row belongs
     *     to a cycle not yet closed.
     * Net of all R, so the order of same-day reactivations does not matter.
     * Only months STRICTLY BEFORE the generation month are read: the converter
     * deletes-and-recreates the current month on every (re)generation, so the
     * recompute is idempotent — once an 'R' is emitted the net drops to zero.
     *
     * Returns [['policy' => Policy, 'net' => float], ...] for policies whose
     * net is > 0.
     *
     * @param  \Illuminate\Support\Collection|array  $reactivatedPolicies
     */
    public static function reversalsForReactivatedPolicies($commissionOwner, $reactivatedPolicies, int $month, int $year): array
    {
        $results = [];

        foreach ($reactivatedPolicies as $policy) {
            $timeline = PolicyStatusHistory::where('policy_id', $policy->id)
                ->orderBy('effective_date')
                ->orderBy('id')
                ->get()
                ->values();

            if ($timeline->isEmpty() || $timeline->last()->status === 'active') {
                continue;
            }

            $latestIndex = $timeline->keys()->filter(fn ($i) => $timeline[$i]->status === 'reactivated')->last();
            if ($latestIndex === null) {
                continue;
            }
            $upTo = $timeline[$latestIndex]->effective_date->copy()->endOfMonth();

            // [cancelled, active] windows: cancellations the import lifted as false.
            $falseWindows = [];
            $openCancel = null;
            foreach ($timeline as $row) {
                if ($row->status === 'cancelled') {
                    $openCancel = $row->effective_date->copy()->startOfDay();
                } elseif ($row->status === 'active') {
                    if ($openCancel !== null) {
                        $falseWindows[] = [$openCancel, $row->effective_date->copy()->endOfDay()];
                    }
                    $openCancel = null;
                } else {
                    $openCancel = null;
                }
            }

            $rows = fn (string $status) => CommissionPolicy::where('user_id', $commissionOwner->id)
                ->where('policy_number', $policy->number)
                ->where('status', $status)
                ->whereHas('commission', fn ($q) => self::scopePriorCommissionMonths($q, $month, $year))
                ->with('commission:id,month,year')
                ->get();

            $owedC = $rows('C')->filter(function ($row) use ($falseWindows, $upTo) {
                $date = $row->cancel_date
                    ? Carbon::parse($row->cancel_date)->startOfDay()
                    : Carbon::create((int) $row->commission->year, (int) $row->commission->month, 1);
                if ($date->gt($upTo)) {
                    return false;
                }
                foreach ($falseWindows as [$from, $to]) {
                    if ($date->betweenIncluded($from, $to)) {
                        return false;
                    }
                }

                return true;
            });
            if ($owedC->isEmpty()) {
                continue;
            }

            $priorC = (float) $owedC->sum('total_commission');
            $priorR = (float) $rows('R')->sum('total_commission');

            $net = round($priorC - $priorR, 2);
            if ($net > 0) {
                $results[] = ['policy' => $policy, 'net' => $net];
            }
        }

        return $results;
    }

    /** Constrain a Commission query to months strictly before ($month/$year). */
    private static function scopePriorCommissionMonths($query, int $month, int $year): void
    {
        $query->where(function ($q) use ($month, $year) {
            $q->where('year', '<', $year)
                ->orWhere(function ($q2) use ($month, $year) {
                    $q2->where('year', $year)->where('month', '<', $month);
                });
        });
    }

    /** Earliest paid receipt we have imported — memoised per request. */
    private static ?string $receiptCoverageStart = null;
    private static bool $receiptCoverageResolved = false;

    /**
     * Drop the memoised coverage boundary. Memoising is right for one
     * generation run but wrong across tests, which each build their own
     * receipt fixtures inside the same PHP process.
     */
    public static function forgetReceiptCoverage(): void
    {
        self::$receiptCoverageStart = null;
        self::$receiptCoverageResolved = false;
    }

    /**
     * LF-100099: $asOf é o fim do mês da comissão. Com ele, só contam os recibos
     * cobrados até essa data, e regenerar um mês fechado dá sempre o mesmo número
     * (sem ele, 07/189367 passava de 1 para 3 meses pagos à medida que chegavam
     * recibos novos). Reproduz o conteúdo da janela, não uma fotografia: um recibo
     * importado mais tarde mas cobrado dentro da janela conta, como deve.
     * Um recibo pago sem payment_date não pode provar que caiu na janela e fica de
     * fora (com aviso no log). Sem $asOf o comportamento antigo mantém-se.
     */
    public static function monthsPaidFromReceipts($policy, ?Carbon $asOf = null): ?int
    {
        // Receipt data is only authoritative for policies whose WHOLE life is
        // inside our RVS import coverage. For a policy older than the first
        // imported receipt, counting rows would UNDERSTATE the months paid
        // (early receipts predate the imports) and unfairly inflate the
        // clawback — those fall back to the date arithmetic, matching the
        // historically accepted numbers.
        if (! self::$receiptCoverageResolved) {
            self::$receiptCoverageStart = \App\Models\PolicyPayment::where('payment_status', 'paid')
                ->where('premium_total', '>', 0)
                ->min('payment_date');
            self::$receiptCoverageResolved = true;
        }
        if (! self::$receiptCoverageStart
            || ! $policy->start_date
            || Carbon::parse($policy->start_date)->lt(Carbon::parse(self::$receiptCoverageStart))) {
            return null;
        }

        if ($asOf) {
            $nullDatePaid = $policy->payments()
                ->where('payment_status', 'paid')
                ->where('premium_total', '>', 0)
                ->whereNull('payment_date')
                ->count();
            if ($nullDatePaid > 0) {
                Log::warning("monthsPaidFromReceipts: apólice {$policy->number} tem {$nullDatePaid} recibo(s) pago(s) sem payment_date — fora da contagem à data {$asOf->toDateString()}.");
            }
        }

        $paid = $policy->payments()
            ->where('payment_status', 'paid')
            ->where('premium_total', '>', 0)
            ->when($asOf, fn ($q) => $q->where('payment_date', '<=', $asOf))
            ->get(['period_from', 'period_to']);

        if ($paid->isEmpty()) {
            return null;
        }

        $months = 0;
        foreach ($paid as $receipt) {
            if ($receipt->period_from && $receipt->period_to) {
                $spanDays = abs($receipt->period_from->diffInDays($receipt->period_to));
                $months += max(1, (int) round($spanDays / 30));
            } else {
                $months += 1;
            }
        }

        return min(12, max(1, $months));
    }

    /**
     * Months of the first year the client actually completed on a cancelled
     * policy — the single definition every clawback path shares (consultant,
     * team director and the hierarchy roles above them). Real RVS receipts win;
     * date arithmetic is the fallback for policies predating the imports.
     *
     * The clawback is then `annual_commission × (12 - months) / 12`, so every
     * level of the cascade devolves the same FRACTION of what it received.
     * Hardcoding 12 here (as the hierarchy path used to) makes a manager return
     * a full year of commission for a policy the client paid 10 months of.
     */
    public static function monthsCompletedForCancellation($policy, ?Carbon $fallbackDate = null): int
    {
        // O fim do mês da comissão é também o corte dos recibos (LF-100099).
        $fromReceipts = self::monthsPaidFromReceipts($policy, $fallbackDate);
        if ($fromReceipts !== null) {
            return $fromReceipts;
        }

        // RVS imports can leave start_date NULL. The pre-existing arithmetic
        // floored at one collected month for those, and changing that here
        // would silently turn an 11/12 clawback into a full 12/12.
        if (! $policy->start_date) {
            return 1;
        }

        $startDate = Carbon::parse($policy->start_date);
        $cancelDate = $policy->cancel_date
            ? Carbon::parse($policy->cancel_date)
            : ($fallbackDate ?? Carbon::now());

        return min(12, max(1, (int) floor($startDate->diffInMonths($cancelDate))));
    }

    protected function getCommissionRatesForPolicy(Policy $policy, ?Carbon $at = null)
    {
        // For cancellation refunds, callers pass $policy->start_date so the
        // historical rate that was actually paid is the same rate refunded.
        // Active production falls through to $this->date (current period).
        $date = $at ?? $this->date;
        $rates = CommissionSetting::getInsuranceRates('global', $this->getCommissionRole(), $policy->insuranceType->slug, $date);

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
    }

    /**
     * @param  int|null  $originUserId  o subordinado direto cujo resumo é somado;
     *                                  entra na line_key de cada linha (LF-100428).
     */
    protected function computeInsuranceAmount($userCommissionSummary, $isCancelled = false, ?int $originUserId = null)
    {
        $totalCommission = 0;
        $totalAPI = 0;
        $totalCharged = 0;

        $teamMonth = $this->commissionsSummary->getTeam();
        $method = $isCancelled ? 'getCancelledPolicies' : 'getActivePolicies';

        foreach (['getPersonal', 'getTeam'] as $getter) {
            $policiesObj = $userCommissionSummary->$getter()->$method();
            foreach ($policiesObj as $policyObj) {
                $policy = $policyObj['policy'];
                $policyDate = $isCancelled && $policy->cancel_date
                    ? \Carbon\Carbon::parse($policy->cancel_date)
                    : $this->date;
                $policyAPI = $policy->totalApiAt($policyDate);
                // For cancellations refund at the rate paid at sale time, not
                // the current rate — otherwise a mid-year rate change shifts
                // the clawback away from what was originally received.
                $rateDate = $isCancelled && $policy->start_date
                    ? \Carbon\Carbon::parse($policy->start_date)
                    : null;
                $commissionRates = $this->getCommissionRatesForPolicy($policy, $rateDate);
                $apiAt = $policy->apiAt($policyDate);

                // A cancellation claws back only the months the client never
                // paid. The producer below already resolved that number (real
                // RVS receipts, date arithmetic as fallback) and carries it on
                // the row, so reuse it: the hierarchy must devolve the SAME
                // fraction its subordinate does, at its own rate.
                $monthsCompleted = $isCancelled
                    ? (int) ($policyObj['months_paid'] ?? 0)
                    : 0;
                if ($isCancelled && $monthsCompleted <= 0) {
                    $monthsCompleted = self::monthsCompletedForCancellation($policy, $this->date);
                }
                $monthsRemaining = $isCancelled ? max(0, 12 - $monthsCompleted) : 0;
                $proportionalFactor = $isCancelled ? $monthsRemaining / 12 : 1.0;

                $commission = $isCancelled
                    ? $policy->getTotalCommissionToReturnAt($policyDate, $commissionRates['base'], $commissionRates['complementary'], $monthsRemaining)
                    : $policy->getTotalCommissionAt($policyDate, $commissionRates['base'], $commissionRates['complementary']);

                $policySummary = [
                    'policy' => $policy,
                    'total_api' => $policyAPI,
                    'total_commission' => $commission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($policyDate),
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $commissionRates['base'],
                    'base_commission' => round($policy->getBaseCommissionAt($policyDate, $commissionRates['base']) * $proportionalFactor, 2),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($policyDate),
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $commissionRates['complementary'],
                    'complementary_commission' => round($policy->getComplementaryCommissionAt($policyDate, $commissionRates['complementary']) * $proportionalFactor, 2),
                    'months_paid' => $monthsCompleted,
                    // LF-100428: o caminho até esta linha (subordinado + pessoal/
                    // equipa, e o caminho que ele próprio trazia). A mesma apólice
                    // pode chegar duas vezes ao balde por caminhos diferentes; é
                    // isto que deixa a exclusão da DF voltar à SUA linha mesmo que
                    // a ordem mude ou que os valores coincidam.
                    'line_key' => self::routeLineKey($originUserId, $getter, $policyObj['line_key'] ?? null),
                ];

                if ($isCancelled) {
                    $teamMonth->addCancelledPolicy($policySummary);
                } else {
                    $teamMonth->addActivePolicy($policySummary);
                }

                $totalAPI += $policyAPI;
                $totalCommission += $commission;
                $totalCharged += $policy->getTotalChargedAmountAt($policyDate);
            }
        }

        return [$totalAPI, $totalCommission, $totalCharged];
    }

    /**
     * "u12:P" (pessoal do subordinado #12) ou "u12:T/u30:P" (a equipa do #12,
     * onde a linha veio do pessoal do #30). Nulo sem subordinado de origem.
     */
    private static function routeLineKey(?int $originUserId, string $getter, ?string $innerKey): ?string
    {
        if ($originUserId === null) {
            return $innerKey;
        }
        $key = 'u' . $originUserId . ':' . ($getter === 'getPersonal' ? 'P' : 'T');

        return $innerKey !== null && $innerKey !== '' ? $key . '/' . $innerKey : $key;
    }

    public function computeFundingAmount($userCommissionSummary) {

        $percentageToReceive = CommissionSetting::getFundingGlobalRate($this->getCommissionRole());

        $teamFunding = $this->commissionsSummary->getTeamFunding();
        $totalUserDeedAmount = 0.;
        $totalUserCommissionToReceive = 0.;


        foreach (['getPersonalFunding', 'getTeamFunding'] as $getter) {
            $fundingsObj = $userCommissionSummary->$getter()->getFundings();
            foreach($fundingsObj as $fundingObj) {
                $funding = $fundingObj['funding'];
                $commissionForFunding = round($funding->deed_amount * $percentageToReceive, 2);

                $totalUserDeedAmount += $funding->deed_amount;
                $totalUserCommissionToReceive = round($totalUserCommissionToReceive + $commissionForFunding, 2);

                $fundingSummary = [
                    'funding' => $funding,
                    'commission_rate' => $percentageToReceive,
                    'commission' => $commissionForFunding,
                ];
                $teamFunding->addFunding($fundingSummary);
            }
        }

        return [$totalUserDeedAmount, $totalUserCommissionToReceive];

    }

    /**
     * Calculate wallet for DDJ and higher roles.
     * Always shows wallet API value. If manually unlocked by CEO/FinancialDirector,
     * also calculates wallet commission using global rates.
     */
    protected function calculateWalletValue()
    {
        $allWalletPolicies = $this->user->policies()
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->with(['insuranceType', 'paymentSplitting'])
            ->get();

        $totalApi = $allWalletPolicies->sum(fn($p) => $p->totalApiAt($this->date));

        $personalWallet = $this->commissionsSummary->getPersonalWallet();
        $personalWallet->active_api = round($totalApi, 2);

        // If wallet is manually unlocked, calculate commission on renewal-month policies
        if ($this->user->wallet_unlocked || $this->user->wallet_force_unlocked) {
            $renewalPolicies = $allWalletPolicies->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay() ?? 1;
                return (int) \Carbon\Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

            $totalCommission = 0;
            $totalCharged = 0;

            foreach ($renewalPolicies as $policy) {
                $rates = $this->getWalletCommissionRatesForPolicy($policy);
                $baseRate = $rates['base'];
                $compRate = $rates['complementary'];
                $apiAt = $policy->apiAt($this->date);

                $commission = $policy->getWalletTotalCommissionAt($this->date, $baseRate, $compRate);
                $totalCommission += $commission;
                $totalCharged += $policy->getTotalChargedAmountAt($this->date);

                $personalWallet->addActivePolicy([
                    'policy' => $policy,
                    'total_api' => $policy->totalApiAt($this->date),
                    'total_commission' => $commission,
                    'charged_base_ammount' => $policy->getChargedBaseAmountAt($this->date),
                    'base_api' => $apiAt['base_api'],
                    'base_rate' => $baseRate,
                    'base_commission' => $policy->getWalletBaseCommissionAt($this->date, $baseRate),
                    'charged_complementary_ammount' => $policy->getChargedComplementaryAmountAt($this->date),
                    'complementary_api' => $apiAt['complementary_api'],
                    'complementary_rate' => $compRate,
                    'complementary_commission' => $policy->getWalletComplementaryCommissionAt($this->date, $compRate),
                ]);
            }

            $personalWallet->active_charged = $totalCharged;
            $personalWallet->commission_receivable = $totalCommission;
            Log::info("{$this->getCommissionRole()} {$this->user->name}: Wallet UNLOCKED — {$renewalPolicies->count()} policies, commission {$totalCommission}€");
        } else {
            Log::info("{$this->getCommissionRole()} {$this->user->name}: Wallet value {$totalApi}€ ({$allWalletPolicies->count()} policies, locked)");
        }
    }

    protected function getWalletCommissionRatesForPolicy(Policy $policy)
    {
        $rates = CommissionSetting::getInsuranceRates('wallet', $this->getCommissionRole(), $policy->insuranceType->slug, $this->date);

        // Fallback to Consultant rates if no role-specific wallet rates exist
        if ($rates['base_commission'] == 0 && $rates['complementary_commission'] == 0) {
            $rates = CommissionSetting::getInsuranceRates('wallet', 'Consultant', $policy->insuranceType->slug, $this->date);
        }

        return [
            'base' => $rates['base_commission'],
            'complementary' => $rates['complementary_commission'],
        ];
    }

    public function calculate()
    {
        $totalAPI = 0.;
        $totalActiveCharged = 0.;
        $totalCommissionToReceive = 0.;
        $totalAPICancelled = 0.;
        $totalCommissionToReturn = 0.;
        $totalCancelledCharged = 0.;

        $totalDeedAmount = 0.;
        $totalCommissionToReceiveFromFundings = 0.;

        // Calculate wallet value (always visible) + commission if manually unlocked
        $this->calculateWalletValue();

        // Visited-set seeded with the root, same shape as allSubordinatesAt() in
        // #208: a self-supervision or an A ↔ B cycle in the supervision data used
        // to recurse forever and hang the monthly close. Anyone met twice is
        // dirty data — skip them and say who, so someone can fix the links.
        if (empty($this->visitedUserIds)) {
            $this->visitedUserIds = [$this->user->id];
        }

        foreach ($this->user->subordinatesAt($this->date) as $subordinate) {
            if (in_array($subordinate->id, $this->visitedUserIds, true)) {
                Log::warning("Supervision cycle: user #{$this->user->id} has #{$subordinate->id} in their team at {$this->date->toDateString()}, already walked (#" . implode(', #', $this->visitedUserIds) . ") — skipped (LF-100119).");
                continue;
            }
            $this->visitedUserIds[] = $subordinate->id;

            $role = $subordinate->getRoleNames()->first();
            $commissionClasses = GenericCommissionMethods::getCommissionClasses();
            $commissionCalculator = new $commissionClasses[$role]($subordinate, $this->month, $this->year);
            if ($commissionCalculator instanceof self) {
                $commissionCalculator->visitedUserIds = &$this->visitedUserIds;
            } elseif ($commissionCalculator instanceof TeamDirectorCommission) {
                $commissionCalculator->excludeFromTeam($this->visitedUserIds);
            }
            $userCommissionSummary = $commissionCalculator->calculate();

            [$totalAPIUser, $totalCommissionToReceiveUser, $totalActiveChargedUser] = $this->computeInsuranceAmount($userCommissionSummary, false, (int) $subordinate->id);
            [$totalCancelledAPIUser, $totalCommissionToReturnUser, $totalCancelledChargedUser] = $this->computeInsuranceAmount($userCommissionSummary, true, (int) $subordinate->id);



            $totalAPI += $totalAPIUser;
            $totalCommissionToReceive += $totalCommissionToReceiveUser;
            $totalActiveCharged += $totalActiveChargedUser;

            $totalAPICancelled += $totalCancelledAPIUser;
            $totalCommissionToReturn += $totalCommissionToReturnUser;
            $totalCancelledCharged += $totalCancelledChargedUser;

            if ($this->getCommissionRole() === 'JuniorDistrictDirector') {
                [$totalUserDeedAmount, $totalUserCommissionToReceive] = $this->computeFundingAmount($userCommissionSummary);
                $totalDeedAmount += $totalUserDeedAmount;
                $totalCommissionToReceiveFromFundings += $totalUserCommissionToReceive;
            }
        }

        $teamMonth = $this->commissionsSummary->getTeam();
        $teamMonth->active_api = $totalAPI;
        $teamMonth->active_charged = $totalActiveCharged;
        $teamMonth->commission_receivable = $totalCommissionToReceive;

        $teamMonth->cancelled_api = $totalAPICancelled;
        $teamMonth->cancelled_charged = $totalCancelledCharged;
        $teamMonth->commission_refund = $totalCommissionToReturn;

        $teamFunding = $this->commissionsSummary->getTeamFunding();
        $teamFunding->commission_receivable = $totalCommissionToReceiveFromFundings;
        $teamFunding->total_deed_amount = $totalDeedAmount;

        $personalWallet = $this->commissionsSummary->getPersonalWallet();
        $walletCommission = $personalWallet->commission_receivable ?? 0;

        $grossCommission = round($totalCommissionToReceive - $totalCommissionToReturn + $teamFunding->commission_receivable + $walletCommission, 2);

        $this->commissionsSummary->total_api = round($totalAPI, 2);
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = round($teamMonth->commission_refund, 2);
        $this->commissionsSummary->total_charged = round($teamMonth->active_charged - $teamMonth->cancelled_charged, 2);
        Log::info("Comissão bruta: {$grossCommission}");

        if ($grossCommission >= 0) {
            $retentionFundCommission = self::computeRetentionFund($grossCommission, $this->user->id, $this->month, $this->year, $this->date);
            $finalCommission = round($grossCommission - $retentionFundCommission, 2);
            Log::info("Fundo de retenção (capped): {$retentionFundCommission}");
            Log::info("Comissão final do mês: {$finalCommission}");
            $this->commissionsSummary->retention_fund = $retentionFundCommission;

            if ($finalCommission <= 0.0) {
                $this->commissionsSummary->net_amount = $grossCommission;
            } else {
                $this->commissionsSummary->net_amount = $finalCommission;
            }
        } else {
            Log::info("Comissão final do mês (a devolver): {$grossCommission}");
            $this->commissionsSummary->net_amount = $grossCommission;
        }
        return $this->commissionsSummary;
    }
}
