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
        if (! Schema::hasTable('academy_module_videos')) {
            Schema::create('academy_module_videos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('module_id')->constrained('academy_modules')->cascadeOnDelete();
                $table->string('titulo')->nullable();
                $table->string('path', 2048);
                $table->string('original_name')->nullable();
                $table->string('mime_type')->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->integer('ordem')->default(0);
                $table->timestamps();

                $table->index(['module_id', 'ordem']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_module_videos');
    }
};
