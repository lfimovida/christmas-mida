<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Fix the user_role_changed recipient config so the email actually reaches
     * someone. The send passes the affected User as the related model, so
     * user_related_field must be 'id' (not 'user_id', which a User doesn't have),
     * and 'mixed' so the OperationsDirector role is also honoured. Before this,
     * the type resolved 0 recipients — nobody got role-change emails.
     */
    public function up(): void
    {
        $typeId = DB::table('email_notification_types')->where('key', 'user_role_changed')->value('id');
        if ($typeId) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $typeId)
                ->update([
                    'recipient_type'     => 'mixed',
                    'user_related_field' => 'id',
                    'updated_at'         => now(),
                ]);
        }
    }

    public function down(): void
    {
        $typeId = DB::table('email_notification_types')->where('key', 'user_role_changed')->value('id');
        if ($typeId) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $typeId)
                ->update([
                    'recipient_type'     => 'user_related',
                    'user_related_field' => 'user_id',
                    'updated_at'         => now(),
                ]);
        }
    }
};
