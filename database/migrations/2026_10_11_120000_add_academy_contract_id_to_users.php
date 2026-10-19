<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1161 (ronda 4) — `users.academy_contract_id`: o contrato que a pessoa lê
 * em «O Meu Contrato» depois de ter sido convertida (registo de formando
 * 'completed' + devolução assinada), qualquer que seja o cargo de hoje.
 *
 * Existe para `routeAccess.myContract` custar 0 consultas em cada pedido
 * Inertia: a linha do utilizador já vem carregada. É uma cópia da regra de
 * App\Support\ConsultantContractAccess, reescrita pelos eventos de
 * AcademyTrainee e AcademyConsultantContract; a página não confia nela.
 * Sem FK (o dev tem tabelas MyISAM). O up() preenche quem já foi convertido.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'academy_contract_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('academy_contract_id')->nullable();
            });
        }

        if (! Schema::hasTable('academy_trainees') || ! Schema::hasTable('academy_consultant_contracts')) {
            return;
        }

        $rows = DB::table('academy_consultant_contracts as c')
            ->join('academy_trainees as t', 't.id', '=', 'c.trainee_id')
            ->where('t.status', 'completed')
            ->whereNotNull('t.user_id')
            ->whereNotNull('c.signed_contract_path')
            ->groupBy('t.user_id')
            ->selectRaw('t.user_id as user_id, MIN(c.id) as contract_id')
            ->get();

        foreach ($rows as $row) {
            DB::table('users')->where('id', $row->user_id)->update(['academy_contract_id' => $row->contract_id]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'academy_contract_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('academy_contract_id');
            });
        }
    }
};
