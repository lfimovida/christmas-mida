<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100185 — retenção da cópia do BI/CC do formando.
 *
 * A cópia do documento de identificação só existe para conferir a assinatura
 * do contrato. Depois de conferida (validação ou rejeição) o ficheiro é
 * apagado do disco privado e fica aqui apenas a marca de que existiu, quando
 * foi eliminado e porquê — quem conferiu já está em validated_by/validated_at
 * (ou rejected_by/rejected_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            $table->timestamp('id_document_purged_at')->nullable()->after('id_document_mime');
            // validated | rejected | converted | expired | user_deleted (constantes PURGE_* do modelo)
            $table->string('id_document_purge_reason', 30)->nullable()->after('id_document_purged_at');
        });
    }

    public function down(): void
    {
        Schema::table('academy_consultant_contracts', function (Blueprint $table) {
            $table->dropColumn(['id_document_purged_at', 'id_document_purge_reason']);
        });
    }
};
