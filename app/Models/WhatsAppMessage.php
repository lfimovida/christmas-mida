<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single WhatsApp message tied to a credit process (LF-152 Phase 1).
 *
 * Written by WhatsAppService for every outbound template send. Delivery/read
 * status is reconciled asynchronously from Meta's status webhooks
 * (WhatsAppWebhookController). The process detail renders these as the
 * "WhatsApp enviados" panel — the WhatsApp analogue of ProposalEmailLog.
 *
 * A message can carry one file (LF-100371): the media_* columns describe it and
 * WhatsAppMediaService downloads, checks, serves and purges it.
 */
class WhatsAppMessage extends Model
{
    use HasFactory;

    /**
     * Explicit: Eloquent would derive "whats_app_messages" from the class name
     * (Str::snake splits the acronym), but the migration creates
     * "whatsapp_messages". Without this every query on the ledger 500s.
     */
    protected $table = 'whatsapp_messages';

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        // Ficheiro da mensagem (LF-100371, WhatsAppMediaService).
        'media_next_attempt_at' => 'datetime',
        'media_size' => 'integer',
        'media_attempts' => 'integer',
        'media_document_id' => 'integer',
        // LF-1465 — transcrição a pedido de uma nota de voz.
        'transcribed_at' => 'datetime',
        'transcription_started_at' => 'datetime',
    ];

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    public function accountHolder(): BelongsTo
    {
        return $this->belongsTo(AccountHolder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
