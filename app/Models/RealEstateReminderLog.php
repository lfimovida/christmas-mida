<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registo de cada lembrete enviado ao proprietário (padrão ReminderLog):
 * o histórico do cartão «Gestão de Lembretes» e a idempotência do envio
 * automático (dedupe_key = processo + dia, em Lisboa).
 */
class RealEstateReminderLog extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public const KIND_AUTO = 'auto';
    public const KIND_MANUAL = 'manual';

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public static function dedupeKeyFor(RealEstateProcess $process, string $lisbonDate): string
    {
        return "re_owner_reminder:process:{$process->id}:day:{$lisbonDate}";
    }
}
