<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1163 — proveniência da célula «Impostos de escritura (IMT + Selo)».
 *
 * O mapa passa a pré-preencher a célula com o cálculo do simulador de crédito
 * (CreditSimulatorService::deedTaxesBreakdown). `impostos_escritura_fonte`
 * diz de onde veio o valor: 'calculado_lf' quando é o nosso cálculo, vazio
 * quando foi escrito à mão (ou veio da FINE). É metadado, como
 * `seguro_vida_fonte`: o valor continua em `impostos_escritura`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('funding_simulation_maps', 'impostos_escritura_fonte')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->string('impostos_escritura_fonte', 32)->nullable()->after('impostos_escritura_proprio');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('funding_simulation_maps', 'impostos_escritura_fonte')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->dropColumn('impostos_escritura_fonte');
            });
        }
    }
};
