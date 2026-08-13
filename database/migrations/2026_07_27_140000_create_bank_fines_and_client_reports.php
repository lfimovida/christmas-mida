<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3 of Gestão dos Bancos Mutuantes — process detail. Replaces the old
 * "Enviar documentos aos bancos" flow with:
 *  - bank_fines: the FINE PDFs submitted per bank for a given credit process.
 *  - proposal_client_reports: the free-text report the GC writes for the client
 *    (one per proposal — draft, then sent).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bank_fines')) {
            Schema::create('bank_fines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proposal_id')->index();
                $table->unsignedBigInteger('bank_contact_id')->nullable()->index();
                $table->string('bank_name')->nullable();      // snapshot for display
                $table->string('path');                        // storage/app/public path
                $table->string('original_name')->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('proposal_client_reports')) {
            Schema::create('proposal_client_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('proposal_id')->unique();
                $table->text('body')->nullable();
                $table->string('status')->default('draft');    // draft | sent
                $table->timestamp('sent_at')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_fines');
        Schema::dropIfExists('proposal_client_reports');
    }
};
