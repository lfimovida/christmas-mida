<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Progresso do formando por vídeo de módulo da Academia.
 *
 * - reached_end: o formando viu o vídeo até ao fim (o player só desbloqueia o
 *   botão de conclusão quando isto é verdade; impede-se saltar para a frente).
 * - completed_at: quando o formando marcou o vídeo como concluído (null = ainda
 *   não concluído). Um módulo está concluído quando todos os seus vídeos têm
 *   completed_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_video_progress')) {
            Schema::create('academy_video_progress', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('video_id')->constrained('academy_module_videos')->cascadeOnDelete();
                $table->boolean('reached_end')->default(false);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'video_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_video_progress');
    }
};
