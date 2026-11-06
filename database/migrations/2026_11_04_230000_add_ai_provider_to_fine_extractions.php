<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100612 — quem leu a FINE: `fireworks`, `azure` ou `azure_fallback` (o
 * Fireworks falhou e o Azure leu). Só o nome do fornecedor, nenhum dado do
 * cliente; NULL nas análises de antes deste cartão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fine_extractions', function (Blueprint $table) {
            if (! Schema::hasColumn('fine_extractions', 'ai_provider')) {
                $table->string('ai_provider', 32)->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('fine_extractions', function (Blueprint $table) {
            if (Schema::hasColumn('fine_extractions', 'ai_provider')) {
                $table->dropColumn('ai_provider');
            }
        });
    }
};
