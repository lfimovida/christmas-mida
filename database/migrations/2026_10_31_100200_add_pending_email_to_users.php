<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100154 — quem muda o próprio email em /perfil fica com o endereço novo
 * aqui até clicar no link; até lá a conta continua no endereço antigo, já
 * verificado. Assim um envio que falha (SMTP em baixo, endereço mal escrito)
 * nunca deixa a pessoa trancada fora das rotas `verified`, e o endereço novo
 * não recebe mais nada além do link enquanto não for confirmado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'pending_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('pending_email')->nullable()->after('email_verified_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'pending_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('pending_email');
            });
        }
    }
};
