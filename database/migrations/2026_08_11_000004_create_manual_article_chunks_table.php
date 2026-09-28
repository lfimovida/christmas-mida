<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Embedded passages for Mida retrieval, mirroring mida_document_chunks.
        // Retrieval is brute-force cosine in PHP over this small set.
        Schema::create('manual_article_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->constrained('manual_articles')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->string('heading')->nullable();
            $table->longText('content');
            $table->unsignedInteger('token_estimate')->default(0);
            $table->json('embedding')->nullable();            // float[1536]
            $table->timestamps();

            $table->index(['article_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_article_chunks');
    }
};
