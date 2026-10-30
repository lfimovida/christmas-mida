<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1558 (revisão do #795) — quantas imagens válidas um pedido concluído
 * guardou. A quota e o teto contam isto, não o número pedido: pedir 4 e
 * receber 1 gasta 1. Vazio enquanto pendente (conta o pedido) e nos pedidos
 * anteriores a esta coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketing_studio_generations') || Schema::hasColumn('marketing_studio_generations', 'images_count')) {
            return;
        }

        Schema::table('marketing_studio_generations', function (Blueprint $table) {
            $table->unsignedTinyInteger('images_count')->nullable()->after('variations');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('marketing_studio_generations', 'images_count')) {
            Schema::table('marketing_studio_generations', function (Blueprint $table) {
                $table->dropColumn('images_count');
            });
        }
    }
};
