<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1131 — atribuição de uma lead do simulador a um utilizador.
 *
 * Decisão do Francisco (29/08): a Super Gestor(a) de Crédito também vê as leads
 * "and they can then assign to someone else". Sem estas colunas a listagem é um
 * repositório sem dono: entra uma lead, toda a gente a vê e ninguém sabe quem
 * faz o follow-up.
 *
 * `assigned_user_id` é nullable de propósito: "por atribuir" é um estado
 * legítimo (é o estado inicial de todas as leads que já existem). A FK é
 * nullOnDelete — apagar a conta de quem estava atribuído devolve a lead ao
 * estado "por atribuir" em vez de partir a listagem.
 *
 * `assigned_by` / `assigned_at` respondem a "quem mandou isto para aqui, e
 * quando" sem ter de ler o histórico — o histórico completo vive em
 * credit_simulation_lead_assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_simulation_leads', function (Blueprint $table) {
            $table->foreignId('assigned_user_id')->nullable()->after('marketing_consent')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->after('assigned_user_id')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable()->after('assigned_by');
            // A pessoa atribuída abre a listagem filtrada por esta coluna em
            // todos os pedidos — é o índice que sustenta esse caminho.
            $table->index('assigned_user_id', 'csl_assigned_user_idx');
        });
    }

    public function down(): void
    {
        Schema::table('credit_simulation_leads', function (Blueprint $table) {
            // LF-100189 — a FK primeiro: enquanto existe, o MariaDB usa este
            // índice para ela e recusa apagá-lo (erro 1553).
            $table->dropForeign(['assigned_user_id']);
            $table->dropIndex('csl_assigned_user_idx');
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['assigned_user_id', 'assigned_at']);
        });
    }
};
