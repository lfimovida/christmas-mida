<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An inbound WhatsApp message that could not be attached to a credit process
 * (LF-152 Phase 2) — the sender's phone matched no titular, or the message
 * type is unsupported. Kept so nothing a client sends is silently lost and so
 * the wamid stays reserved against Meta's webhook redeliveries.
 */
class WhatsAppUnmatchedMessage extends Model
{
    protected $table = 'whatsapp_unmatched_messages';

    protected $guarded = [];
}
