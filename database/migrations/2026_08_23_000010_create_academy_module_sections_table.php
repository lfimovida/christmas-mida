<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Secções de um módulo da Academia (LF-271 — rework "video-first").
 *
 * Um módulo passa a ter secções ORDENADAS; cada secção agrupa um ou mais
 * vídeos (ver `section_id` em academy_module_videos). Reflecte o layout do XD
 * "Área do Formando — Detalhe do Vídeo" (barra lateral "Conteúdo da Formação").
 *
 * Additiva e guardada — segura de correr em ambientes que já tenham a tabela.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_module_sections')) {
            Schema::create('academy_module_sections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('module_id')->constrained('academy_modules')->cascadeOnDelete();
                $table->string('titulo')->nullable();
                $table->integer('ordem')->default(0);
                $table->timestamps();

                $table->index(['module_id', 'ordem']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_module_sections');
    }
};
