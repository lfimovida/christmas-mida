<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Observações (notas privadas) do formando por vídeo da Academia.
 *
 * Cada formando tem no máximo uma nota por vídeo (upsert). As notas são
 * estritamente privadas — só o próprio autor as vê; nem formadores nem outros
 * formandos têm acesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_video_notes')) {
            Schema::create('academy_video_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('video_id')->constrained('academy_module_videos')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->text('body');
                $table->timestamps();

                $table->unique(['user_id', 'video_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_video_notes');
    }
};
