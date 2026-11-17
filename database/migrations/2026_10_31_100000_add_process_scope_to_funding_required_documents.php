<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1101 — «Outros documentos»: a gestora acrescenta a UM processo pedidos de
 * documentos opcionais com o título que ela escreve.
 *
 * Os pedidos vivem em funding_required_documents (a mesma página por token, o
 * mesmo armazenamento, o mesmo painel), com kind = 'extra', o processo em
 * proposal_id e financing_type = '#processo', que nunca é igual a um tipo real:
 * as leituras da lista do tipo continuam a não os ver. created_by é a
 * auditoria de quem criou (o histórico do processo tem o resto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_required_documents', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_required_documents', 'proposal_id')) {
                $table->foreignId('proposal_id')->nullable()->after('kind')
                    ->constrained('proposals')->cascadeOnDelete();
            }
            if (! Schema::hasColumn('funding_required_documents', 'created_by')) {
                $table->foreignId('created_by')->nullable()->after('proposal_id')
                    ->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_required_documents', function (Blueprint $table) {
            if (Schema::hasColumn('funding_required_documents', 'created_by')) {
                $table->dropConstrainedForeignId('created_by');
            }
            if (Schema::hasColumn('funding_required_documents', 'proposal_id')) {
                $table->dropConstrainedForeignId('proposal_id');
            }
        });
    }
};
