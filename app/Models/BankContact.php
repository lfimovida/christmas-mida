<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A "Banco Mutuante" (lending bank) managed by the Gestora de Crédito:
 * commercial-manager contact, business hours, preferred channel and current
 * rates. Reused across credit processes (simulation map / gestor responsável).
 */
class BankContact extends Model
{
    protected $guarded = [];

    protected $casts = [
        'horario' => 'array',
    ];

    public function rates()
    {
        return $this->hasMany(BankRate::class, 'bank_contact_id')->orderBy('order');
    }
}
