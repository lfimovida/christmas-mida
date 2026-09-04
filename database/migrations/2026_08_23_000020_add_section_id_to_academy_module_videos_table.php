<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga cada vídeo de módulo a uma secção (LF-271). Nullable: vídeos sem secção
 * atribuída continuam a funcionar (aparecem numa secção implícita "Geral" no
 * frontend), por isso a coluna não parte dados existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academy_module_videos') && ! Schema::hasColumn('academy_module_videos', 'section_id')) {
            Schema::table('academy_module_videos', function (Blueprint $table) {
                $table->foreignId('section_id')
                    ->nullable()
                    ->after('module_id')
                    ->constrained('academy_module_sections')
                    ->nullOnDelete();
                $table->index(['section_id', 'ordem']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('academy_module_videos') && Schema::hasColumn('academy_module_videos', 'section_id')) {
            Schema::table('academy_module_videos', function (Blueprint $table) {
                // Drop FK + index defensively (name follows Laravel convention).
                try {
                    $table->dropForeign(['section_id']);
                } catch (\Throwable $e) {
                }
                try {
                    $table->dropIndex(['section_id', 'ordem']);
                } catch (\Throwable $e) {
                }
                $table->dropColumn('section_id');
            });
        }
    }
};
