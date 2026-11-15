<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1772 (fatia 2) — o consentimento do cliente para a Mida gravar as
 * reuniões de UM registo e fazer a ata. Pedido uma vez (André, 15/11); o
 * cliente dá-o ou retira-o na página pública /publico/gravacao/{token}.
 */
class TeamRecordingConsent extends Model
{
    protected $fillable = [
        'subject_type', 'subject_id', 'token', 'requested_at', 'accepted_at',
        'accepted_ip', 'accepted_user_agent', 'withdrawn_at',
    ];

    protected $hidden = ['token', 'accepted_ip', 'accepted_user_agent'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'requested_at' => 'datetime',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** Dado e não retirado. */
    public function isGiven(): bool
    {
        return $this->accepted_at !== null && $this->withdrawn_at === null;
    }
}
