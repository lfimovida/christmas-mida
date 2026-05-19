<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent: skip if already present (helps re-runs after dev resets).
        if (DB::table('general_settings')->where('key', 'commission_source')->exists()) {
            return;
        }

        DB::table('general_settings')->insert([
            'key'         => 'commission_source',
            'value'       => 'hybrid',
            'type'        => 'string',
            'description' => 'Fonte da geração de comissões: xls (legado), pdf (Extrato RVS), hybrid (PDF se enviado, senão xls).',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('general_settings')->where('key', 'commission_source')->delete();
    }
};
