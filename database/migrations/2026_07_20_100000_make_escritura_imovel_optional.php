<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A documentação do imóvel ("Escritura do imóvel") passa a ser opcional:
     * deixa de contar como documento obrigatório / em falta e não bloqueia a
     * submissão. Continua visível e carregável pelo cliente.
     */
    public function up(): void
    {
        DB::table('funding_required_documents')
            ->where('title', 'Escritura do imóvel')
            ->update(['is_required' => false]);
    }

    public function down(): void
    {
        DB::table('funding_required_documents')
            ->where('title', 'Escritura do imóvel')
            ->update(['is_required' => true]);
    }
};
