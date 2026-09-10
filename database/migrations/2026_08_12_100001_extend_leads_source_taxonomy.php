<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move `source` from the Phase-1 enum (site_simulador / imobiliario / manual /
 * indicacao) to the Adobe XD "Origem da Lead" taxonomy: pessoal / centro_lf /
 * microsite. "Resgatadas" is a state (resgatada_at), not a source, so it is not
 * stored here.
 *
 * The column becomes a plain VARCHAR (not an enum) so the taxonomy can evolve
 * without another ALTER, and existing rows are re-mapped in place so nothing is
 * orphaned (mapping mirrors Lead::LEGACY_SOURCE_MAP).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Widen the column first so the new values are accepted, then backfill.
        Schema::table('leads', function (Blueprint $table) {
            $table->string('source', 32)->default('pessoal')->change();
        });

        DB::table('leads')->where('source', 'site_simulador')->update(['source' => 'microsite']);
        DB::table('leads')->whereIn('source', ['imobiliario', 'manual', 'indicacao'])->update(['source' => 'pessoal']);

        // Anything unexpected collapses to the safe default.
        DB::table('leads')->whereNotIn('source', ['pessoal', 'centro_lf', 'microsite'])->update(['source' => 'pessoal']);
    }

    public function down(): void
    {
        // Best-effort reverse mapping before restoring the original enum.
        DB::table('leads')->where('source', 'microsite')->update(['source' => 'site_simulador']);
        DB::table('leads')->whereIn('source', ['pessoal', 'centro_lf'])->update(['source' => 'manual']);

        Schema::table('leads', function (Blueprint $table) {
            $table->enum('source', ['site_simulador', 'imobiliario', 'manual', 'indicacao'])
                ->default('manual')
                ->change();
        });
    }
};
