<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1146 — a simulação de seguro REAL (PDF emitido pela Real Vida) que a
 * Gestora de Crédito pode carregar para seguir no relatório ao cliente em vez
 * da simulação gerada por nós a partir do mapa (LF-1099).
 *
 * O ficheiro fica no disco PRIVADO (nunca `public`, nunca um URL público — é
 * papelada do cliente, como as FINEs desde LF-100074) e estas colunas guardam
 * apenas o ponteiro + a proveniência. Um por processo, substituível: o upload
 * novo apaga o anterior do disco.
 *
 * Vive em proposal_client_reports (e não numa tabela nova) porque pertence ao
 * mesmo objeto: o relatório ao cliente deste processo, que já é one-per-proposal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            if (! Schema::hasColumn('proposal_client_reports', 'insurance_pdf_path')) {
                $table->string('insurance_pdf_path')->nullable();
            }
            if (! Schema::hasColumn('proposal_client_reports', 'insurance_pdf_name')) {
                $table->string('insurance_pdf_name')->nullable();
            }
            if (! Schema::hasColumn('proposal_client_reports', 'insurance_pdf_size')) {
                $table->unsignedBigInteger('insurance_pdf_size')->nullable();
            }
            if (! Schema::hasColumn('proposal_client_reports', 'insurance_pdf_uploaded_by')) {
                $table->unsignedBigInteger('insurance_pdf_uploaded_by')->nullable();
            }
            if (! Schema::hasColumn('proposal_client_reports', 'insurance_pdf_uploaded_at')) {
                $table->timestamp('insurance_pdf_uploaded_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            foreach ([
                'insurance_pdf_path',
                'insurance_pdf_name',
                'insurance_pdf_size',
                'insurance_pdf_uploaded_by',
                'insurance_pdf_uploaded_at',
            ] as $column) {
                if (Schema::hasColumn('proposal_client_reports', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
