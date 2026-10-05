<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1467 — «Novo cenário» na caixa de conflito da FINE.
 *
 * Um cenário do Mapa de Simulações é identificado pelo TIPO de taxa (os cinco
 * de LF-343) — por isso nunca houve dois cenários «Taxa mista» com FINEs
 * próprias. `scenario_key` é a identidade de um cenário EXTRA do mesmo tipo
 * (outro montante / finalidade), partilhada pelas linhas do mapa e pelas FINEs
 * que lá entram. NULL = o cenário de sempre desse tipo: todas as linhas
 * anteriores, sem nenhuma reescrita de dados.
 *
 * Chave estável, e não nome nem posição: o nome é editável e a posição muda
 * quando a GC apaga um separador.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['bank_fines', 'funding_simulation_maps'] as $table) {
            if (! Schema::hasColumn($table, 'scenario_key')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('scenario_key', 40)->nullable()->after('scenario_type');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['bank_fines', 'funding_simulation_maps'] as $table) {
            if (Schema::hasColumn($table, 'scenario_key')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('scenario_key');
                });
            }
        }
    }
};
