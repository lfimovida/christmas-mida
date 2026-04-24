<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // new_insurance_proposal: remove CreditManager, add FinancialDirector
        $this->syncRoles('new_insurance_proposal', ['CreditManager'], ['FinancialDirector']);

        // new_funding_proposal: keep CreditManager, add FinancialDirector
        $this->syncRoles('new_funding_proposal', [], ['FinancialDirector']);
    }

    public function down(): void
    {
        // Revert: put CreditManager back on insurance, remove FinancialDirector from both
        $this->syncRoles('new_insurance_proposal', ['FinancialDirector'], ['CreditManager']);
        $this->syncRoles('new_funding_proposal', ['FinancialDirector'], []);
    }

    private function syncRoles(string $key, array $remove, array $add): void
    {
        $type = DB::table('email_notification_types')->where('key', $key)->first();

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

        if (!empty($remove)) {
            $roles = array_values(array_filter($roles, fn ($r) => !in_array($r, $remove, true)));
        }

        foreach ($add as $role) {
            if (!in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        DB::table('email_notification_settings')
            ->where('id', $setting->id)
            ->update([
                'recipient_roles' => json_encode(array_values($roles)),
                'updated_at' => now(),
            ]);
    }
};
