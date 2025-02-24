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
    protected Carbon $date;
    protected CommissionSummary $commissionsSummary;

    public function __construct(User $teamDirector, Carbon $date = null)
    {
        $this->teamDirector = $teamDirector;
        $this->date = $date ?? Carbon::now();
        $this->commissionsSummary = new CommissionSummary();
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

        $totalApi = $policies->sum(fn($policy) => $policy->totalAPI());
        return [$policies->count(), $totalApi];
    }

    public function calculateTotalToReceiveFromWallet()
    {
        if (!$this->teamDirector->team_wallet_unlocked) {
            return [0, 0];
        }

        $policies = $this->teamPolicies()
            ->whereNull('cancel_date')
            ->whereRaw('TIMESTAMPDIFF(MONTH, start_date, ?) >= 12', [$this->date])
            ->get()
            ->filter(function ($policy) {
                $splittingFactor = GenericCommissionMethods::getSplittingFactorForMonthsToPayFromPolicy($policy) ?? 1;
                return Carbon::parse($policy->start_date)->diffInMonths($this->date) % $splittingFactor === 0;
            });

        $totalBaseComplementaryToReceive = $policies->sum(function ($policy) {
            $splittingFactor = GenericCommissionMethods::getSplittingFactorForCommissionFromPolicy($policy) ?? 1;
            $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);

            return (($policy->base_api * $commissionRates['base']) +
                ($policy->complementary_api * $commissionRates['complementary'])) / $splittingFactor;
        });

        $totalExtraToReceiveForLockedWallets = $policies
            ->filter(
                fn($policy) =>
                !$policy->user->wallet_unlocked &&
                    Carbon::parse($policy->start_date)->isBefore(Carbon::parse($policy->user->unlock_start_date))
            )
            ->sum(function ($policy) {
                $splittingFactor = GenericCommissionMethods::getSplittingFactorForCommissionFromPolicy($policy) ?? 1;
                $commissionRates = $this->getWalletCommissionRatesForPolicy($policy);

                return (($policy->base_api * $commissionRates['extra_base']) +
                    ($policy->complementary_api * $commissionRates['extra_complementary'])) / $splittingFactor;
            });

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

        $teamMonth = $this->commissionsSummary->getTeam()->getDetail('month');


        $allowedRappelSlugs = config("commissions.rappel.TeamDirector.insurance_types_slugs") ?? [];

        $totalCommission = 0;
        $totalApiForRappel = 0;
        $totalAPI = 0;
        Log::info("Team Active policies in month:");

        foreach ($policies as $policy) {
            $insuranceSlug = $policy->insuranceType->slug;

            $commissionRates = $this->getCommissionRatesForPolicy($policy);
            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commission = ($policy->base_api * $baseCommissionRate) +
                ($policy->complementary_api * $complementaryCommissionRate);
            $totalCommission += $commission;

            $policyAPI = $policy->base_api + $policy->complementary_api;
            $totalAPI += $policyAPI;

            $currentAPIForRappel = 0;
            $allowedForRappel = in_array($insuranceSlug, $allowedRappelSlugs);
            if ($allowedForRappel) {
                $currentAPIForRappel = $policyAPI;
                $totalApiForRappel += $policyAPI;
            }

            Log::info("Policy {$policy->id} -> API : {$policyAPI}, Commission: {$commission}, Insurance type: {$policy->insuranceType->name}, Rappel Amount: {$currentAPIForRappel}");

            $policySummary = array_merge($policy->toArray(), [
                'base_rate' => $baseCommissionRate,
                'complementary_rate' => $complementaryCommissionRate,
                'commission' => $commission,
                'allowed_for_rappel' => $allowedForRappel
            ]);

            $teamMonth->addActivePolicy($policySummary);

        }

        $rappelToReceive = $totalApiForRappel > 0 ? $this->calculateRappel($totalApiForRappel) : 0;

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

        $teamMonth = $this->commissionsSummary->getTeam()->getDetail('month');


        $totalAPICancelled = $policies->sum(fn($policy) => $policy->base_api + $policy->complementary_api);

        $totalCancelledInMonth = $policies->sum(function ($policy) use ($teamMonth) {
            $commissionRates = $this->getCommissionRatesForPolicy($policy);

            $baseCommissionRate = $commissionRates['base'];
            $complementaryCommissionRate = $commissionRates['complementary'];
            $commissionToReturn = ($policy->base_api * $baseCommissionRate) + ($policy->complementary_api * $complementaryCommissionRate);


            $policySummary = array_merge($policy->toArray(), [
                'base_rate' => $baseCommissionRate,
                'complementary_rate' => $complementaryCommissionRate,
                'commission_to_return' => $commissionToReturn,
            ]);

            $teamMonth->addCancelledPolicy($policySummary);

            return $commissionToReturn;
        });

        return [$policies->count(), $totalAPICancelled, $totalCancelledInMonth];
    }

    public function calculateTeamCommission()
    {
        foreach ($this->teamDirector->subordinates()->get() as $consultant) {

            $consultantWalletUnlockVerifier = new ConsultantWalletUnlock($consultant, $this->date);
            $consultantWalletUnlockVerifier->verify();
        }


        $walletUnlockVerifier = new TeamDirectorWalletUnlock($this->teamDirector, $this->date);
        $unlockResult = $walletUnlockVerifier->verify();

        [$totalPoliciesMade, $totalAPIInMonth,  $totalCommissionToReceive] = $this->calculateTotalToReceiveInMonth();
        [$totalPoliciesCancelled, $totalAPICancelled, $totalCancelledInMonth] = $this->calculateTotalCancelledInMonth();
        Log::info("Total API Equipa no mês atual:" . $totalAPIInMonth);
        Log::info("Total apólices feitas pela equipa no mês atual: " . $totalPoliciesMade);

        Log::info("Total a receber sobre o API da equipa: " . $totalCommissionToReceive);
        Log::info("Total a devolver sobre o API da equipa: " . abs($totalCancelledInMonth));

        Log::info("Total API Cancelado da equipa no mês atual: " . $totalAPICancelled);
        Log::info("Total apólices canceladas da equipa no mês atual: " . $totalPoliciesCancelled);

        Log::info("Comissao total de API da equipa a devolver: " . $totalCancelledInMonth);

        [$totalGlobalWalletPolicies, $totalAPIGlobalWallet] = $this->calculateGlobalWalletAPI();

        Log::info("Total carteira global da equipa em API: " . $totalAPIGlobalWallet);
        Log::info("Total apólices da carteira global da equipa: " . $totalGlobalWalletPolicies);

        [$totalCancelledGlobalWalletPolicies, $totalCancelledGlobalWalletAPI] = $this->calculateCancelledGlobalWalletAPI();
        Log::info("Total carteira global cancelado em API: " . $totalCancelledGlobalWalletAPI);
        Log::info("Total apólices canceladas da carteira global: " . $totalCancelledGlobalWalletPolicies);


        [$totalBaseComplementaryToReceive, $totalExtraToReceive] = $this->calculateTotalToReceiveFromWallet();
        if ($totalBaseComplementaryToReceive > 0) {
            Log::info("Comissao a receber da carteira 1.5%: " . $totalBaseComplementaryToReceive);
        }
        $totalToReceiveFromWallet = $totalBaseComplementaryToReceive + $totalExtraToReceive;

        if ($totalExtraToReceive > 0) {
            Log::info("Comissao a receber da carteira 6%: " . $totalExtraToReceive);
        }

        $totalPayment = $totalCommissionToReceive - $totalCancelledInMonth + $totalBaseComplementaryToReceive + $totalExtraToReceive;

        if ($totalPayment >= 0) {
            $retentionFundCommission = $totalPayment * config('commissions.retention_fund_percentage');
            $finalCommission = $totalPayment - $retentionFundCommission;
            Log::info("Pagamento das comissões do mês - a receber " . $totalPayment);
            Log::info("Fundo retenção 5% do mês atual: " . $retentionFundCommission);

            $finalCommissionWithRetention = $totalPayment - $retentionFundCommission;
            Log::info("Comissao final do mês atual: " . $finalCommissionWithRetention);
        } else {
            $finalCommission = abs($totalPayment);
            Log::info("Final payment for the month - Amount to return: " . $finalCommission);
        }


        $this->teamDirector->team_wallet_unlocked = $unlockResult['initialUnlockStatus'] == 0 ? null : 1;
        $this->teamDirector->team_unlock_start_date = $unlockResult['initialUnlockStartDate'];
        $this->teamDirector->save();

        return [
            'totalAPIInMonth' => $totalAPIInMonth,
            'totalCommissionToReceiveInMonth' => $totalCommissionToReceive,
            'totalAPICancelledInMonth' => $totalAPICancelled,
            'totalCancelledInMonth' => $totalCancelledInMonth,
            'totalAPIGlobalWallet' => $totalAPIGlobalWallet,
            'totalToReceiveFromWallet' => $totalToReceiveFromWallet
        ];
    }

    public function computeTotalComission($teamComissionResult, $consultantCommissionResult)
    {
        $teamTotalAPIInMonth = $teamComissionResult['totalAPIInMonth'];
        $teamTotalCommissionToReceiveInMonth = $teamComissionResult['totalCommissionToReceiveInMonth'];
        $teamTotalAPICancelledInMonth = $teamComissionResult['totalAPICancelledInMonth'];
        $teamTotalCancelledInMonth = $teamComissionResult['totalCancelledInMonth'];
        $teamTotalAPIGlobalWallet = $teamComissionResult['totalAPIGlobalWallet'];
        $teamTotalToReceiveFromWallet = $teamComissionResult['totalToReceiveFromWallet'];


        Log::info("\n---- Comissao Total de DE ----");
        Log::info("Total API Equipa no mes atual: {$teamTotalAPIInMonth}");
        Log::info("Total a receber de equipa no mês atual: {$teamTotalCommissionToReceiveInMonth}");
        Log::info("Total cancelados em API de equipa no mês atual: {$teamTotalAPICancelledInMonth}");
        Log::info("Total a devolver em API de equipa no mês atual: {$teamTotalCancelledInMonth}");
        Log::info("Valor da carteira global em API de equipa: {$teamTotalAPIGlobalWallet}");
        Log::info("Total de carteira a receber da equipa no mês atual: {$teamTotalToReceiveFromWallet}");


        $consultantTotalAPIInMonth = $consultantCommissionResult['totalAPIInMonth'];
        $consultantTotalCommissionToReceiveInMonth = $consultantCommissionResult['totalCommissionToReceiveInMonth'];
        $consultantTotalAPICancelledInMonth = $consultantCommissionResult['totalAPICancelledInMonth'];
        $consultantTotalCancelledInMonth = $consultantCommissionResult['totalCancelledInMonth'];
        $consultantTotalAPIGlobalWallet = $consultantCommissionResult['totalAPIGlobalWallet'];
        $consultantTotalToReceiveFromWallet = $consultantCommissionResult['totalToReceiveFromWallet'];

        Log::info("Total API pessoal no mes atual: {$consultantTotalAPIInMonth}");
        Log::info("Total a receber de pessoal no mês atual: {$consultantTotalCommissionToReceiveInMonth}");
        Log::info("Total cancelados em API de pessoal no mês atual: {$consultantTotalAPICancelledInMonth}");
        Log::info("Total a devolver em API de pessoal no mês atual: {$consultantTotalCancelledInMonth}");
        Log::info("Valor da carteira global em API de pessoal {$consultantTotalAPIGlobalWallet}");
        Log::info("Total de carteira a receber da pessoal no mês atual: {$consultantTotalToReceiveFromWallet}");

        $totalPayment = $teamTotalCommissionToReceiveInMonth  - $teamTotalCancelledInMonth + $consultantTotalCommissionToReceiveInMonth - $consultantTotalCancelledInMonth + $teamTotalToReceiveFromWallet + $consultantTotalToReceiveFromWallet;

        if ($totalPayment >= 0) {
            $retentionFundCommission = $totalPayment * config('commissions.retention_fund_percentage');
            Log::info("Total commissao bruto DE no mes atual: {$totalPayment}");
            $finalCommission = $totalPayment - $retentionFundCommission;
            Log::info("Fundo de retenção (5%) no mês atual: " . $retentionFundCommission);
            Log::info("Total comissão líquida DE no mes atual: " . $finalCommission);
        } else {
            $finalCommission = abs($totalPayment);
            Log::info("Total comissão DE a devolver no mes atual: " . $finalCommission);
        }

        return [
            'totalAPIInMonth' => $teamTotalAPIInMonth + $consultantTotalAPIInMonth,
            'totalCommissionToReceiveInMonth' => $teamTotalCommissionToReceiveInMonth + $consultantTotalCommissionToReceiveInMonth,
            'totalAPICancelledInMonth' => $teamTotalAPICancelledInMonth + $consultantTotalAPICancelledInMonth,
            'totalCancelledInMonth' => $teamTotalCancelledInMonth + $consultantTotalCancelledInMonth,
            'commissionSummary' => $this->commissionsSummary
        ];
    }

    public function calculate()
    {
        Log::info("\n--------------------------------------------------");

        $teamComissionResult = $this->calculateTeamCommission();
        $consultantCommission = new ConsultantCommission($this->teamDirector, $this->date);
        $consultantResult = $consultantCommission->calculate();
        $this->commissionsSummary->setPersonal($consultantResult['commissionsSummary']->getPersonal());
        return $this->computeTotalComission($teamComissionResult, $consultantResult);
    }
}
