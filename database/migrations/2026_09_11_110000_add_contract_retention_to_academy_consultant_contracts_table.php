<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1159 — retenção do contrato de consultor de quem nunca foi convertido.
 *
 * O contrato (a minuta pré-preenchida e o PDF assinado) guarda nome, NIF,
 * número de CC, morada e IBAN. Num contrato que produziu efeitos há finalidade
 * contratual e ele fica. Num que nunca produziu, não há — e passada a janela de
 * retenção os ficheiros saem do disco privado, ficando aqui só a marca de que
 * existiram, quando foram eliminados e porquê, como o `id_document_purged_at`
 * do LF-100185 já faz para a cópia do BI/CC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_consultant_contracts', 'contract_purged_at')) {
                $table->timestamp('contract_purged_at')->nullable()->after('id_document_purge_reason');
            }
            if (! Schema::hasColumn('academy_consultant_contracts', 'contract_purge_reason')) {
                // Hoje só `unconverted` (PURGE_UNCONVERTED). As outras constantes PURGE_*
                // do modelo são do id_document_purge_reason, não desta coluna.
                $table->string('contract_purge_reason', 30)->nullable()->after('contract_purged_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            foreach (['contract_purged_at', 'contract_purge_reason'] as $column) {
                if (Schema::hasColumn('academy_consultant_contracts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
