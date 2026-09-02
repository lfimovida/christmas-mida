<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parceiro(a) de Negócio como MEMÓRIA DE CONTACTOS (decisão da reunião de
 * 13/08): não é um papel/login na plataforma — é uma entidade de contacto
 * reutilizável (nome/email/telefone/NIF), tal como os bank_contacts, associável
 * a vários processos de crédito via proposals.business_partner_id e usada como
 * destinatário (email) das mensagens do canal do processo.
 *
 * O email é único: é a chave natural do updateOrCreate — associar "o mesmo"
 * parceiro num segundo processo reutiliza o contacto em vez de o duplicar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_partners')) {
            Schema::create('business_partners', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('phone')->nullable();
                $table->string('nif', 20)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('business_partners');
    }
};
