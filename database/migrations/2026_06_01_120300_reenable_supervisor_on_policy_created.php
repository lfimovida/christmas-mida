<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Re-enables the responsável hierárquico on `policy_created`, superseding
     * migration 2026_06_01_120200.
     *
     * The policy creation is the tangible "negócio fechado" event: it carries
     * the policy number and premiums (base/complementary), which the proposal
     * approval notifications do not. That distinct information makes it a
     * legitimate — arguably the most relevant — moment to inform the consultant's
     * supervisor, so the option is kept on here.
     */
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
        $typeId = DB::table('email_notification_types')->where('key', 'policy_created')->value('id');

        if ($typeId) {
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $typeId)
                ->update(['include_supervisor' => $value, 'updated_at' => now()]);
        }
    }
};
