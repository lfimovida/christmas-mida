<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An inbound WhatsApp message that could not be attached to a credit process
 * (LF-152 Phase 2) — the sender's phone matched no titular, or the message
 * type is unsupported. Kept so nothing a client sends is silently lost and so
 * the wamid stays reserved against Meta's webhook redeliveries.
 *
 * RETENTION. This is the one table in the app that stores a message from
 * someone we have no relationship with: a phone number and, for text, whatever
 * he wrote — with no consent behind either. It is written by an endpoint
 * anybody on the internet can reach (through Meta) and nothing in the product
 * reads it back yet, so left alone it grows forever, silently, holding other
 * people's words. It is therefore time-bounded by `whatsapp:purge-unmatched`,
 * scheduled daily, which keeps `services.whatsapp.unmatched_retention_days`
 * (90 by default).
 *
 * The admin view that would let someone actually triage these rows — notice a
 * client writing in from a new number and fix the contact on his process — is
 * tracked separately as LF-1132. Until it exists, the retention window is what
 * keeps a write-only table honest.
 */
class WhatsAppUnmatchedMessage extends Model
{
    protected $table = 'whatsapp_unmatched_messages';

    protected $guarded = [];

    /**
     * Rows past the retention window — exactly what the purge deletes.
     *
     * @param  int|null  $days  Window in days; falls back to the configured default.
     */
    public function scopeBeyondRetention(Builder $query, ?int $days = null): Builder
    {
        $days = $days ?? (int) config('services.whatsapp.unmatched_retention_days', 90);

        return $query->where('created_at', '<', now()->subDays(max($days, 1)));
    }
}
