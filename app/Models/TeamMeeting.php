<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-1772 (fatia 2) — uma reunião marcada pela equipa no separador
 * «Comunicações» de uma apólice ou de um processo de imobiliário.
 * Ver a migração 2026_11_16_120000 e App\Services\TeamWhatsApp\TeamMeetings.
 */
class TeamMeeting extends Model
{
    protected $fillable = [
        'team', 'subject_type', 'subject_id', 'platform', 'join_url', 'starts_at',
        'with_mida', 'authority_version', 'created_by', 'invite_email', 'invite_email_status',
        'invite_whatsapp_message_id', 'mida_meeting_id', 'cancelled_at',
    ];

    protected $hidden = ['join_url'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'join_url' => 'encrypted',
            'starts_at' => 'datetime',
            'with_mida' => 'boolean',
            'created_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    public const EMAIL_SENT = 'sent';
    public const EMAIL_FAILED = 'failed';
    public const EMAIL_NO_ADDRESS = 'no_address';
    public const EMAIL_DISABLED = 'disabled';

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
