<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1493 — cartão de visita do agente (imagem ou PDF), em disco privado.
 * Só o caminho relativo (nome aleatório) fica na linha; o ficheiro é servido
 * por rota autenticada (BusinessCardController).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'business_card_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('business_card_path')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'business_card_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('business_card_path');
            });
        }
    }
};
