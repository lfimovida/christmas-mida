<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Screenshots / images uploaded for an article. Stored on the public
        // disk; image_path holds the "/storage/..." URL (Storage::url()), same
        // convention as house_images.
        Schema::create('manual_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained('manual_articles')->cascadeOnDelete();
            $table->string('image_path');
            $table->string('alt')->nullable();
            $table->string('caption')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();

            $table->index(['article_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_images');
    }
};
