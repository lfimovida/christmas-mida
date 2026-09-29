<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-152 — a WhatsApp consent only ever belonged to the 1st titular.
 *
 * The signing page offered the box to both titulares, and the staff card let
 * the team tick it on either. Neither could lead anywhere: of the eight
 * client-facing templates, only the RGPD request and its reminder are
 * addressed per titular, and both go out BEFORE any consent exists — so a 2nd
 * titular could authorise the channel and never be sent a single message. The
 * document request is deliberately a single one that covers both holders,
 * which his own card on the detail page says out loud.
 *
 * Consent collected for a purpose that does not exist is not a harmless extra
 * checkbox: it also told anyone reading the process that this titular was
 * reachable on WhatsApp, which he was not.
 *
 * So the rows go. Clearing the evidence columns along with the flag is the
 * same rule withdrawal already follows — a date and a stored sentence left
 * behind read as a permission that still stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('account_holders')
            ->where('first_holder', false)
            ->where(function ($q) {
                $q->where('whatsapp_opt_in', true)
                  ->orWhereNotNull('whatsapp_opt_in_at')
                  ->orWhereNotNull('whatsapp_opt_in_source');
            })
            ->update([
                'whatsapp_opt_in'        => false,
                'whatsapp_opt_in_at'     => null,
                'whatsapp_opt_in_by'     => null,
                'whatsapp_opt_in_source' => null,
                'whatsapp_opt_in_text'   => null,
                'whatsapp_opt_in_ip'     => null,
                'updated_at'             => now(),
            ]);
    }

    /**
     * Deliberately empty. The consents are gone and their evidence with them;
     * inventing rows back would be fabricating a record of an agreement.
     */
    public function down(): void
    {
    }
};
