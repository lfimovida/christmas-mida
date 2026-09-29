<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100249 — leads captured from the public website without login (contact
 * form, financing form, simulators) belong to «Centro de Leads da L&F», not to
 * «Microsite», which is only the per-agent microsite (/consultor/{slug}).
 *
 * The per-agent microsite always sets the agent as owner, so an ownerless
 * «microsite» lead (or a legacy `site_simulador` one) can only have come from
 * the public site.
 *
 * down() moves back the ownerless, system-created Lead Centre leads — manual
 * Lead Centre leads always carry owner_id/created_by_id and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('leads')
            ->whereIn('source', ['microsite', 'site_simulador'])
            ->whereNull('owner_id')
            ->update(['source' => 'centro_lf']);
    }

    public function down(): void
    {
        DB::table('leads')
            ->where('source', 'centro_lf')
            ->whereNull('owner_id')
            ->whereNull('created_by_id')
            ->update(['source' => 'microsite']);
    }
};
