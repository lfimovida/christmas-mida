<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-1502 — o Certificado Energético é obrigatório para publicar uma casa
     * na Gestão de Imóveis, com exceção autorizada pela gestão.
     *
     *  - energy_certificate_document_id: o documento da casa que É o
     *    certificado (a casa tem documentos com nomes livres; o nome não
     *    decide nada).
     *  - energy_certificate_override_by / _at: quem autorizou publicar sem
     *    ele, e quando.
     *
     * Sem chaves estrangeiras: em dev a tabela pode ser MyISAM, onde não fazem
     * nada; quem lê confirma que o documento existe e é desta casa.
     */
    public function up(): void
    {
        Schema::table('houses', function (Blueprint $table) {
            if (! Schema::hasColumn('houses', 'energy_certificate_document_id')) {
                $table->unsignedBigInteger('energy_certificate_document_id')->nullable()->after('energy_rating');
            }
            if (! Schema::hasColumn('houses', 'energy_certificate_override_by')) {
                $table->unsignedBigInteger('energy_certificate_override_by')->nullable()->after('energy_certificate_document_id');
            }
            if (! Schema::hasColumn('houses', 'energy_certificate_override_at')) {
                $table->timestamp('energy_certificate_override_at')->nullable()->after('energy_certificate_override_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('houses', function (Blueprint $table) {
            foreach (['energy_certificate_override_at', 'energy_certificate_override_by', 'energy_certificate_document_id'] as $column) {
                if (Schema::hasColumn('houses', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
