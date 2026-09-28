<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estado de validação POR documento (novo painel "Documentos Submetidos pelo
 * Cliente"): cada ficheiro submetido pode estar Por validar / Aprovado /
 * Rejeitado, de forma independente. Antes a aprovação/rejeição era só ao nível
 * do processo inteiro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            if (!Schema::hasColumn('documents', 'review_status')) {
                $table->string('review_status')->default('pending')->after('submitted_at'); // pending | approved | rejected
            }
            if (!Schema::hasColumn('documents', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('review_status');
            }
            if (!Schema::hasColumn('documents', 'reviewed_by')) {
                $table->unsignedBigInteger('reviewed_by')->nullable()->after('reviewed_at');
            }
            if (!Schema::hasColumn('documents', 'review_note')) {
                $table->text('review_note')->nullable()->after('reviewed_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['review_status', 'reviewed_at', 'reviewed_by', 'review_note']);
        });
    }
};
