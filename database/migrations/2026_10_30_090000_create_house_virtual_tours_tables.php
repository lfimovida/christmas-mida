<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-1554 — visitas virtuais 360° de um imóvel.
     *
     * Uma casa tem várias visitas (nome, ordem, tipo, capa, publicada/oculta);
     * uma visita de panorama tem várias divisões, cada uma uma imagem
     * equirretangular. Os ficheiros vivem no disco das fotografias (privado,
     * HouseImage::DISK) e são servidos por HouseVirtualTourMediaController.
     */
    public function up(): void
    {
        Schema::create('house_virtual_tours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_id')->constrained('houses')->cascadeOnDelete();
            $table->string('name', 120);
            // panorama | external | model_3d (o último é da LF-1555, ainda não aceite)
            $table->string('type', 20);
            $table->string('external_url', 500)->nullable();
            $table->string('cover_path')->nullable();
            $table->string('disk', 20)->default('private');
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['house_id', 'order']);
        });

        Schema::create('house_virtual_tour_scenes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('house_virtual_tour_id')->constrained('house_virtual_tours')->cascadeOnDelete();
            $table->string('name', 120);
            // Só os tamanhos derivados: o original (até 40MB, com EXIF/GPS da
            // câmara) não é guardado. Ver HouseVirtualTourScene.
            $table->string('viewer_path');
            $table->string('thumb_path');
            $table->string('disk', 20)->default('private');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();

            $table->index(['house_virtual_tour_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('house_virtual_tour_scenes');
        Schema::dropIfExists('house_virtual_tours');
    }
};
