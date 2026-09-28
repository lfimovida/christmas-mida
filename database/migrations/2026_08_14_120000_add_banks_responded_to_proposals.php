<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estado "Todos os bancos responderam" na comunicação da Gestora de Crédito com
 * os bancos (pedido de simulações). Quando preenchido, o canal de comunicação
 * com os bancos fecha e a box passa a mostrar apenas o histórico de emails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (!Schema::hasColumn('proposals', 'banks_responded_at')) {
                $table->timestamp('banks_responded_at')->nullable()->after('docs_approved_at');
            }
            if (!Schema::hasColumn('proposals', 'banks_responded_by')) {
                $table->unsignedBigInteger('banks_responded_by')->nullable()->after('banks_responded_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            foreach (['banks_responded_at', 'banks_responded_by'] as $col) {
                if (Schema::hasColumn('proposals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
