<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Disables the responsável hierárquico on `policy_created`.
     *
     * A policy is created at the exact moment an insurance proposal is approved,
     * where `proposal_status_changed` and `proposal_approved` already notify the
     * consultant's supervisor. Keeping it on `policy_created` too would send the
     * supervisor a third email for the same event. `policy_status_changed`
     * (cancel/reactivate) keeps the supervisor, as that is a distinct event.
     */
    public function up(): void
    {
        $this->setSupervisor(false);
    }

    public function down(): void
    {
        $this->setSupervisor(true);
    }

    private function setSupervisor(bool $value): void
    {
        $typeId = DB::table('email_notification_types')->where('key', 'policy_created')->value('id');

        if ($typeId) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $typeId)
                ->update(['include_supervisor' => $value, 'updated_at' => now()]);
        }
    }
};
