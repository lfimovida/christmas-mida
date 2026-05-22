<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Links an uploaded document to a specific slot in the funding
            // required-documents checklist. Null for documents that aren't
            // part of the post-RGPD upload flow (CC identity docs, etc.).
            $table->foreignId('funding_required_document_id')
                ->nullable()
                ->after('account_holder_id')
                ->constrained('funding_required_documents')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['funding_required_document_id']);
            $table->dropColumn('funding_required_document_id');
        });
    }
};
