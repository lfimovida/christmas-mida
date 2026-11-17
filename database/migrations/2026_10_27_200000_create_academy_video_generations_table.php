<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100445 — pedidos à Mida para gerar o vídeo de um módulo a partir de um
 * guião. Cada pedido é uma VERSÃO: o guião fica guardado tal como foi pedido
 * (é a fonte do vídeo) e gerar outra vez cria uma linha nova, nunca reescreve.
 *
 * Sem chaves estrangeiras de propósito: o DEV (cópia de produção) tem tabelas
 * da Academia em MyISAM, onde o FK não existe e o cascade é um no-op. Quem lê
 * trata o módulo/vídeo em falta (whereHas / null).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academy_video_generations')) {
            return;
        }

        Schema::create('academy_video_generations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('module_id')->index();
            $table->unsignedBigInteger('section_id')->nullable();
            // Versão do vídeo DESTE título no módulo (1, 2, 3…).
            $table->unsignedInteger('version')->default(1);
            $table->string('titulo');
            $table->longText('script');
            // queued → generating → ready | failed
            $table->string('status', 20)->default('queued')->index();
            $table->char('callback_token_hash', 64)->nullable();
            $table->unsignedBigInteger('video_id')->nullable();
            $table->decimal('duration', 8, 2)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['module_id', 'titulo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_video_generations');
    }
};
