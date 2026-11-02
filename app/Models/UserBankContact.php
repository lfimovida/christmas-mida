<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1102 — o contacto habitual de UMA gestora para UM banco (a camada do meio
 * entre o processo e as predefinições da empresa). Só a própria o lê e escreve
 * na página Bancos Mutuantes; nos processos entra pela gestora atribuída
 * (credit_manager_id), via App\Support\BankContactLayers.
 */
class UserBankContact extends Model
{
    protected $guarded = [];

    protected $casts = [
        'horario' => 'array',
    ];
}
