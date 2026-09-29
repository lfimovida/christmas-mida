<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100380 — o nome da OFERTA a que uma FINE pertence, quando o mesmo banco
 * apresenta mais do que uma no mesmo cenário de taxa (ex.: CGD «aquisição» e
 * CGD «aquisição + obras», ambas em taxa mista). NULL = a oferta principal do
 * banco nesse cenário, que é o que todas as linhas anteriores são — por isso
 * não há nada para preencher. O valor é também o cabeçalho da coluna dessa
 * oferta no Mapa de Simulações.
 *
 * Só uma coluna nova, anulável, sem chave estrangeira nem índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (! Schema::hasColumn('bank_fines', 'offer_label')) {
                $table->string('offer_label', 120)->nullable()->after('scenario_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (Schema::hasColumn('bank_fines', 'offer_label')) {
                $table->dropColumn('offer_label');
            }
        });
    }
};
