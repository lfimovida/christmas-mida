<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1131 — linha de auditoria de uma atribuição de lead do simulador.
 *
 * Só escrita (pelo CreditSimulationLeadController) e lida no detalhe da lead.
 * Nunca guarda os dados pessoais do titular da lead — ver a migração para o
 * porquê.
 */
class CreditSimulationLeadAssignment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'lead_id',
        'from_user_id',
        'from_user_name',
        'to_user_id',
        'to_user_name',
        'assigned_by',
        'assigned_by_name',
        'created_at',
    ];

    protected $casts = [
        'lead_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Payload EXPLÍCITO para o detalhe — nunca `toArray()`, pela mesma razão
     * que o toAdminPayload da lead (LF-1130).
     */
    public function toAdminPayload(): array
    {
        return [
            'id' => $this->id,
            'from_user_name' => $this->from_user_name,
            'to_user_name' => $this->to_user_name,
            'assigned_by_name' => $this->assigned_by_name,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
