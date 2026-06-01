<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Enables the responsável hierárquico (direct supervisor of the process
     * consultant) on all internal process notifications, for both seguros and
     * financiamentos. Client-facing emails (RGPD / document requests) and
     * out-of-scope notifications (PDEADS, commissions, leads, system, academy)
     * are intentionally left disabled.
     */
    private const KEYS = [
        // Financiamentos
        'new_funding_proposal',
        'funding_stage_changed',
        'funding_cancelled',
        'funding_created',
        'funding_documents_submitted',
        'funding_documents_rejected_consultant',
        'rgpd_consent_expired',
        'process_note_added',
        // Seguros
        'new_insurance_proposal',
        'proposal_status_changed',
        'proposal_approved',
        'proposal_rejected',
        'policy_created',
        'policy_status_changed',
    ];

    public function up(): void
    {
        $this->setSupervisor(true);
    }

    public function down(): void
    {
        $this->setSupervisor(false);
    }

    private function setSupervisor(bool $value): void
    {
        $typeIds = DB::table('email_notification_types')
            ->whereIn('key', self::KEYS)
            ->pluck('id');

        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', $typeIds)
            ->update(['include_supervisor' => $value, 'updated_at' => now()]);
    }
};
