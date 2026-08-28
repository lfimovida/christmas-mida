<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// LF-264 — lead capturado no simulador de crédito público antes de mostrar
// resultados. Auto-contido: sem FK para proposals (ver migration).
class CreditSimulationLead extends Model
{
    protected $fillable = [
        'name',
        'email',
        'phone',
        'data_consent',
        'privacy_consent',
        'marketing_consent',
        'loan_amount',
        'acquisition_value',
        'term_years',
        'birth_date_1',
        'birth_date_2',
    ];

    protected $casts = [
        'data_consent' => 'boolean',
        'privacy_consent' => 'boolean',
        'marketing_consent' => 'boolean',
        'loan_amount' => 'decimal:2',
        'acquisition_value' => 'decimal:2',
        'term_years' => 'integer',
        'birth_date_1' => 'date',
        'birth_date_2' => 'date',
    ];
}
