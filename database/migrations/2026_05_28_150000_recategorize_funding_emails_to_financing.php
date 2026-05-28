<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The RGPD + client-document email types are all specific to the financing
     * (crédito) flow, but were originally seeded under the generic "proposals"
     * category alongside insurance proposals. This realigns them with the
     * dedicated "financing" category so the admin email settings page groups
     * them where the user expects.
     */
    private const KEYS = [
        'rgpd_consent_request',
        'rgpd_consent_confirmed',
        'rgpd_consent_rejected',
        'rgpd_consent_expired',
        'funding_documents_request',
        'funding_documents_submitted',
        'funding_documents_approved',
        'funding_documents_rejected',
        'funding_documents_rejected_consultant',
        'new_funding_proposal',
    ];

    public function up(): void
    {
        DB::table('email_notification_types')
            ->whereIn('key', self::KEYS)
            ->update(['category' => 'financing', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('email_notification_types')
            ->whereIn('key', self::KEYS)
            ->update(['category' => 'proposals', 'updated_at' => now()]);
    }
};
