<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perguntas e Respostas por vídeo da Academia (Área do Formando).
 *
 * Uma linha com parent_id NULL é uma pergunta feita por um formando sobre o
 * vídeo; uma linha com parent_id é uma resposta (de um formador / Diretor da
 * Academia) a essa pergunta. As perguntas são visíveis a todos os formandos
 * que veem o vídeo — é um Q&A da formação, não é privado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_video_questions')) {
            Schema::create('academy_video_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('video_id')->constrained('academy_module_videos')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('academy_video_questions')->cascadeOnDelete();
                $table->text('body');
                $table->timestamps();

                $table->index(['video_id', 'parent_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_video_questions');
    }
};
