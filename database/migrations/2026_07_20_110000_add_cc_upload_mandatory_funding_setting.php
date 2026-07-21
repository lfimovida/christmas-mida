<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Funding-specific CC toggle. The global "cc_upload_mandatory" also drives
     * insurance proposals, so funding gets its own flag. Default false — the CC
     * step is no longer mandatory when emitting a financing proposal.
     */
    public function up(): void
    {
        DB::table('general_settings')->updateOrInsert(
            ['key' => 'cc_upload_mandatory_funding'],
            [
                'value'       => 'false',
                'type'        => 'boolean',
                'description' => 'Define se o upload do CC é obrigatório na emissão de propostas de financiamento',
                'updated_at'  => now(),
                'created_at'  => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('general_settings')->where('key', 'cc_upload_mandatory_funding')->delete();
    }
};
