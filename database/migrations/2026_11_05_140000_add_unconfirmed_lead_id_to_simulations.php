<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100637 — a lead a que o contacto de uma simulação pública correspondeu sem
 * prova. O lead_id fica a null (os ecrãs da equipa não mudam); esta coluna guarda
 * o vínculo para a eliminação. Sem chave estrangeira: dev tem tabelas MyISAM, onde
 * a cascata não faz nada, e a eliminação apaga estas linhas em código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simulations', function (Blueprint $table) {
            $table->unsignedBigInteger('unconfirmed_lead_id')->nullable()->after('lead_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('simulations', function (Blueprint $table) {
            $table->dropColumn('unconfirmed_lead_id');
        });
    }
};
