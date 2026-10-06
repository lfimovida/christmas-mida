<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100495 (fase 0 do épico LF-100397) — atributos do papel: o que o papel
 * decide e não é acesso (página inicial, âmbito de visibilidade, nível
 * hierárquico, plano de comissões).
 *
 * Só o esquema, colunas nulas e sem FK: nada as lê ainda, e em produção ficam
 * vazias até ao primeiro PR de área correr o CapabilitiesSeeder. Os valores
 * de hoje vivem no seeder (CapabilitiesSeeder::ATTRIBUTES) e o
 * CapabilityParityTest prova que coincidem com o código que decide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->string('homepage', 64)->nullable()->after('display_name');
            $table->string('visibility_scope', 32)->nullable()->after('homepage');
            $table->unsignedSmallInteger('hierarchy_level')->nullable()->after('visibility_scope');
            $table->string('commission_plan', 64)->nullable()->after('hierarchy_level');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn(['homepage', 'visibility_scope', 'hierarchy_level', 'commission_plan']);
        });
    }
};
