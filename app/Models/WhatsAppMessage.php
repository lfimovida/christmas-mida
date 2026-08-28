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
 */
class WhatsAppMessage extends Model
{
    use HasFactory;

    // Eloquent derivaria "whats_app_messages"; a migração cria "whatsapp_messages".
    protected $table = 'whatsapp_messages';

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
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
