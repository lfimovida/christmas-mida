<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Provenance for the WhatsApp opt-in (LF-152 / LF-100045).
     *
     * `whatsapp_opt_in_at`/`_by` (migration 2026_09_02_120000) answered "when,
     * and who recorded it?" for a consent that only staff could ever record.
     * The client can now grant it himself — on the public financing form and on
     * the RGPD signing page — so `_by` alone no longer identifies the act: a
     * null there is about to mean both "the client did it" and "a row from
     * before we kept evidence".
     *
     * The three columns below close that, and bring this consent up to the
     * standard `marketing_consents` already sets (see MarketingConsent::record):
     *   • _source  WHERE it was given, so the proof can say it in words and the
     *              RGPD page never tells a client "you authorised this" about
     *              something his consultant ticked for him;
     *   • _text    WHAT the person actually read. Kept verbatim because the
     *              wording will change and a constant in code would retro-edit
     *              every consent ever given — exactly what marketing_consents.
     *              consent_text exists to prevent;
     *   • _ip      the same third piece of evidence marketing keeps. Without it
     *              the public form would be the weakest of the three sources:
     *              the RGPD page has an IP on the sibling consent row, the staff
     *              card has an authenticated user, the public form had neither.
     *
     * Nullable, with no backfill, for the same reason the 02/09 migration gave:
     * rows predating this genuinely have no recorded source, wording or address,
     * and inventing them would be worse than admitting the gap. The holder card
     * reads the absence as "sem registo".
     */
    public function up(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            if (!Schema::hasColumn('account_holders', 'whatsapp_opt_in_source')) {
                // String and not an enum: adding a fourth origin should not cost
                // a schema migration. Values are the AccountHolder::WHATSAPP_SOURCE_* constants.
                $table->string('whatsapp_opt_in_source', 20)->nullable()->after('whatsapp_opt_in_by');
            }
        });

        Schema::table('account_holders', function (Blueprint $table) {
            if (!Schema::hasColumn('account_holders', 'whatsapp_opt_in_text')) {
                $table->text('whatsapp_opt_in_text')->nullable()->after('whatsapp_opt_in_source');
            }
        });

        Schema::table('account_holders', function (Blueprint $table) {
            if (!Schema::hasColumn('account_holders', 'whatsapp_opt_in_ip')) {
                // 45 characters: an IPv6 address with an embedded IPv4 suffix is
                // the longest form we can be handed.
                $table->string('whatsapp_opt_in_ip', 45)->nullable()->after('whatsapp_opt_in_text');
            }
        });
    }

    public function down(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            foreach (['whatsapp_opt_in_source', 'whatsapp_opt_in_text', 'whatsapp_opt_in_ip'] as $column) {
                if (Schema::hasColumn('account_holders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
