<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100428: o caminho que gerou a linha (ex.: "u12:P" = veio do resumo
     * pessoal do subordinado #12). Com a mesma apólice duas vezes no mesmo
     * balde, é isto que diz qual das linhas a DF excluiu quando o conversor
     * regenera o mês — a posição muda com a ordem e o valor pode coincidir.
     * Nulo nas linhas antigas e nas que só têm um caminho possível.
     */
    public function up(): void
    {
        Schema::table('commission_policies', function (Blueprint $table) {
            $table->string('line_key', 255)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('commission_policies', function (Blueprint $table) {
            $table->dropColumn('line_key');
        });
    }
};
