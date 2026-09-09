<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1166 (revisão, H1): o PDF do contrato de angariação é do PROCESSO, não
 * do imóvel. Os documentos carregados antes da correção traziam `house_id`,
 * o que os punha ao alcance do ramo «documentos do imóvel» de
 * DocumentsController::canAccessDocument (qualquer RealEstateAgent /
 * MarketingDirector) e da página de edição do imóvel (apagável). A partir de
 * agora o controlador já não grava `house_id`; esta migração limpa os que
 * ficaram. Idempotente; nada a repor no down (a ligação ao imóvel vive em
 * real_estate_processes.house_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('documents')
            ->whereNotNull('real_estate_process_id')
            ->whereNotNull('house_id')
            ->update(['house_id' => null]);
    }

    public function down(): void
    {
        // Sem reposição: a ligação processo → imóvel continua em real_estate_processes.house_id.
    }
};
