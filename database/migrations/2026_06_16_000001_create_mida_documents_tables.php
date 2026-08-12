<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Source reference documents (RVS IPC / Condições Gerais). One row per
        // ingested PDF, keyed by a stable slug so re-ingestion upserts in place.
        if (! Schema::hasTable('mida_documents')) {
            Schema::create('mida_documents', function (Blueprint $table) {
                $table->id();
                $table->string('slug')->unique();             // e.g. ipc_rssaude
                $table->string('title');                      // REAL Seguro de Saúde
                $table->string('product');                    // friendly product name
                $table->string('doc_type', 8);                // IPC | CG
                $table->string('version', 16)->nullable();    // V9
                $table->date('version_date')->nullable();     // best-effort from filename
                $table->string('filename');                   // source PDF filename
                $table->string('checksum', 64)->nullable();   // sha256 of source PDF
                $table->unsignedInteger('page_count')->nullable();
                $table->unsignedInteger('chunk_count')->default(0);
                $table->timestamp('ingested_at')->nullable();
                $table->timestamps();
            });
        }

        // Embedded passages. Retrieval is brute-force cosine in PHP over this
        // small set (a few hundred rows), so no vector index is needed.
        if (! Schema::hasTable('mida_document_chunks')) {
            Schema::create('mida_document_chunks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('document_id')->constrained('mida_documents')->cascadeOnDelete();
                $table->unsignedInteger('chunk_index');
                $table->string('heading')->nullable();        // ARTIGO 7.º - PERÍODO DE CARÊNCIA
                $table->longText('content');
                $table->unsignedInteger('token_estimate')->default(0);
                $table->json('embedding')->nullable();        // float[1536]
                $table->timestamps();

                $table->index(['document_id', 'chunk_index']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_document_chunks');
        Schema::dropIfExists('mida_documents');
    }
};
