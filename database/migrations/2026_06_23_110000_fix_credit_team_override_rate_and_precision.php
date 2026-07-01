<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Gestor(a) de Crédito override changed from "22,5% of the team's
 * commissions" to "0,225% of the team's total escriturado (funding deed_amount)".
 *
 * Two things to fix:
 *  1. override_rate decimal(15,4) cannot store 0.00225 (rounds to 0.0023) —
 *     widen to decimal(15,6).
 *  2. Convert the seeded setting value 0.225 (=22,5%) to 0.00225 (=0,225%).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE commission_team_overrides MODIFY override_rate DECIMAL(15,6) NOT NULL DEFAULT 0');

        DB::table('commission_settings')
            ->where('category', 'credit_team_override')
            ->where('role', 'CreditTeamManager')
            ->where('setting_value', '0.225')
            ->update(['setting_value' => '0.00225']);
    }

    public function down(): void
    {
        DB::table('commission_settings')
            ->where('category', 'credit_team_override')
            ->where('role', 'CreditTeamManager')
            ->where('setting_value', '0.00225')
            ->update(['setting_value' => '0.225']);

        DB::statement('ALTER TABLE commission_team_overrides MODIFY override_rate DECIMAL(15,4) NOT NULL DEFAULT 0');
    }
};
