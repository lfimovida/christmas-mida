<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Granular marketing consent for the credit-process RGPD flow (LF-225
     * follow-on). Until now the "prova de consentimento" printed a fabricated
     * "Comunicações de Marketing: Não Autorizado" that the client was never
     * actually asked. André's decision: ASK for it and record the real answer.
     *
     * marketing_consent is a genuine Art. 7 record captured at signing time
     * alongside the client's ip/user-agent already stored on the consent row:
     *   - true  → client ticked the optional marketing box
     *   - false → client left it unticked (asked, declined)
     *   - null  → consent predates this feature (never asked) → proof must
     *             read "Não recolhido", NOT a fabricated value.
     */
    public function up(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            if (! Schema::hasColumn('proposal_rgpd_consents', 'marketing_consent')) {
                $table->boolean('marketing_consent')->nullable()->after('signed_user_agent');
            }
            if (! Schema::hasColumn('proposal_rgpd_consents', 'marketing_consent_at')) {
                $table->timestamp('marketing_consent_at')->nullable()->after('marketing_consent');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            foreach (['marketing_consent', 'marketing_consent_at'] as $col) {
                if (Schema::hasColumn('proposal_rgpd_consents', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
