<?php

namespace App\Services\Commissions;

use App\Models\Funding;
use App\Models\Policy;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use App\Services\Commissions\GenericCommissionMethods;
use App\Services\Commissions\CommissionSummary;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ConsultantCommission implements CommissionInterface
{
    protected User $consultant;
    protected Carbon $date;
    protected $month;
    protected $year;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $consultant, $month, $year)
    {
        $this->consultant = $consultant;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    private function getCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.insurances.first_year_commissions.Consultant");
        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }

    private function getWalletCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.insurances.unlocked_wallet_commissions.Consultant");

        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
        ];
    }

    public function calculateTotalAPICanceledInMonth()
    {
        return $this->consultant->visiblePolicies($this->date)
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateTotalAPIInMonth(Carbon $data)
    {
        return $this->consultant->visiblePolicies($this->date)
            ->whereYear('start_date', $data->year)
            ->whereMonth('start_date', $data->month)
            ->where(function ($query) use ($data) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $data);
            })
            ->get()
            ->sum(fn($policy) => $policy->totalAPI());
    }

    public function calculateGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies($this->date)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();


        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());

        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletInAPI()
    {
        $policies = $this->consultant->visiblePolicies($this->date)->where('cancel_date', '<', $this->date)->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }
        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;

        foreach ($policies as $policy) {
            $policySummary = [
                'policy' => $policy,
                'total_api' => $policy->totalAPI(),
                'total_commission' => 0.,
                'charged_base_ammount' => $policy->getChargedBaseAmount(),
                'base_api' => $policy->base_api,
                'base_rate' => 0.,
                'base_commission' => 0.,
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                'complementary_api' => $policy->complementary_api,
                'complementary_rate' => 0.,
                'complementary_commission' => 0.,
            ];
            $personalWallet->addCancelledPolicy($policySummary);
            $totalAPICancelled += $policy->totalAPI();
            $totalCancelledCharged += $policy->getTotalChargedAmount();
        }

        $personalWallet->cancelled_api = $totalAPICancelled;
        $personalWallet->cancelled_charged = $totalCancelledCharged;


        return [$policies->count(), $totalAPICancelled];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->consultant->wallet_unlocked) {
            return 0;
        }

        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;


        $policies = $this->consultant->visiblePolicies($this->date)
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay() ?? 1;
                return Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        if ($policies->isEmpty()) {
            return;
        }

        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;

        foreach ($policies as $policy) {
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];

            $totalAPI += $policy->totalAPI();
            $totalCharged += $policy->getTotalChargedAmount();

            $commission = $policy->getWalletTotalCommission($baseCommissionRate, $complementaryCommissionRate);
            $totalCommission += $commission;

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policy->totalAPI(),
                'total_commission' => $commission,
                'charged_base_ammount' => $policy->getChargedBaseAmount(),
                'base_api' => $policy->base_api,
                'base_rate' => $baseCommissionRate,
                'base_commission' => $policy->getWalletBaseCommission($baseCommissionRate),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                'complementary_api' => $policy->complementary_api,
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => $policy->getWalletComplementaryCommission($complementaryCommissionRate),
            ];

            $personalWallet->addActivePolicy($policySummary);
        }

        $personalWallet->active_api = $totalAPI;
        $personalWallet->active_charged = $totalCharged;
        $personalWallet->commission_receivable = $totalCommission;
    }

    public function calculateTotalToReceiveInMonth()
    {
        $personalMonth = $this->commissionsSummary->getPersonal();

        $policies = $this->consultant->visiblePolicies($this->date)
            ->with('insuranceType')
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();


        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        $allowedRappelSlugs = config("commissions.insurances.rappel.Consultant.insurance_types_slugs") ?? [];

        $totalCommission = 0;
        $totalAPIForRappel = 0;
        $totalAPI = 0;
        $totalActiveCharged = 0;
        Log::info("Active policies in month:");

        foreach ($policies as $policy) {
            $insuranceSlug = $policy->insuranceType->slug;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];


            $commission = $policy->getTotalCommission($baseCommissionRate, $complementaryCommissionRate);
            $totalCommission += $commission;
            $totalActiveCharged += $policy->getTotalChargedAmount();


            $policyAPI = $policy->totalApi();
            $totalAPI += $policyAPI;

            $currentAPIForRappel = 0;
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $currentAPIForRappel = $policyAPI;
                $totalAPIForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->id} -> API : {$policyAPI}, Commission: {$commission}, Insurance type: {$policy->insuranceType->name}, Rappel Amount: {$currentAPIForRappel}");

            $policySummary = [
                'policy' => $policy,
                'total_api' => $policyAPI,
                'total_commission' => $commission,
                'charged_base_ammount' => $policy->getChargedBaseAmount(),
                'base_api' => floatval($policy->base_api),
                'base_rate' => $baseCommissionRate,
                'base_commission' => $policy->getBaseCommission($baseCommissionRate),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                'complementary_api' => floatval($policy->complementary_api),
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => $policy->getComplementaryCommission($complementaryCommissionRate),
            ];

            $personalMonth->addActivePolicy($policySummary);
        }

        $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;

        $personalMonth->active_api = $totalAPI;
        $personalMonth->active_charged = $totalActiveCharged;
        $personalMonth->bonus_receivable = $rappelToReceive;
        $personalMonth->commission_receivable = $totalCommission + $rappelToReceive;
    }


    public function calculateRappel(float $totalApi): float
    {
        if ($totalApi == 0) {
            return 0;
        }

        $rappelValues = config("commissions.insurances.rappel.Consultant.values") ?? [];

        if (empty($rappelValues)) {
            return 0;
        }

        return collect($rappelValues)
            ->filter(fn($value, $key) => $totalApi >= $key)
            ->max() ?? 0;
    }


    public function paidMonths(Carbon $startDate, Carbon $endData)
    {
        return (($endData->year - $startDate->year) * 12 + $endData->month - $startDate->month + 1);
    }

    public function totalProducedOnStartDate(Carbon $startDate)
    {
        return $this->calculateTotalAPIInMonth($startDate);
    }

    public function calculateTotalCancelledInMonth()
    {
        $rappelByYearMonth = [];
        $totalCommissionToReturn = 0;
        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;

        $personalMonth = $this->commissionsSummary->getPersonal();

        $policies = $this->consultant->visiblePolicies($this->date)
            ->whereNotNull('cancel_date')
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) + 1 < 13', [$this->date])
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        Log::info("Cancelled policies in month:");


        foreach ($policies as $policy) {
            $parsedStartDate = Carbon::parse($policy->start_date);
            $parsedCancelDate = Carbon::parse($policy->cancel_date);

            $paidMonths = $this->paidMonths($parsedStartDate, $parsedCancelDate);
            $cancelledApi = $policy->totalAPI();
            $totalAPICancelled += $cancelledApi;
            $monthsToPay = 12 - $paidMonths;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];

            $commissionToReturn = $policy->getTotalCommissionToReturn($baseCommissionRate, $complementaryCommissionRate, $monthsToPay);

            $totalCancelledCharged += $policy->getTotalChargedAmount();

            $totalProducedAtStartDate = $this->totalProducedOnStartDate($parsedStartDate);

            $keyStr = "{$parsedStartDate->year}-{$parsedStartDate->month}";
            if (!isset($rappelByYearMonth[$keyStr])) {
                $rappelByYearMonth[$keyStr] = [
                    'produced' => $totalProducedAtStartDate,
                    'cancelled' => $cancelledApi
                ];
            } else {
                $rappelByYearMonth[$keyStr]['cancelled'] += $cancelledApi;
            }

            Log::info("Policy {$policy->id} -> Cancelled API : {$cancelledApi}, Months to Return: {$monthsToPay},  Commission to return: {$commissionToReturn}");


            $policySummary = [
                'policy' => $policy,
                'total_api' => $cancelledApi,
                'total_commission' => $commissionToReturn,
                'charged_base_ammount' => $policy->getChargedBaseAmount(),
                'base_api' => $policy->base_api,
                'base_rate' => $baseCommissionRate,
                'base_commission' => $policy->getBaseCommissionToReturn($baseCommissionRate, $monthsToPay),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                'complementary_api' => $policy->complementary_api,
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => $policy->getComplementaryCommissionToReturn($complementaryCommissionRate, $monthsToPay),
                'months_paid' => $paidMonths
            ];
            $personalMonth->addCancelledPolicy($policySummary);

            $totalCommissionToReturn += $commissionToReturn;
        }

        $rappelAmountToReturn = 0;
        foreach ($rappelByYearMonth as $key => $value) {
            $producedRappel = $this->calculateRappel($value['produced']);
            $rappelAfterCancellation = $this->calculateRappel($value['produced'] - $value['cancelled']);
            $rappelAmountToReturn += $producedRappel - $rappelAfterCancellation;
        }

        $personalMonth->cancelled_api = $totalAPICancelled;
        $personalMonth->cancelled_charged = $totalCancelledCharged;
        $personalMonth->commission_refund = $rappelAmountToReturn + $totalCommissionToReturn;
        $personalMonth->bonus_refund = $rappelAmountToReturn;
    }

    public function calculateRoyal(float $totalDeedAmount): float
    {
        if ($totalDeedAmount == 0) {
            return 0;
        }

        $royalValues = config("commissions.fundings.royal.Consultant.values") ?? [];

        if (empty($royalValues)) {
            return 0;
        }

        return collect($royalValues)
            ->filter(fn($value, $key) => $totalDeedAmount >= $key)
            ->max() ?? 0;
    }

    public function calculateTotalToReceiveFromFundingsInMonth()
    {
        $configFile = config("commissions.fundings.royal.Consultant");

        $fundings = $this->consultant->fundings()
            ->whereYear('deed_date', $this->date->year)
            ->whereMonth('deed_date', $this->date->month)->get();

        if ($fundings->isEmpty()) {
            return;
        }
        $personalFunding = $this->commissionsSummary->getPersonalFunding();

        $totalAmountInFundings = $fundings->sum(fn($funding) => $funding->deed_amount);

        $percentageToReceive = $totalAmountInFundings <= $configFile['threshold'] ? $configFile['percentage_below'] : $configFile['percentage_qualified'];

        $totalCommissionToReceive = 0.;
        $totalDeedAmount = 0.;
        foreach ($fundings as $funding) {
            $commissionForFunding = $percentageToReceive * $funding->deed_amount;

            $totalDeedAmount += $funding->deed_amount;
            $totalCommissionToReceive += $commissionForFunding;

            $fundingSummary = [
                'funding' => $funding,
                'commission_rate' => $percentageToReceive,
                'commission' => $commissionForFunding,
            ];
            $personalFunding->addFunding($fundingSummary);
        }


        $needsRoyalCalculation = $percentageToReceive == $configFile['percentage_qualified'];
        $royalToReceive = $needsRoyalCalculation ? $this->calculateRoyal($totalAmountInFundings) : 0.;

        $personalFunding->commission_receivable = $totalCommissionToReceive + $royalToReceive;
        $personalFunding->total_deed_amount = $totalDeedAmount;
        $personalFunding->royal_receivable = $royalToReceive;
    }


    public function calculate()
    {
        $walletUnlockVerifier = new ConsultantWalletUnlock(
            $this->consultant,
            $this->month,
            $this->year
        );
        $unlockResult = $walletUnlockVerifier->verify();

        Log::info("\n--------------------------------------------------");
        $this->calculateTotalToReceiveInMonth();
        $this->calculateTotalCancelledInMonth();
        $this->calculateTotalToReceiveFromFundingsInMonth();


        $personalMonth = $this->commissionsSummary->getPersonal();

        Log::info("Total apólices criadas no mês: {$personalMonth->nrActivePolicies()}");
        Log::info("Total API no mês: {$personalMonth->active_api}");
        Log::info("Rappel a receber sobre o API no mês: {$personalMonth->bonus_receivable}");
        Log::info("Total comissão a receber mês {$personalMonth->commission_receivable}");
        Log::info("Total activo cobrado no mês: {$personalMonth->active_charged}");

        Log::info("Total apólices canceladas no mês: {$personalMonth->nrCancelledPolicies()}");
        Log::info("Total API cancelado mês: {$personalMonth->cancelled_api}");
        Log::info("Total cobrado de cancelados: {$personalMonth->cancelled_charged}");
        Log::info("Total comissão a devolver no mês: {$personalMonth->commission_refund}");


        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        [$totalPoliciesGlobalWallet, $totalAPIGlobalWallet] = $this->calculateGlobalWalletInAPI();
        $personalWallet->active_api = $totalAPIGlobalWallet;
        Log::info("Total carteira global in API: {$personalWallet->active_api}");
        Log::info("Total apólices na carteira global: {$totalPoliciesGlobalWallet}");
        $this->calculateCancelledGlobalWalletInAPI();

        Log::info("Total cancelado da carteira global em API: {$personalWallet->cancelled_api}");
        Log::info("Total apólices canceladas da carteira global: {$personalWallet->nrCancelledPolicies()}");

        $this->calculateTotalToReceiveFromWallet($this->date);

        Log::info("Total comissão a receber carteira: {$personalWallet->commission_receivable}");
        Log::info("Total cobrado da carteira: {$personalWallet->active_charged}");

        $totalAPI = $personalMonth->active_api;


        $personalFunding = $this->commissionsSummary->getPersonalFunding();

        $grossCommission = $personalMonth->commission_receivable - $personalMonth->commission_refund + $personalWallet->commission_receivable + $personalFunding->commission_receivable;

        $this->commissionsSummary->total_api = $totalAPI;
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = $personalMonth->commission_refund;
        $this->commissionsSummary->total_charged = $personalMonth->active_charged - $personalMonth->cancelled_charged;

        if ($grossCommission >= 0) {
            $retentionFundCommission = $grossCommission * config("commissions.retention_fund_percentage");
            $finalCommission = $grossCommission - $retentionFundCommission;
            Log::info("Fundo de retenção (5%): {$retentionFundCommission}");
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

        /// Temporary
        // $this->consultant->wallet_unlocked = $unlockResult['initialUnlockStatus'];
        // $this->consultant->unlock_start_date = $unlockResult['initialUnlockStartDate'];
        // $this->consultant->save();

        return $this->commissionsSummary;
    }
}
