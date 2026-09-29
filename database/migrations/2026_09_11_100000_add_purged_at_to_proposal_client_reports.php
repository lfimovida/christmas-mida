<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1158 — o texto do relatório ao cliente entra no expurgo RGPD.
 *
 * `body`, `ai_draft` e a recomendação que o acompanha são texto sobre o
 * cliente. Na retirada de consentimento saem; a linha fica — como um documento
 * ou uma FINE — com `purged_at`, para o histórico continuar a mostrar que houve
 * relatório, se foi enviado e quando.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            if (! Schema::hasColumn('proposal_client_reports', 'purged_at')) {
                $table->timestamp('purged_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            if (Schema::hasColumn('proposal_client_reports', 'purged_at')) {
                $table->dropColumn('purged_at');
            }
        });
    }
};
