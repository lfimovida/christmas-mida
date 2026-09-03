<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Retirar o banco da seleção" — o que a L&F pediu em 19/08 e que faltava
 * mesmo (LF-355: "todos os dias até que ela retire da seleção").
 *
 * Até aqui o único travão por banco era "Marcar resposta", o que obrigava a
 * Gestora de Crédito a registar uma resposta que não existiu só para calar os
 * lembretes — e essa mentira fica no processo, que é precisamente o registo
 * que a Mida vai ler. A tabela passa a guardar os dois factos, separados:
 * `responded_at` (o banco respondeu) e `reminders_muted_at` (a GC tirou-o da
 * cadência). Qualquer um deles tira o banco dos lembretes; só o primeiro é uma
 * resposta.
 *
 * `responded_at` deixa de ser obrigatório: uma linha pode existir apenas para
 * registar a saída da cadência.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('proposal_bank_responses')) {
            return;
        }

        Schema::table('proposal_bank_responses', function (Blueprint $table) {
            if (!Schema::hasColumn('proposal_bank_responses', 'reminders_muted_at')) {
                $table->timestamp('reminders_muted_at')->nullable()->after('responded_at');
            }
            if (!Schema::hasColumn('proposal_bank_responses', 'reminders_muted_by')) {
                $table->foreignId('reminders_muted_by')->nullable()
                    ->after('reminders_muted_at')
                    ->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('proposal_bank_responses', function (Blueprint $table) {
            $table->timestamp('responded_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('proposal_bank_responses')) {
            return;
        }

        // A row that only ever recorded a mute has no reply to fall back on, so
        // it cannot survive responded_at going back to NOT NULL.
        \Illuminate\Support\Facades\DB::table('proposal_bank_responses')
            ->whereNull('responded_at')
            ->delete();

        Schema::table('proposal_bank_responses', function (Blueprint $table) {
            if (Schema::hasColumn('proposal_bank_responses', 'reminders_muted_by')) {
                $table->dropConstrainedForeignId('reminders_muted_by');
            }
            if (Schema::hasColumn('proposal_bank_responses', 'reminders_muted_at')) {
                $table->dropColumn('reminders_muted_at');
            }
        });

        Schema::table('proposal_bank_responses', function (Blueprint $table) {
            $table->timestamp('responded_at')->nullable(false)->change();
        });
    }
};
