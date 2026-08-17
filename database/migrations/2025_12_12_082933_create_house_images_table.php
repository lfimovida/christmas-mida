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
        if (! Schema::hasTable('house_images')) {
            Schema::create('house_images', function (Blueprint $table) {
                $table->id();
                $table->foreignId('house_id')->constrained('houses')->cascadeOnDelete();
                $table->string('image_path');
                $table->integer('order')->default(0);
                $table->timestamps();
            
                $table->index(['house_id', 'order']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('house_images');
    }
};
