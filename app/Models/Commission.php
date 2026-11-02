<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Commission extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'user_id' => 'integer',
        'commission_status_id' => 'integer',
        'total_api' => 'float',
        'gross_commission' => 'float',
        'retention_fund' => 'float',
        // LF-1393 — gravada sem pagamento («recebe comissões» desligado).
        'payout_off' => 'boolean',
        'net_amount' => 'float',
        'commission_refund_total' => 'float',
        'total_charged' => 'float',
        'cancellation_debt_created' => 'float',
        'cancellation_debt_deducted' => 'float',
    ];

    /**
     * As linhas de um mês. LF-100433: é esta forma (year = ? AND month = ?)
     * que usa o índice commissions_year_month_index — o FOR UPDATE da geração
     * passa por aqui e o teste de locks também, para não divergirem.
     */
    public function scopeForMonth($query, int $year, int $month)
    {
        return $query->where('year', $year)->where('month', $month);
    }

    public function policies()
    {
        return $this->hasMany(CommissionPolicy::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function commissionInsuranceTotals()
    {
        return $this->hasMany(CommissionInsuranceTotal::class);
    }

    public function commissionFundingTotals()
    {
        return $this->hasMany(CommissionFundingTotal::class);
    }

    public function commissionFundings()
    {
        return $this->hasMany(CommissionFunding::class);
    }

    public function commissionStatus()
    {
        return $this->belongsTo(CommissionStatus::class);
    }

    /**
     * Get the receipt for this commission
     */
    public function receipt()
    {
        return $this->hasOne(CommissionReceipt::class);
    }

    public function adjustments()
    {
        return $this->hasMany(CommissionAdjustment::class);
    }

    public function commissionTeamOverrides()
    {
        return $this->hasMany(CommissionTeamOverride::class);
    }

    /**
     * Get the receipt document (through receipt relationship)
     */
    public function receiptDocument()
    {
        return $this->hasOneThrough(
            Document::class,
            CommissionReceipt::class,
            'commission_id', // Foreign key on commission_receipts table
            'id', // Foreign key on documents table
            'id', // Local key on commissions table
            'document_id' // Local key on commission_receipts table
        )->where('documents.document_type', 'commission_receipt');
    }

    /**
     * Check if this commission has a receipt
     */
    public function hasReceipt(): bool
    {
        return $this->receipt()->exists();
    }

    /**
     * Check if this commission is paid
     */
    public function isPaid(): bool
    {
        $paidStatus = CommissionStatus::where('slug', 'paid')->first();
        return $this->commission_status_id === $paidStatus?->id;
    }

    /**
     * LF-100574 — a line was excluded or restored after this commission was
     * generated, so the stored gross/net only follow at the next generation
     * (which recreates the commission). An exclusion re-applied by a
     * generation keeps its original, earlier excluded_at.
     */
    public function hasExclusionChangesSinceGeneration(): bool
    {
        if ($this->exclusions_restored_at !== null) {
            return true;
        }

        return $this->policies->contains(fn (CommissionPolicy $row) => $this->wasExcludedAfterGeneration($row));
    }

    /** The line was excluded when this commission was generated (re-applied by it). */
    public function wasExcludedAtGeneration(CommissionPolicy $row): bool
    {
        return $row->excluded_at !== null && ! $this->wasExcludedAfterGeneration($row);
    }

    private function wasExcludedAfterGeneration(CommissionPolicy $row): bool
    {
        return $row->excluded_at !== null && $this->created_at !== null
            && \Carbon\Carbon::parse($row->excluded_at)->gt($this->created_at);
    }

    /**
     * Calculate the active-only gross commission (matching PDF logic).
     * Sum of active policy commissions + fundings + royals + bonus receivable.
     * Requires: policies, commissionFundings, commissionFundingTotals, commissionInsuranceTotals to be loaded.
     */
    public function getActiveOnlyGrossCommission(): float
    {
        // A row the DF excluded is out of the stored gross/net already
        // (CommissionToDBConverter): counting it here showed a gross that
        // still paid the excluded policy, next to a net that did not.
        $activePoliciesCommission = $this->policies
            ->where('status', '!=', 'C')
            ->whereNull('excluded_at')
            ->whereNotNull('total_commission')
            ->sum('total_commission');

        $fundingsCommission = $this->commissionFundings->sum('commission');

        $royals = $this->commissionFundingTotals->sum('royal_receivable');

        $bonusReceivable = $this->commissionInsuranceTotals->sum('bonus_receivable');

        // CreditTeamManager management override (0 for every other role).
        // Use the eager-loaded collection when present, otherwise an explicit
        // aggregate query — never trigger a lazy load (disabled in dev).
        $teamOverride = $this->relationLoaded('commissionTeamOverrides')
            ? $this->commissionTeamOverrides->sum('override_amount')
            : $this->commissionTeamOverrides()->sum('override_amount');

        return round($activePoliciesCommission + $fundingsCommission + $royals + $bonusReceivable + $teamOverride, 2);
    }
}
