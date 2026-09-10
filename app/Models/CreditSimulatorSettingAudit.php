<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-264 (H-B) — uma alteração aos valores regulatórios do simulador.
 *
 * Segue o padrão da casa (App\Models\CommissionSettingAudit): uma linha por
 * gravação, com `created_at` e sem `updated_at` — um registo de histórico não
 * se edita.
 *
 * A diferença face às comissões é o GRANULADO: aqui guarda-se o CONJUNTO
 * inteiro de valores antes e depois, não uma linha de cada vez. Os valores do
 * simulador só fazem sentido juntos (uma tabela de IMT é sete escalões, e o
 * IMT e o Selo saem no mesmo número ao cliente), por isso o que interessa
 * reconstituir é "que tabela estava em vigor nesse dia", não "que célula
 * mudou". `changed_keys` diz o que mudou, para a lista se ler de relance.
 */
class CreditSimulatorSettingAudit extends Model
{
    protected $table = 'credit_simulator_setting_audits';

    public $timestamps = false;

    protected $fillable = [
        'changed_by',
        'changed_keys',
        'old_values',
        'new_values',
        'summary',
        'created_at',
    ];

    protected $casts = [
        'changed_keys' => 'array',
        'old_values' => 'json',
        'new_values' => 'json',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
