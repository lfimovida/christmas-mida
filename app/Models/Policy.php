<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Policy extends Model
{
    protected static function booted(): void
    {
        // LF-100389 — a conversa WhatsApp de uma apólice sem proposta vai com a
        // apólice (sem FK: o assunto é polimórfico e, no DEV, policies é MyISAM).
        // With a proposal the conversation is the proposal's and stays with it
        // (what was keyed on the policy moves to the proposal).
        static::deleted(function (Policy $policy) {
            \App\Services\WhatsAppLedgerCleanup::policy($policy);
            // LF-1773 — the log of emails to the client goes with the policy
            // (no FK: policies is MyISAM on dev/prod).
            InsuranceClientEmailLog::where('policy_id', $policy->id)->delete();
        });
    }

    use HasFactory;

    /**
     * LF-100389 (R3) — the values of current_payment_status (set by
     * refreshPaymentStatus and the imports) and how the team reads them. The
     * one list: the policy page gets the label from here.
     */
    public const PAYMENT_STATUS_LABELS = [
        'all_paid' => 'Tudo pago',
        'in_collection' => 'Em cobrança',
        'some_overdue' => 'Com recibos em atraso',
        'cancelled' => 'Cancelada',
    ];

    public function paymentStatusLabel(): ?string
    {
        $status = $this->current_payment_status;

        return $status === null ? null : (self::PAYMENT_STATUS_LABELS[$status] ?? $status);
    }

    protected $guarded = [];

    protected $casts = [
        'import_metadata' => 'array',
        'cancellation_cycle_year' => 'integer',
        'cancellation_cycle_month' => 'integer',
    ];

    public function insuranceType()
    {
        return $this->belongsTo(InsuranceType::class);
    }

    public function policyStatus()
    {
        return $this->belongsTo(PolicyStatus::class);
    }

    public function paymentSplitting()
    {
        return $this->belongsTo(PaymentSplitting::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function payments()
    {
        return $this->hasMany(PolicyPayment::class);
    }

    public function priceHistory()
    {
        return $this->hasMany(PolicyPriceHistory::class);
    }

    public function statusHistory()
    {
        return $this->hasMany(PolicyStatusHistory::class);
    }

    public function isActive()
    {
        return is_null($this->cancel_date);
    }

    /**
     * Check if policy has been reactivated
     */
    public function isReactivated(): bool
    {
        return (bool) $this->is_reactivated;
    }

    /**
     * Check if all payments for this policy are paid
     */
    public function hasAllPaymentsPaid(): bool
    {
        return $this->current_payment_status === 'all_paid';
    }

    /**
     * Update the payment status based on current payments
     */
    public function updatePaymentStatus(): void
    {
        $hasOverdue = $this->payments()->where('payment_status', 'overdue')->exists();
        $hasInCollection = $this->payments()->where('payment_status', 'in_collection')->exists();
        $hasCancelled = $this->payments()->where('payment_status', 'cancelled')->exists();
        $hasPendingCancellation = $this->payments()->where('payment_status', 'pending_cancellation')->exists();

        if ($hasCancelled) {
            $this->current_payment_status = 'cancelled';
        } elseif ($hasInCollection || $hasPendingCancellation) {
            $this->current_payment_status = 'in_collection';
        } elseif ($hasOverdue) {
            $this->current_payment_status = 'some_overdue';
        } else {
            $this->current_payment_status = 'all_paid';
        }

        $this->last_payment_update = now();
        $this->save();
    }

    /**
     * Get valor em carteira — all active non-cancelled policies count.
     * Client requirement: "for wallet we consider everything but annulled policies"
     */
    public function getValorCarteira(): float
    {
        return $this->totalApi();
    }

    /**
     * Get total paid commission amount from payments
     */
    public function getTotalPaidCommission(): float
    {
        return $this->payments()
            ->where('payment_status', 'paid')
            ->sum('commission_amount');
    }

    public function hasBeenActiveForMonths(int $months, Carbon $currentDate)
    {
        return $this->start_date->diffInMonths($currentDate) >= $months;
    }

    public function totalApi() : float
    {
        return $this->base_api + $this->complementary_api;
    }


    /**
     * @deprecated LF-100149 — sem chamadores fora deste modelo (verificado por
     * grep a app/, resources/, routes/, database/ e tests/ em 30/08/2026; o
     * código vivo usa sempre as variantes ...At($date)). NÃO é consciente da
     * data: usa sempre o fator CORRIGIDO. Se voltar a ser usado, migrar para
     * getChargedBaseAmountAt($date).
     */
    public function getChargedBaseAmount(): float
    {
        return $this->base_api / $this->getSplittingFactorForCommission();
    }

    /**
     * @deprecated LF-100149 — ver getChargedBaseAmount(). Usa o fator CORRIGIDO.
     */
    public function getChargedComplementaryAmount(): float
    {
        return $this->complementary_api / $this->getSplittingFactorForCommission();
    }


    public function getTotalChargedAmount(): float
    {
        return $this->getChargedBaseAmount() + $this->getChargedComplementaryAmount();
    }

    /// First Year commission
    public function getBaseCommission(float $baseCommissionRate): float
    {
        return ($this->base_api * $baseCommissionRate);
    }

    public function getComplementaryCommission(float $complementaryCommissionRate): float
    {
        return ($this->complementary_api * $complementaryCommissionRate);
    }

    public function getTotalCommission(float $baseCommissionRate, float $complementaryCommissionRate): float
    {
        return ($this->base_api * $baseCommissionRate + $this->complementary_api * $complementaryCommissionRate);
    }

    public function getBaseCommissionToReturn(float $baseCommissionRate, int $monthsToPay): float
    {
        /// Avoid numerical error
        if ($monthsToPay == 12) {
            return $this->base_api * $baseCommissionRate;
        }

        return ($this->base_api / 12) * $monthsToPay * $baseCommissionRate;
    }

    public function getComplementaryCommissionToReturn(float $complementaryCommissionRate, int $monthsToPay): float
    {
        /// Avoid numerical error
        if ($monthsToPay == 12) {
            return $this->complementary_api * $complementaryCommissionRate;
        }

        return ($this->complementary_api / 12) * $monthsToPay * $complementaryCommissionRate;
    }

    public function getTotalCommissionToReturn(float $baseCommissionRate, float $complementaryCommissionRate, int $monthsToPay): float
    {
        return $this->getBaseCommissionToReturn($baseCommissionRate, $monthsToPay) + $this->getComplementaryCommissionToReturn($complementaryCommissionRate, $monthsToPay);
    }

    /// Wallet

    /**
     * @deprecated LF-100149 — sem chamadores fora deste modelo (verificado em
     * 30/08/2026; o cálculo de comissões usa getWalletBaseCommissionAt($date)).
     * NÃO é consciente da data: usa sempre o fator CORRIGIDO.
     */
    public function getWalletBaseCommission(float $baseCommissionRate): float
    {
        return ($this->base_api * $baseCommissionRate) / $this->getSplittingFactorForCommission();
    }

    /**
     * @deprecated LF-100149 — ver getWalletBaseCommission(). Usa o fator CORRIGIDO.
     */
    public function getWalletComplementaryCommission(float $complementaryCommissionRate): float
    {
        return ($this->complementary_api * $complementaryCommissionRate) / $this->getSplittingFactorForCommission();
    }

    public function getWalletTotalCommission(float $baseCommissionRate, float $complementaryCommissionRate): float
    {
        return $this->getWalletBaseCommission($baseCommissionRate) + $this->getWalletComplementaryCommission($complementaryCommissionRate);
    }


    public function getSplittingFactorForMonthsToPay(): int
    {
        $factorsList = config("commissions.insurances.splitting_factor_for_months_to_pay");

        if (!$this->paymentSplitting) {
            return 1;
        }

        return $factorsList[$this->paymentSplitting->name] ?? 1;
    }

    /**
     * Número de prestações por ano usado como divisor das comissões (LF-100149).
     *
     * Consciente da data: até à data de corte
     * (commissions.insurances.splitting_factor_corrected_from) devolve a tabela
     * LEGADA, que está errada para Trimestral/Semestral, mas é preservada de
     * propósito para que a regeração de um mês já fechado reproduza exatamente
     * o que foi pago. A partir da data de corte devolve a tabela corrigida.
     *
     * $date é a data do mês de comissões a que o cálculo respeita. Todos os
     * chamadores em App\Services\Commissions passam ou $this->date (último dia
     * do mês gerado) ou uma data contida nesse mês (data de início/anulação da
     * apólice, filtradas para o próprio mês), ou — no caso da recuperação de
     * meses em falta — a data do mês em falta, que é precisamente a época que
     * se pretende reproduzir.
     *
     * $date null devolve sempre a tabela CORRIGIDA (comportamento seguro).
     */
    public function getSplittingFactorForCommission(?Carbon $date = null): int
    {
        if (!$this->paymentSplitting) {
            return 1;
        }

        $cutover = self::splittingFactorCutover();

        $useLegacy = $date !== null && $cutover !== null && $date->lt($cutover);

        $factorsList = $useLegacy
            ? config('commissions.insurances.splitting_factor_for_comission_legacy')
            : config('commissions.insurances.splitting_factor_for_comission');

        return $factorsList[$this->paymentSplitting->name] ?? 1;
    }

    /**
     * Data de corte do fator de fracionamento (início do dia).
     *
     * Deliberadamente NÃO memorizada: um valor em cache estático ignoraria
     * silenciosamente qualquer config() alterada em runtime — uma armadilha
     * para quem escreva testes futuros sobre código de dinheiro. O custo é
     * desprezável face ao resto da geração de comissões.
     *
     * Devolve null se não estiver configurada, caso em que se usa sempre a
     * tabela corrigida.
     */
    private static function splittingFactorCutover(): ?Carbon
    {
        $configured = config('commissions.insurances.splitting_factor_corrected_from');

        return $configured === null ? null : Carbon::parse($configured)->startOfDay();
    }

    // -------------------------------------------------------
    // Date-aware API price methods (use PolicyPriceHistory)
    // Falls back to current base_api / complementary_api when no history exists.
    // -------------------------------------------------------

    public function apiAt(Carbon $date): array
    {
        // Use loaded collection to avoid N+1 when priceHistory is eager-loaded
        if ($this->relationLoaded('priceHistory')) {
            $history = $this->priceHistory
                ->filter(fn($h) => $h->effective_date->lte($date))
                ->sortByDesc('effective_date')
                ->first();
        } else {
            $history = PolicyPriceHistory::priceAt($this->id, $date);
        }

        return [
            'base_api'          => $history ? (float) $history->base_api          : (float) $this->base_api,
            'complementary_api' => $history ? (float) $history->complementary_api : (float) $this->complementary_api,
        ];
    }

    public function totalApiAt(Carbon $date): float
    {
        $api = $this->apiAt($date);
        return $api['base_api'] + $api['complementary_api'];
    }

    public function getChargedBaseAmountAt(Carbon $date): float
    {
        return $this->apiAt($date)['base_api'] / $this->getSplittingFactorForCommission($date);
    }

    public function getChargedComplementaryAmountAt(Carbon $date): float
    {
        return $this->apiAt($date)['complementary_api'] / $this->getSplittingFactorForCommission($date);
    }

    public function getTotalChargedAmountAt(Carbon $date): float
    {
        return $this->getChargedBaseAmountAt($date) + $this->getChargedComplementaryAmountAt($date);
    }

    public function getBaseCommissionAt(Carbon $date, float $baseRate): float
    {
        return $this->apiAt($date)['base_api'] * $baseRate;
    }

    public function getComplementaryCommissionAt(Carbon $date, float $compRate): float
    {
        return $this->apiAt($date)['complementary_api'] * $compRate;
    }

    public function getTotalCommissionAt(Carbon $date, float $baseRate, float $compRate): float
    {
        $api = $this->apiAt($date);
        return ($api['base_api'] * $baseRate) + ($api['complementary_api'] * $compRate);
    }

    public function getWalletBaseCommissionAt(Carbon $date, float $baseRate): float
    {
        return $this->getChargedBaseAmountAt($date) * $baseRate;
    }

    public function getWalletComplementaryCommissionAt(Carbon $date, float $compRate): float
    {
        return $this->getChargedComplementaryAmountAt($date) * $compRate;
    }

    public function getWalletTotalCommissionAt(Carbon $date, float $baseRate, float $compRate): float
    {
        return $this->getWalletBaseCommissionAt($date, $baseRate) + $this->getWalletComplementaryCommissionAt($date, $compRate);
    }

    public function getTotalCommissionToReturnAt(Carbon $date, float $baseRate, float $compRate, int $monthsToPay): float
    {
        $api = $this->apiAt($date);
        $baseReturn = ($monthsToPay === 12)
            ? $api['base_api'] * $baseRate
            : ($api['base_api'] / 12) * $monthsToPay * $baseRate;
        $compReturn = ($monthsToPay === 12)
            ? $api['complementary_api'] * $compRate
            : ($api['complementary_api'] / 12) * $monthsToPay * $compRate;
        return $baseReturn + $compReturn;
    }

}
