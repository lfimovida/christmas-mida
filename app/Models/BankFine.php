<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A FINE PDF submitted to a specific bank for a given credit process (proposal).
 * Part of Gestão dos Bancos Mutuantes — Fase 3.
 *
 * A FINE also belongs to ONE rate scenario (LF-100181): a bank offering three
 * scenarios sends three FINEs. `scenario_type` is one of
 * SimulationScenarioType::keys(), or NULL when the scenario was never
 * identified (every row predating LF-100181, and extractions that found none).
 */
class BankFine extends Model
{
    protected $guarded = [];

    public function bank()
    {
        return $this->belongsTo(BankContact::class, 'bank_contact_id');
    }

    /**
     * Narrow a query to one FINE identity: the bank (by contact when there is
     * one, else by the free-text column name) plus the scenario. This is the
     * de-duplication key — `submitAnalysedFine` replaces exactly this set, and
     * nothing else.
     */
    public function scopeForBankAndScenario($query, ?BankContact $bank, ?string $bankName, ?string $scenarioType)
    {
        return $query
            ->when(
                $bank,
                fn ($q) => $q->where('bank_contact_id', $bank->id),
                fn ($q) => $q->whereNull('bank_contact_id')->where('bank_name', $bankName)
            )
            ->when(
                $scenarioType !== null,
                fn ($q) => $q->where('scenario_type', $scenarioType),
                fn ($q) => $q->whereNull('scenario_type')
            );
    }
}
