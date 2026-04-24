<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $type = DB::table('email_notification_types')
            ->where('key', 'new_insurance_proposal')
            ->first();

        if (!$type) {
            return;
        }

        $setting = DB::table('email_notification_settings')
            ->where('email_notification_type_id', $type->id)
            ->first();

        if (!$setting) {
            return;
        }

        $roles = json_decode($setting->recipient_roles, true) ?: [];

        if (!in_array('CreditManager', $roles, true)) {
            $roles[] = 'CreditManager';

            DB::table('email_notification_settings')
                ->where('id', $setting->id)
                ->update([
                    'recipient_roles' => json_encode(array_values($roles)),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        $type = DB::table('email_notification_types')
            ->where('key', 'new_insurance_proposal')
            ->first();

        if (!$type) {
            return;
        }

        $setting = DB::table('email_notification_settings')
            ->where('email_notification_type_id', $type->id)
            ->first();

        if (!$setting) {
            return;
        }

        $roles = json_decode($setting->recipient_roles, true) ?: [];
        $roles = array_values(array_filter($roles, fn ($r) => $r !== 'CreditManager'));

        DB::table('email_notification_settings')
            ->where('id', $setting->id)
            ->update([
                'recipient_roles' => json_encode($roles),
                'updated_at' => now(),
            ]);
    }
};
