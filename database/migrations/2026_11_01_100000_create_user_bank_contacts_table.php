<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1102 / LF-100449 passo 2 — contactos dos bancos em três camadas:
 * processo (proposal_bank_managers) > padrão da gestora (esta tabela) >
 * predefinições da empresa (bank_contacts).
 *
 * user_bank_contacts: o contacto habitual de UMA gestora para UM banco. Sem
 * chaves estrangeiras de propósito: em DEV bank_contacts e users podem ser
 * MyISAM, onde a FK falha ou é ignorada; quem apaga um banco apaga as linhas
 * dele à mão (BancoMutuanteController::destroy).
 *
 * Também passa a precedência a «o contacto inteiro de uma camada»: uma linha de
 * processo antiga só com o email preenchido mostrava o nome do cadastro ao lado
 * do email do processo. Para nada mudar no ecrã nem no envio, os campos vazios
 * dessas linhas recebem agora o valor que hoje lhes é mostrado (o do cadastro).
 */
return new class extends Migration
{
    private const FIELDS = ['gestor_nome', 'email', 'gestor_contacto'];

    public function up(): void
    {
        if (!Schema::hasTable('user_bank_contacts')) {
            Schema::create('user_bank_contacts', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('bank_contact_id');
                $table->string('gestor_nome')->nullable();
                $table->string('email')->nullable();
                $table->string('gestor_contacto')->nullable();
                $table->json('horario')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'bank_contact_id']);
                $table->index('bank_contact_id');
            });
        }

        // Completar as linhas de processo parciais com o que hoje mostram.
        $shared = DB::table('bank_contacts')->get(['bank_name', ...self::FIELDS])->keyBy('bank_name');
        DB::table('proposal_bank_managers')->orderBy('id')->each(function ($row) use ($shared) {
            $own = [];
            foreach (self::FIELDS as $f) {
                if ($row->{$f} !== null && $row->{$f} !== '') {
                    $own[$f] = $row->{$f};
                }
            }
            if ($own === [] || count($own) === count(self::FIELDS)) {
                return; // sem contacto (cai na camada de baixo) ou já completo
            }
            $base = $shared[$row->bank_name] ?? null;
            if ($base === null) {
                return; // banco fora do cadastro: não há o que completar
            }
            $fill = [];
            foreach (self::FIELDS as $f) {
                if (!isset($own[$f]) && (string) ($base->{$f} ?? '') !== '') {
                    $fill[$f] = $base->{$f};
                }
            }
            if ($fill !== []) {
                DB::table('proposal_bank_managers')->where('id', $row->id)->update($fill);
            }
        });
    }

    public function down(): void
    {
        // O preenchimento das linhas de processo não se desfaz: são os valores
        // que já se viam no ecrã.
        Schema::dropIfExists('user_bank_contacts');
    }
};
