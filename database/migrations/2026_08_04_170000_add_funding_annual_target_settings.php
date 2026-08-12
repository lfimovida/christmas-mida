<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The annual funding target shown on the dashboard progress bar used to be the
 * literal 375000 repeated across five DashboardController methods — invisible
 * and impossible to change without a deploy.
 *
 * These rows move it into commission_settings, where CommissionSetting::
 * getFundingAnnualTarget() already looks for it and where the admin screen can
 * display it. The value is unchanged (375000), so behaviour stays the same;
 * only the ability to edit it is new.
 */
return new class extends Migration
{
    private const ROLES = [
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'NationalCoordinator',
        'OperationsDirector',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::ROLES as $role) {
            $exists = DB::table('commission_settings')
                ->where('category', 'funding_target')
                ->where('role', $role)
                ->where('setting_key', 'annual_amount')
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('commission_settings')->insert([
                'category'            => 'funding_target',
                'role'                => $role,
                'user_id'             => null,
                'insurance_type_slug' => null,
                'setting_key'         => 'annual_amount',
                'setting_value'       => '375000',
                'value_type'          => 'decimal',
                'updated_by'          => null,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('commission_settings')
            ->where('category', 'funding_target')
            ->where('setting_key', 'annual_amount')
            ->whereIn('role', self::ROLES)
            ->delete();
    }
};
