<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "Desbloqueio de Carteira" screen only lists roles that have a row, so
 * JuniorDistrictDirector, NationalCoordinator and OperationsDirector were
 * invisible there and fell back to the hard-coded 20000 default nobody chose.
 *
 * These rows put the three roles on the screen. They are deliberately created
 * with no value: the threshold for each is a business decision the CEO makes
 * after the deploy. "0" is how "not set yet" is stored — an API threshold of
 * zero has no meaning (a wallet would unlock with no production at all), so
 * getWalletUnlockThreshold() reads it as unset and keeps the previous
 * behaviour until a real value is typed in.
 */
return new class extends Migration
{
    private const ROLES = [
        'JuniorDistrictDirector',
        'NationalCoordinator',
        'OperationsDirector',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::ROLES as $role) {
            $exists = DB::table('commission_settings')
                ->where('category', 'wallet_unlock')
                ->where('role', $role)
                ->where('setting_key', 'api_threshold')
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('commission_settings')->insert([
                'category'            => 'wallet_unlock',
                'role'                => $role,
                'user_id'             => null,
                'insurance_type_slug' => null,
                'setting_key'         => 'api_threshold',
                'setting_value'       => '0',
                'value_type'          => 'integer',
                'updated_by'          => null,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('commission_settings')
            ->where('category', 'wallet_unlock')
            ->where('setting_key', 'api_threshold')
            ->whereIn('role', self::ROLES)
            ->delete();
    }
};
