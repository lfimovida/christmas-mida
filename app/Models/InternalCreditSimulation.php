<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1404 — uma simulação feita no simulador de crédito interno: só o resumo,
 * sem dados do cliente (ver a migração). Não cria lead.
 */
class InternalCreditSimulation extends Model
{
    protected $fillable = [
        'user_id',
        'financing_type',
        'loan_amount',
        'acquisition_value',
        'term_years',
        'holders',
    ];

    protected $casts = [
        'loan_amount' => 'decimal:2',
        'acquisition_value' => 'decimal:2',
        'term_years' => 'integer',
        'holders' => 'integer',
    ];

    /**
     * LF-1404 — as linhas que já passaram do prazo de retenção
     * (config('credit_simulator.internal_history_retention_months')). Como o
     * Lead::creditSimulatorRetentionDue(): sem prazo definido (null) devolve
     * VAZIO, para nenhuma rotina apagar o histórico por engano.
     */
    public function scopeRetentionDue($query, ?int $months = null)
    {
        $months = $months ?? config('credit_simulator.internal_history_retention_months');

        if (! $months || $months < 1) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('created_at', '<', now()->subMonths($months));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
