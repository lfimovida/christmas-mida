<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A FINE PDF submitted to a specific bank for a given credit process (proposal).
 * Part of Gestão dos Bancos Mutuantes — Fase 3.
 */
class BankFine extends Model
{
    protected $guarded = [];

    public function bank()
    {
        return $this->belongsTo(BankContact::class, 'bank_contact_id');
    }
}
