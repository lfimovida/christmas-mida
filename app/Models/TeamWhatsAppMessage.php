<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-100389 — uma mensagem da conversa WhatsApp de uma equipa (Seguros,
 * Imobiliário) com o cliente de uma apólice ou de um processo de imobiliário.
 * Fase 1: nada sai para a Meta; `status` = `simulated`. Ver a migração.
 */
class TeamWhatsAppMessage extends Model
{
    protected $table = 'team_whatsapp_messages';

    protected $fillable = [
        'team', 'subject_type', 'subject_id', 'direction', 'phone', 'team_phone',
        'body', 'status', 'user_id',
    ];

    protected $casts = [
        'subject_id' => 'integer',
        'user_id' => 'integer',
    ];

    public const STATUS_SIMULATED = 'simulated';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
