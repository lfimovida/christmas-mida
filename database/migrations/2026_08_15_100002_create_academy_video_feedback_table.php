<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feedback do formando por vídeo da Academia (Área do Formando).
 *
 * Classificação de 1 a 5 estrelas + comentário opcional, uma por
 * formando/vídeo (upsert). Não reutilizamos AcademyModuleEvaluation porque
 * essa tabela é a avaliação do formando PELO formador (notas de módulo) — o
 * sentido inverso deste feedback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_video_feedback')) {
            Schema::create('academy_video_feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('video_id')->constrained('academy_module_videos')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedTinyInteger('rating');
                $table->text('comment')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'video_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_video_feedback');
    }
};
