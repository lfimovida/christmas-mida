<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('funding_required_documents')) {
            Schema::create('funding_required_documents', function (Blueprint $table) {
                // Force InnoDB so the FK from documents.funding_required_document_id
                // works even on servers whose default_storage_engine is MyISAM
                // (which doesn't support foreign keys).
                $table->engine = 'InnoDB';
                $table->id();
                // Capped at 100 chars (well above the longest seeded value, ~22 chars
                // for "Financiamento a 100%"). Length is bound here because the
                // composite index below would otherwise exceed the 1000-byte key
                // limit imposed by the production MySQL config under utf8mb4.
                $table->string('financing_type', 100);
                $table->unsignedInteger('order')->default(0);
                $table->string('title');
                $table->string('subtitle')->nullable();
                $table->boolean('is_required')->default(true);
                $table->boolean('is_per_holder')->default(true);
                $table->timestamps();

                $table->index(['financing_type', 'order']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('funding_required_documents');
    }
};
