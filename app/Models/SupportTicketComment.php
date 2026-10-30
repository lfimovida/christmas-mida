<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-100391 — uma linha da conversa de um ticket: uma resposta (body) ou o
 * registo de uma mudança de estado (status_from → status_to), ou as duas.
 */
class SupportTicketComment extends Model
{
    protected $casts = ['mida_provenance' => 'array'];

    protected $fillable = [
        'support_ticket_id',
        'user_id',
        'body',
        'status_from',
        'status_to',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
