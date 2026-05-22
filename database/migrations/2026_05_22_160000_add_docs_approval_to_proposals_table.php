<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            // Staff has validated and approved the submitted documentation.
            // Only when this is set does the stage move to "Documentos Submetidos".
            $table->timestamp('docs_approved_at')->nullable()->after('docs_submitted_at');
            // Latest rejection metadata. We only keep the LAST rejection on the
            // proposal itself — older rejections are implicit in the audit
            // trail (ProposalStatusHistory entries). Cleared at next approval.
            $table->timestamp('docs_last_rejection_at')->nullable()->after('docs_approved_at');
            $table->text('docs_last_rejection_note')->nullable()->after('docs_last_rejection_at');
            $table->foreignId('docs_last_rejection_by_user_id')
                ->nullable()
                ->after('docs_last_rejection_note')
                ->constrained('users')
                ->nullOnDelete();
        });

        // Backfill: under the old auto-submit flow, "Documentos Submetidos" was
        // reached automatically and treated as final. Mirror that into the new
        // approved column so legacy proposals don't appear stuck "awaiting
        // validation" forever.
        DB::statement(
            "UPDATE proposals
             SET docs_approved_at = docs_submitted_at
             WHERE stage IN ('Documentos Submetidos', 'Simulação banco',
                             'Simulação de Bancos Enviada', 'Banco Selecionado',
                             'Crédito Aprovado', 'Escrituras Agendada', 'Escriturado')
               AND docs_submitted_at IS NOT NULL
               AND docs_approved_at IS NULL"
        );
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['docs_last_rejection_by_user_id']);
            $table->dropColumn([
                'docs_approved_at',
                'docs_last_rejection_at',
                'docs_last_rejection_note',
                'docs_last_rejection_by_user_id',
            ]);
        });
    }
};
