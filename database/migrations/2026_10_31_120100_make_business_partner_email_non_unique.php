<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1106 (revisão do #812) — com o email único, uma Gestora de Crédito que
 * cria «um novo» parceiro com o email de um contacto de outra GC só podia
 * reutilizar esse contacto (vendo o telefone/NIF que não escreveu, e
 * sobrescrevendo-lhe o nome) ou ser recusada (o que revelava que o email
 * existe). Sem unicidade fica com um contacto seu, com os dados que escreveu.
 *
 * A reutilização por email continua dentro do que cada um vê: o
 * updateBusinessPartner procura o email só entre os contactos visíveis a quem
 * associa. Fica um índice simples para essa procura.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_partners')) {
            return;
        }

        Schema::table('business_partners', function (Blueprint $table) {
            if (Schema::hasIndex('business_partners', 'business_partners_email_unique')) {
                $table->dropUnique('business_partners_email_unique');
            }
            if (! Schema::hasIndex('business_partners', 'business_partners_email_index')) {
                $table->index('email');
            }
        });
    }

    public function down(): void
    {
        // Deliberately not restoring the unique index: once two GCs have a
        // contact with the same email it can no longer be created.
    }
};
