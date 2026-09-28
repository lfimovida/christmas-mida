<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100383 — property documents follow the credit documents flow.
 *
 * The round now closes on a button: «Concluir e aprovar» stamps
 * `property_docs_approved_at` (that is what moves the process to «Marketing do
 * Imóvel»), «Devolver ao proprietário» stamps the `returned_*` columns with the
 * grouped note the owner reads on the link.
 *
 * Backfill: a process already at «Marketing do Imóvel» or later passed the
 * documents stage under the old rule (last approval = complete), so it counts
 * as approved — nothing that was done goes back to «incompleta». Runs only when
 * the column is created, so a replay on boot never re-stamps anything.
 */
return new class extends Migration
{
    private const AFTER_DOCUMENTS = [
        'Marketing do Imóvel',
        'Anúncio do Imóvel',
        'Propostas Recebidas',
        'CPCV',
        'Processo em Análise de Crédito',
        'Escriturado',
    ];

    public function up(): void
    {
        if (Schema::hasColumn('real_estate_processes', 'property_docs_approved_at')) {
            return;
        }

        Schema::table('real_estate_processes', function (Blueprint $table) {
            $table->timestamp('property_docs_approved_at')->nullable();
            $table->foreignId('property_docs_approved_by')->nullable()
                ->constrained('users', 'id', 're_proc_docs_approved_by_fk')->nullOnDelete();
            $table->timestamp('property_docs_returned_at')->nullable();
            $table->text('property_docs_return_note')->nullable();
            $table->foreignId('property_docs_returned_by')->nullable()
                ->constrained('users', 'id', 're_proc_docs_returned_by_fk')->nullOnDelete();
        });

        DB::table('real_estate_processes')
            ->whereIn('stage', self::AFTER_DOCUMENTS)
            ->update(['property_docs_approved_at' => DB::raw('updated_at')]);

        // Rejections made under the old flow were emailed to the owner on the
        // spot: they count as already returned, or the owner's page would read
        // them as «a aguardar validação» and «Devolver» would email him twice.
        $rejected = DB::table('documents')
            ->leftJoin('property_required_documents', 'property_required_documents.id', '=', 'documents.property_required_document_id')
            ->whereNotNull('documents.real_estate_process_id')
            ->whereNotNull('documents.property_required_document_id')
            ->whereNull('documents.created_by')
            ->where('documents.review_status', 'rejected')
            ->orderBy('documents.id')
            ->get(['documents.real_estate_process_id', 'documents.reviewed_at', 'documents.review_note', 'property_required_documents.title']);

        foreach ($rejected->groupBy('real_estate_process_id') as $processId => $rows) {
            DB::table('real_estate_processes')->where('id', $processId)->update([
                'property_docs_returned_at' => $rows->max('reviewed_at') ?? now(),
                'property_docs_return_note' => mb_substr($rows
                    ->map(fn ($r) => '• ' . ($r->title ?? 'Documento') . ': ' . ($r->review_note ?: 'rejeitado pelo consultor.'))
                    ->unique()
                    ->implode("\n"), 0, 1000),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('real_estate_processes', 'property_docs_approved_at')) {
            return;
        }

        Schema::table('real_estate_processes', function (Blueprint $table) {
            $table->dropForeign('re_proc_docs_approved_by_fk');
            $table->dropForeign('re_proc_docs_returned_by_fk');
            $table->dropColumn([
                'property_docs_approved_at',
                'property_docs_approved_by',
                'property_docs_returned_at',
                'property_docs_return_note',
                'property_docs_returned_by',
            ]);
        });
    }
};
