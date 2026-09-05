<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1131 — linha de auditoria de um apagamento de lead do simulador.
 *
 * Só escrita (pelo CreditSimulationLeadController); nunca guarda os dados
 * pessoais da lead apagada — ver a migração para o porquê.
 */
class CreditSimulationLeadDeletion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'lead_id',
        'lead_email_masked',
        'lead_created_at',
        'deleted_by',
        'deleted_by_name',
        'reason',
        'created_at',
    ];

    protected $casts = [
        'lead_id' => 'integer',
        'lead_created_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /**
     * Máscara do email: guarda o suficiente para cruzar com um pedido de
     * apagamento ("foi esta a lead que apaguei?") sem reter o contacto.
     * maria@example.com → m***a@example.com
     */
    public static function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return $email ? '***' : null;
        }

        [$local, $domain] = explode('@', $email, 2);

        if (mb_strlen($local) <= 2) {
            $maskedLocal = mb_substr($local, 0, 1) . '***';
        } else {
            $maskedLocal = mb_substr($local, 0, 1) . '***' . mb_substr($local, -1);
        }

        return $maskedLocal . '@' . $domain;
    }
}
