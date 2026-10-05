<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_dre_documents', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 64)->unique();
            $table->text('official_url');
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('published_at');
            $table->string('checksum', 64);
            $table->unsignedInteger('page_count')->nullable();
            $table->unsignedInteger('chunk_count')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('ingested_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mida_dre_document_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('mida_dre_documents')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->string('heading')->nullable();
            $table->longText('content');
            $table->unsignedInteger('token_estimate')->default(0);
            $table->json('embedding');
            $table->timestamps();

            $table->unique(['document_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_dre_document_chunks');
        Schema::dropIfExists('mida_dre_documents');
    }
};
