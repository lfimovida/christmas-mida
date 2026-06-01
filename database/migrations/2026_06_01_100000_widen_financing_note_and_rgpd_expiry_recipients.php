<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Widen the recipient list of two financing (crédito) notifications so they
     * follow the intended routing rule (consultor responsável + Gestora de
     * Crédito + CEO):
     *
     *  - process_note_added: previously only the CreditManager(s) were notified
     *    of a new process note. Now also notifies the CEO and the responsible
     *    consultant (creator_id). The note author is still excluded at dispatch
     *    time via excludeUserId.
     *
     *  - rgpd_consent_expired: previously CreditManager + creator. Adds the CEO.
     *
     * NOTE: the "responsável hierárquico" (supervisor) recipient is intentionally
     * NOT handled here — it is not configurable with the current recipient model
     * and requires a code change to EmailNotificationService.
     */
    private function typeId(string $key): ?int
    {
        return DB::table('email_notification_types')->where('key', $key)->value('id');
    }

    public function up(): void
    {
        if ($id = $this->typeId('process_note_added')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'mixed',
                    'recipient_roles' => json_encode(['CreditManager', 'CEO']),
                    'user_related_field' => 'creator_id',
                    'updated_at' => now(),
                ]);
        }

        if ($id = $this->typeId('rgpd_consent_expired')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'mixed',
                    'recipient_roles' => json_encode(['CreditManager', 'CEO']),
                    'user_related_field' => 'creator_id',
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        if ($id = $this->typeId('process_note_added')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'roles',
                    'recipient_roles' => json_encode(['CreditManager']),
                    'user_related_field' => null,
                    'updated_at' => now(),
                ]);
        }

        if ($id = $this->typeId('rgpd_consent_expired')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'mixed',
                    'recipient_roles' => json_encode(['CreditManager']),
                    'user_related_field' => 'creator_id',
                    'updated_at' => now(),
                ]);
        }
    }
};
