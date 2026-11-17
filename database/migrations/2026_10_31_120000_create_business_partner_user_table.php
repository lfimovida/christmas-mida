<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1106 — cada Gestora de Crédito vê apenas os seus Parceiros de Negócio
 * (reunião de 27/08, decisão de 28/08: a Super Gestora e o CEO veem todos).
 *
 * O contacto continua a ser um só por email (memória de contactos, decisão de
 * 13/08). Esta tabela diz quem o tem: quem o criou ou associou a um processo,
 * e a Gestora de Crédito do processo onde foi associado.
 *
 * Sem chaves estrangeiras de propósito: em dev (dump de prod) há tabelas
 * MyISAM, onde uma FK para elas falha e o cascade não existe.
 *
 * Os dados que já existem não dizem quem criou cada contacto: cada parceiro
 * fica com a Gestora de Crédito e com o criador de cada processo onde está
 * associado. Um contacto sem processo nenhum fica só para a SGC e o CEO.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_partner_user')) {
            Schema::create('business_partner_user', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_partner_id');
                $table->unsignedBigInteger('user_id');
                $table->timestamps();
                $table->unique(['business_partner_id', 'user_id']);
                $table->index('user_id');
            });
        }

        if (! Schema::hasColumn('proposals', 'business_partner_id')) {
            return;
        }

        $now = now();
        foreach (['credit_manager_id', 'creator_id'] as $column) {
            if (! Schema::hasColumn('proposals', $column)) {
                continue;
            }
            DB::table('proposals')
                ->whereNotNull('business_partner_id')
                ->whereNotNull($column)
                ->select(['business_partner_id', $column.' as user_id'])
                ->distinct()
                // (partner, user) is unique after distinct: a total order, so
                // the OFFSET pages of chunk() neither skip nor repeat pairs.
                ->orderBy('business_partner_id')
                ->orderBy('user_id')
                ->chunk(500, function ($rows) use ($now) {
                    DB::table('business_partner_user')->insertOrIgnore($rows->map(fn ($row) => [
                        'business_partner_id' => (int) $row->business_partner_id,
                        'user_id' => (int) $row->user_id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('business_partner_user');
    }
};
