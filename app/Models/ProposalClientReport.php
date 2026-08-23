<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The free-text report the Gestora de Crédito writes for the client on a credit
 * process — one per proposal, saved as a draft and then sent by email.
 * Part of Gestão dos Bancos Mutuantes — Fase 3.
 */
class ProposalClientReport extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        // LF-100091: Mida's suggested report, generated from the GC-approved
        // simulation map. A separate column beside `body` — never over it.
        'ai_draft_generated_at' => 'datetime',
        'ai_draft_recommendation' => 'array',
    ];
}
