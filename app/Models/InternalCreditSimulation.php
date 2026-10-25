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

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
