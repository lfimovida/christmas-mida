<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Earlier local installs may still have the unused 2D background column.
        Schema::table('mida_visual_releases', function (Blueprint $table) {
            $table->json('scene_config')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mida_visual_releases', function (Blueprint $table) {
            $table->dropColumn('scene_config');
        });
    }
};
