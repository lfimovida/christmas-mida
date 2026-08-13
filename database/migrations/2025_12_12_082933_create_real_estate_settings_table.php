<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('real_estate_settings')) {
            Schema::create('real_estate_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('is_simplified_mode')->default(true);
                $table->text('hero_text')->default('O Grupo L&F é o teu aliado');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('real_estate_settings');
    }
};
