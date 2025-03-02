<?php

namespace App\Services\Commissions;

use App\Models\Policy;
use App\Models\User;
use App\Services\WalletUnlock\ConsultantWalletUnlock;
use App\Services\WalletUnlock\TeamDirectorWalletUnlock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Services\Commissions\CommissionSummary;


class TeamDirectorCommission implements CommissionInterface
{
    protected User $teamDirector;
    protected $month;
    protected $year;
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $teamDirector, $month, $year)
    {
        $this->teamDirector = $teamDirector;
        $this->month = $month;
        $this->year = $year;
        $this->date = GenericCommissionMethods::getDateForLastDayOfMonth($month, $year);
        $this->commissionsSummary = new CommissionSummary($month, $year);
    }

    private function getCommissionRatesForPolicy(Policy $policy)
    {
        $configFile = config("commissions.first_year_commissions.TeamDirector");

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
        $configFile = config("commissions.unlocked_wallet_commitions.TeamDirector");

        $commissionRates = $configFile ?? [];
        $commissionData = collect($commissionRates)
            ->first(fn($rate) => in_array($policy->insuranceType->slug, $rate['insurance_types_slugs']));

        return [
            'base' => $commissionData['base_commission'] ?? 0,
            'complementary' => $commissionData['complementary_commission'] ?? 0,
            'extra_base' => $commissionData['extra_base_commission'] ?? 0,
            'extra_complementary' => $commissionData['extra_complementary_commission'] ?? 0,
        ];
    }

    private function teamPolicies()
    {
        return Policy::whereIn('user_id', $this->teamDirector->subordinates()->pluck('id'))
            ->with('insuranceType', 'paymentSplitting', 'user')
            ->where('start_date', '>=', $this->teamDirector->team_unlock_start_date)
            ->where('start_date', '<=', $this->date);
    }

    public function calculateGlobalWalletAPI()
    {
        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->where(function ($query) {
                $query->whereNull('cancel_date')
                    ->orWhere('cancel_date', '>', $this->date);
            })
            ->get();

        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());
        return [$policies->count(), $totalApi];
    }

    public function calculateCancelledGlobalWalletAPI()
    {
        $policies = $this->teamPolicies()
            ->where('cancel_date', '<', $this->date)->get();

        if ($policies->isEmpty()) {
            return [0, 0];
        }
        $teamWallet = $this->commissionsSummary->getTeamWallet();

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
            $policySummary = ['policy' => $policy];
            $teamWallet->addCancelledPolicy($policySummary);
            $totalAPICancelled += $policy->totalAPI();
            $totalCancelledCharged += $policy->getTotalChargedAmount();
        }

        $teamWallet->cancelled_api = $totalAPICancelled;
        $teamWallet->cancelled_charged = $totalCancelledCharged;

        return [$policies->count(), $totalAPICancelled];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->teamDirector->team_wallet_unlocked) {
            return;
        }

        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = $policy->getSplittingFactorForMonthsToPay();
                return Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        if ($policies->isEmpty()) {
            return;
        }

        $teamWallet = $this->commissionsSummary->getTeamWallet();
        $totalBaseComplementaryToReceive = 0;
        $totalExtraToReceiveForLockedWallets = 0;
        $totalCommission = 0;
        $totalCharged = 0;
        $totalAPI = 0;

        foreach ($policies as $policy) {
            // Calculate base and complementary commission
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);
            $totalCharged += $policy->getTotalChargedAmount();


            $totalAPI += $policy->totalAPI();
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $extraBaseCommissionRate = $commissionRates['extra_base'];
            $extraComplementaryCommissionRate = $commissionRates['extra_complementary'];

            $consultantWalletIsNotUnlocked = !$policy->user->wallet_unlocked &&
                Carbon::parse($policy->start_date)->isBefore(Carbon::parse($policy->user->unlock_start_date));

            $totalBaseCommissionRate = $consultantWalletIsNotUnlocked ? $baseCommissionRate + $extraBaseCommissionRate : $baseCommissionRate;

            $totalComplementaryCommissionRate = $consultantWalletIsNotUnlocked ? $complementaryCommissionRate + $extraComplementaryCommissionRate : $complementaryCommissionRate;


            $commission = $policy->getWalletTotalCommission($totalBaseCommissionRate, $totalComplementaryCommissionRate);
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

            $teamWallet->addActivePolicy($policySummary);
        }

        $teamWallet->active_api = $totalAPI;
        $teamWallet->active_charged = $totalCharged;
        $teamWallet->commission_receivable = $totalCommission;

        return [$totalBaseComplementaryToReceive, $totalExtraToReceiveForLockedWallets];
    }


    public function calculateTotalToReceiveInMonth()
    {
        $policies = $this->teamPolicies()
            ->whereYear('start_date', $this->date->year)
            ->whereMonth('start_date', $this->date->month)
            ->where(function ($query) {
                $query->whereNull('cancel_date')->orWhere('cancel_date', '>', $this->date);
            })
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        $teamMonth = $this->commissionsSummary->getTeam();


        $allowedRappelSlugs = config("commissions.rappel.TeamDirector.insurance_types_slugs") ?? [];

        $totalCommission = 0;
        $totalAPIForRappel = 0;
        $totalAPI = 0;
        $totalActiveCharged = 0;
        Log::info("Team Active policies in month:");

        foreach ($policies as $policy) {
            $insuranceSlug = $policy->insuranceType->slug;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];

            $commission = $policy->getTotalCommission($baseCommissionRate, $complementaryCommissionRate);
            $totalCommission += $commission;
            $totalActiveCharged += $policy->getTotalChargedAmount();

            $policyAPI = $policy->totalAPI();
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

            $teamMonth->addActivePolicy($policySummary);
        }

        $rappelToReceive = $totalAPIForRappel > 0 ? $this->calculateRappel($totalAPIForRappel) : 0;

        $teamMonth->active_api = $totalAPI;
        $teamMonth->active_charged = $totalActiveCharged;
        $teamMonth->bonus_receivable = $rappelToReceive;
        $teamMonth->commission_receivable = $totalCommission + $rappelToReceive;

        return [$policies->count(), $totalAPI, $totalCommission + $rappelToReceive];
    }


    public function calculateRappel(float $totalApi)
    {
        if ($totalApi == 0) {
            return 0;
        }

        $rappelValues = config("commissions.rappel.TeamDirector.values") ?? [];

        if (empty($rappelValues)) {
            return 0;
        }

        return collect($rappelValues)
            ->filter(fn($value, $key) => $totalApi >= (float) $key)
            ->max() ?? 0;
    }


    public function calculateTotalCancelledInMonth()
    {
        $policies = $this->teamPolicies()
            ->whereNotNull('cancel_date')
            ->whereYear('cancel_date', $this->date->year)
            ->whereMonth('cancel_date', $this->date->month)
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) + 1 < 13', [$this->date])
            ->get();

        if ($policies->isEmpty()) {
            return [0, 0, 0];
        }

        $teamMonth = $this->commissionsSummary->getTeam();
        $totalCommissionToReturn = 0;
        $totalAPICancelled = 0;
        $totalCancelledCharged = 0;

        foreach ($policies as $policy) {
            $cancelledApi = $policy->totalAPI();
            $totalAPICancelled += $cancelledApi;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commissionToReturn = $policy->getTotalCommissionToReturn($baseCommissionRate, $complementaryCommissionRate, 12);
            $totalCommissionToReturn += $commissionToReturn;

            $totalCancelledCharged += $policy->getTotalChargedAmount();

            $policySummary = [
                'policy' => $policy,
                'total_api' => $cancelledApi,
                'total_commission' => $commissionToReturn,
                'charged_base_ammount' => $policy->getChargedBaseAmount(),
                'base_api' => $policy->base_api,
                'base_rate' => $baseCommissionRate,
                'base_commission' => $policy->getBaseCommissionToReturn($baseCommissionRate, 12),
                'charged_complementary_ammount' => $policy->getChargedComplementaryAmount(),
                'complementary_api' => $policy->complementary_api,
                'complementary_rate' => $complementaryCommissionRate,
                'complementary_commission' => $policy->getComplementaryCommissionToReturn($complementaryCommissionRate, 12),
            ];

            $teamMonth->addCancelledPolicy($policySummary);
        }

        $teamMonth->cancelled_api = $totalAPICancelled;
        $teamMonth->cancelled_charged = $totalCancelledCharged;
        $teamMonth->commission_refund = $totalCommissionToReturn;

        return [$policies->count(), $totalAPICancelled, $totalCommissionToReturn];
    }

    public function calculateTeamCommission()
    {
        foreach ($this->teamDirector->subordinates()->get() as $consultant) {

            $consultantWalletUnlockVerifier = new ConsultantWalletUnlock($consultant, $this->date);
            $consultantWalletUnlockVerifier->verify();
        }

        $walletUnlockVerifier = new TeamDirectorWalletUnlock($this->teamDirector, $this->date);
        $unlockResult = $walletUnlockVerifier->verify();


        $teamMonth = $this->commissionsSummary->getTeam();

        $this->calculateTotalToReceiveInMonth();
        $this->calculateTotalCancelledInMonth();
        Log::info("Total API Equipa no mês atual: {$teamMonth->active_api}");
        Log::info("Total apólices feitas pela equipa no mês atual: {$teamMonth->nrActivePolicies()}");

        Log::info("Total a receber sobre o API da equipa: {$teamMonth->commission_receivable}");


        Log::info("Total API Cancelado da equipa no mês atual: {$teamMonth->cancelled_api}");
        Log::info("Total apólices canceladas da equipa no mês atual: {$teamMonth->nrCancelledPolicies()}");

        Log::info("Comissao total de API da equipa a devolver: {$teamMonth->commission_refund}");


        $teamWallet = $this->commissionsSummary->getTeamWallet();
        [$totalGlobalWalletPolicies, $totalAPIGlobalWallet] = $this->calculateGlobalWalletAPI();

        $teamWallet->active_api = $totalAPIGlobalWallet;

        Log::info("Total carteira global da equipa em API: {$teamWallet->active_api}");
        Log::info("Total apólices da carteira global da equipa: " . $totalGlobalWalletPolicies);



        $this->calculateCancelledGlobalWalletAPI();
        Log::info("Total carteira global cancelado da equipa em API: {$teamWallet->cancelled_api}");
        Log::info("Total apólices canceladas da equipa da carteira global: " . $teamWallet->nrCancelledPolicies());


        $this->calculateTotalToReceiveFromWallet();

        Log::info("Total comissão a receber da carteira da equipa: {$teamWallet->commission_receivable}");

        $totalAPI = $teamMonth->active_api - $teamMonth->cancelled_api;

        $grossCommission = $teamMonth->commission_receivable - $teamMonth->commission_refund + $teamWallet->commission_receivable;

        $this->commissionsSummary->total_api = $totalAPI;
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = $teamMonth->commission_refund;
        $this->commissionsSummary->total_charged = $teamMonth->active_charged - $teamMonth->cancelled_charged;

        Log::info("Comissão bruta total de equipa: {$grossCommission}");

        if ($grossCommission >= 0) {
            $retentionFundCommission = $grossCommission * config('commissions.retention_fund_percentage');
            $finalCommission = $grossCommission - $retentionFundCommission;
            Log::info("Fundo de retenção (5%): {$retentionFundCommission}");
            Log::info("Comissão final do mês: {$finalCommission}");
            $this->commissionsSummary->retention_fund = $retentionFundCommission;

            if ($finalCommission < 0.0) {
                $this->commissionsSummary->net_amount = $finalCommission;
            } else {
                $this->commissionsSummary->net_amount = $finalCommission;
            }
        } else {
            Log::info("Comissão final do mês (a devolver): {$grossCommission}");
            $this->commissionsSummary->net_amount = $grossCommission;
        }

        /// Temporary
        $this->teamDirector->team_wallet_unlocked = $unlockResult['initialUnlockStatus'];
        $this->teamDirector->team_unlock_start_date = $unlockResult['initialUnlockStartDate'];
        $this->teamDirector->save();
    }

    public function computeTotalComission()
    {
        $teamMonth = $this->commissionsSummary->getTeam();
        $teamWallet = $this->commissionsSummary->getTeamWallet();

        Log::info("\n-----------------------------------------------------");
        Log::info("---- Comissao Total de DE {$this->teamDirector->id} ----");
        Log::info("-----------------------------------------------------");
        Log::info("Total API Equipa no mes atual: {$teamMonth->active_api}");
        Log::info("Total a receber de equipa no mês atual: {$teamMonth->commission_receivable}");
        Log::info("Total cancelados em API de equipa no mês atual: {$teamMonth->cancelled_api}");
        Log::info("Total a devolver em API de equipa no mês atual: {$teamMonth->commission_refund}");
        Log::info("Total da carteira global em API de pessoal {$teamWallet->active_api}");
        Log::info("Total de carteira a receber da equipa no mês atual: {$teamWallet->commission_receivable}");


        $personalMonth = $this->commissionsSummary->getPersonal();
        $personalWallet = $this->commissionsSummary->getPersonalWallet();

        Log::info("Total API pessoal no mes atual: {$personalMonth->active_api}");
        Log::info("Total a receber de pessoal no mês atual: {$personalMonth->commission_receivable}");
        Log::info("Total cancelados em API de pessoal no mês atual: {$personalMonth->cancelled_api}");
        Log::info("Total a devolver em API de pessoal no mês atual: {$personalMonth->commission_refund}");
        Log::info("Total da carteira global em API de pessoal {$personalWallet->active_api}");
        Log::info("Total de carteira a receber da pessoal no mês atual: {$personalWallet->commission_receivable}");


        $totalAPI = $personalMonth->active_api - $personalMonth->cancelled_api + $teamMonth->active_api - $teamMonth->cancelled_api;

        $grossPersonalCommission = $personalMonth->commission_receivable - $personalMonth->commission_refund + $personalWallet->commission_receivable;

        $grossTeamCommission = $teamMonth->commission_receivable - $teamMonth->commission_refund + $teamWallet->commission_receivable;
        $grossCommission = $grossPersonalCommission + $grossTeamCommission;


        $this->commissionsSummary->total_api = $totalAPI;
        $this->commissionsSummary->gross_commission = $grossCommission;
        $this->commissionsSummary->commission_refund_total = $personalMonth->commission_refund + $teamMonth->commission_refund;
        $this->commissionsSummary->total_charged = $personalMonth->active_charged - $personalMonth->cancelled_charged + $teamMonth->active_charged - $teamMonth->cancelled_charged;

        if ($grossCommission >= 0) {
            $retentionFundCommission = $grossCommission * config('commissions.retention_fund_percentage');
            $finalCommission = $grossCommission - $retentionFundCommission;
            Log::info("Fundo de retenção (5%): {$retentionFundCommission}");
            Log::info("Comissão final do mês: {$finalCommission}");
            $this->commissionsSummary->retention_fund = $retentionFundCommission;

            if ($finalCommission < 0.0) {
                $this->commissionsSummary->net_amount = $finalCommission;
            } else {
                $this->commissionsSummary->net_amount = $finalCommission;
            }
        } else {
            Log::info("Comissão final do mês (a devolver): {$grossCommission}");
            $this->commissionsSummary->net_amount = $grossCommission;
        }

        return $this->commissionsSummary;
    }

    public function calculate()
    {
        Log::info("\n--------------------------------------------------");

        $this->calculateTeamCommission();
        $consultantCommission = new ConsultantCommission($this->teamDirector, $this->month, $this->year);

        /// Compute commission as consultant
        $consultantResult = $consultantCommission->calculate();
        $this->commissionsSummary->setPersonal($consultantResult->getPersonal());
        $this->commissionsSummary->setPersonalWallet($consultantResult->getPersonalWallet());
        return $this->computeTotalComission();
    }
}
