<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100644 (revisão F2/F4/F5):
 *  - real_estate_leads.erased_at: o pedido imobiliário apagado no Centro de
 *    Leads. O trigger põe os seis campos pessoais a nulo em QUALQUER UPDATE de
 *    uma linha apagada (formulário antigo, Query Builder, job) e não deixa tirar
 *    a marca; o resto da linha (estado, datas, imóvel) continua editável.
 *  - lead_deletions.mida_memory_review_ids: memórias que o apagamento NÃO
 *    apagou por não poder provar que eram desta pessoa (nome ambíguo, ou a
 *    memória mudou de conteúdo antes do retry). Só ids; ficam para confirmação.
 *
 * As linhas existentes não são marcadas: as já anonimizadas antes disto ficam
 * como estavam (marcá-las é uma decisão à parte).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('real_estate_leads', 'erased_at')) {
            Schema::table('real_estate_leads', fn (Blueprint $table) => $table->timestamp('erased_at')->nullable());
        }
        if (! Schema::hasColumn('lead_deletions', 'mida_memory_review_ids')) {
            Schema::table('lead_deletions', fn (Blueprint $table) => $table->text('mida_memory_review_ids')->nullable());
        }

        $triggers = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())->pluck('TRIGGER_NAME')->all();
        if (! in_array('real_estate_leads_erased_fence', $triggers, true)) {
            DB::unprepared('CREATE TRIGGER real_estate_leads_erased_fence BEFORE UPDATE ON real_estate_leads FOR EACH ROW
                BEGIN
                    IF OLD.erased_at IS NOT NULL THEN
                        SET NEW.erased_at = OLD.erased_at, NEW.name = NULL, NEW.email = NULL, NEW.phone = NULL,
                            NEW.notes = NULL, NEW.ip_address = NULL, NEW.user_agent = NULL;
                    END IF;
                END');
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS real_estate_leads_erased_fence');
        Schema::table('real_estate_leads', fn (Blueprint $table) => $table->dropColumn('erased_at'));
        Schema::table('lead_deletions', fn (Blueprint $table) => $table->dropColumn('mida_memory_review_ids'));
    }
};
