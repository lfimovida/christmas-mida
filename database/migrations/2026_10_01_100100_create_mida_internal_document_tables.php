<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_internal_documents')) {
            Schema::create('mida_internal_documents', function (Blueprint $table) {
                $table->id();
                // MIDA tables can be MyISAM. Relationships and cleanup are explicit.
                $table->unsignedBigInteger('source_id')->index();
                $table->string('title');
                $table->string('filename');
                $table->string('path');
                $table->string('checksum', 64)->index();
                $table->string('status', 20)->default('running');
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamp('indexed_at')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->unsignedInteger('page_count')->nullable();
                $table->unsignedInteger('chunk_count')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('mida_internal_document_chunks')) {
            Schema::create('mida_internal_document_chunks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('document_id')->index();
                $table->unsignedInteger('chunk_index');
                $table->string('heading')->nullable();
                $table->longText('content');
                $table->unsignedInteger('token_estimate')->default(0);
                $table->json('embedding');
                $table->timestamps();
                $table->unique(['document_id', 'chunk_index']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_internal_document_chunks');
        Schema::dropIfExists('mida_internal_documents');
    }
};
