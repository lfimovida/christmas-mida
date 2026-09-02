<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-264 — uma linha de configuração do simulador de crédito (chave → valor
 * JSON). Ver App\Services\CreditSimulatorSettings para a leitura/escrita: este
 * modelo é deliberadamente burro.
 */
class CreditSimulatorSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected $casts = [
        // 'json' e não 'array': os valores tanto são tabelas como escalares
        // (booleanos, strings, null) e o cast 'array' obrigaria tudo a ser array.
        'value' => 'json',
    ];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
