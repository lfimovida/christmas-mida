<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100307 — «este consultor já foi avisado de que esta apólice está em risco».
 * Ver AtRiskAlertService e a migração da tabela.
 */
class PolicyRiskAlert extends Model
{
    protected $guarded = [];

    protected $casts = [
        'notified_at' => 'datetime',
    ];
}
