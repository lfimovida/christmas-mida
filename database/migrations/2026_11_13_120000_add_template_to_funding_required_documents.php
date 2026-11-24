<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1792 — «Outros documentos»: a gestora pode anexar ao pedido um formulário
 * (ex.: o RGPD do próprio banco) para o cliente descarregar, assinar e
 * devolver no mesmo pedido.
 *
 * O ficheiro vive no disco privado, cifrado, na pasta do processo
 * (proposals/{id}/extra_templates/…); template_path é o caminho e
 * template_name o nome original, para o download. Só os pedidos do âmbito do
 * processo (kind = 'extra') os usam; as outras linhas ficam a null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_required_documents', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_required_documents', 'template_path')) {
                $table->string('template_path')->nullable()->after('created_by');
            }
            if (! Schema::hasColumn('funding_required_documents', 'template_name')) {
                $table->string('template_name')->nullable()->after('template_path');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_required_documents', function (Blueprint $table) {
            foreach (['template_name', 'template_path'] as $column) {
                if (Schema::hasColumn('funding_required_documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
