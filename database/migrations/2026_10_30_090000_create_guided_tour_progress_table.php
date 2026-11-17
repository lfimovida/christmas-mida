<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1553 — o progresso de cada pessoa nas visitas guiadas: uma linha por
 * (pessoa, visita), com a versão da visita que viu ou saltou. Quando a versão
 * da visita sobe (config/guided_tours.php), a visita de primeiro acesso volta
 * a abrir sozinha. Só identificadores e um estado: nenhum texto livre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guided_tour_progress')) {
            return;
        }

        Schema::create('guided_tour_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tour_key', 64);
            $table->unsignedInteger('version');
            // seen = chegou ao fim; skipped = «Saltar visita» ou Esc.
            $table->string('status', 16);
            $table->timestamps();

            $table->unique(['user_id', 'tour_key'], 'guided_tour_progress_user_tour_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guided_tour_progress');
    }
};
