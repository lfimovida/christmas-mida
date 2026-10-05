<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O pedido «Cartão de Cidadão» de cada tipo de financiamento passa a ser
 * reconhecido por uma chave estável (kind = 'cc') e não pelo título, que se
 * edita em Admin → Documentos obrigatórios. Renomear o pedido tirava os
 * ficheiros que o cliente lá carrega da regra de acesso aos documentos de
 * identidade (LF-100415) e da lógica de frente/verso do processo.
 *
 * Só uma coluna nova, sem chave estrangeira: seguro também numa tabela MyISAM.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('funding_required_documents', 'kind')) {
            Schema::table('funding_required_documents', function (Blueprint $table) {
                $table->string('kind', 32)->nullable()->after('title');
            });
        }

        DB::table('funding_required_documents')
            ->where('title', 'Cartão de Cidadão')
            ->update(['kind' => 'cc']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('funding_required_documents', 'kind')) {
            Schema::table('funding_required_documents', function (Blueprint $table) {
                $table->dropColumn('kind');
            });
        }
    }
};
