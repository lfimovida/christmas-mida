<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Evidence for the WhatsApp opt-in (LF-152 / LF-100045).
     *
     * `whatsapp_opt_in` shipped as a bare boolean a member of staff ticks on the
     * holder card. Every other consent in this application records how it came
     * to exist — `proposal_rgpd_consents` keeps signed_at, the signing IP and
     * the consultant, and renders a proof dialog from them — because Art. 7(1)
     * requires the controller to be able to DEMONSTRATE consent, not merely to
     * assert it. A lone boolean cannot answer "when, and who recorded it?", so a
     * dispute about a WhatsApp message had nothing to show.
     *
     * Nullable on purpose, with no backfill: rows ticked before this migration
     * genuinely have no evidence, and inventing a timestamp for them would be
     * worse than admitting the gap. The card reads a null as "sem registo".
     */
    public function up(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            if (!Schema::hasColumn('account_holders', 'whatsapp_opt_in_at')) {
                $table->timestamp('whatsapp_opt_in_at')->nullable()->after('whatsapp_opt_in');
            }
        });

        Schema::table('account_holders', function (Blueprint $table) {
            if (!Schema::hasColumn('account_holders', 'whatsapp_opt_in_by')) {
                // No foreign key: a consent record has to outlive the staff
                // account that took it, the same way proposal_rgpd_consents
                // keeps consultant_id through user churn.
                $table->unsignedBigInteger('whatsapp_opt_in_by')->nullable()->after('whatsapp_opt_in_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            foreach (['whatsapp_opt_in_at', 'whatsapp_opt_in_by'] as $column) {
                if (Schema::hasColumn('account_holders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
