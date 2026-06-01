<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Fixes the recipient configuration of the two policy (seguros) notifications:
     *
     *  - policy_created: was configured with user_related_field = 'creator_id',
     *    but the `policies` table has no `creator_id` column — the responsible
     *    consultant is stored in `user_id`. As a result the consultant never
     *    received this notification. Switches the field to 'user_id'.
     *
     *  - policy_status_changed: this notification was never actually dispatched
     *    (no notification class / no caller). Now that PolicyController dispatches
     *    it on cancel/reactivate, align its recipients with the routing rule:
     *    consultor (user_id) + Admin (AdministrativeCoordinator) + CEO.
     *
     * The "responsável hierárquico" recipient is intentionally NOT handled here —
     * it requires a code change to EmailNotificationService (deferred).
     */
    private function typeId(string $key): ?int
    {
        return DB::table('email_notification_types')->where('key', $key)->value('id');
    }

    public function up(): void
    {
        if ($id = $this->typeId('policy_created')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'user_related_field' => 'user_id',
                    'updated_at' => now(),
                ]);
        }

        if ($id = $this->typeId('policy_status_changed')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'mixed',
                    'recipient_roles' => json_encode(['AdministrativeCoordinator', 'CEO']),
                    'user_related_field' => 'user_id',
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        if ($id = $this->typeId('policy_created')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'user_related_field' => 'creator_id',
                    'updated_at' => now(),
                ]);
        }

        if ($id = $this->typeId('policy_status_changed')) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $id)
                ->update([
                    'recipient_type' => 'user_related',
                    'recipient_roles' => json_encode([]),
                    'user_related_field' => 'user_id',
                    'updated_at' => now(),
                ]);
        }
    }
};
