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
 * anybody on the internet can reach (through Meta), and before LF-1132
 * nothing in the product read it back, so left alone it grew forever,
 * silently, holding other people's words. It is therefore time-bounded by `whatsapp:purge-unmatched`,
 * scheduled daily, which keeps `services.whatsapp.unmatched_retention_days`
 * (90 by default).
 *
 * LF-1132: the credit-management view «WhatsApp por associar»
 * (WhatsAppUnmatchedController) reads these rows, with a counter in the account
 * menu. Associating moves the row to whatsapp_messages (the wamid goes with
 * it, so dedupe holds); discarding deletes it. The retention window still runs
 * underneath for whatever nobody triages.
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
