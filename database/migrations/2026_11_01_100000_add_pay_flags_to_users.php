<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1393 — «recebe comissões» e «recebe salário» por pessoa, com histórico.
 *
 * Valores iniciais = o que vale hoje, para nada mudar no deploy:
 *  - receives_commissions: ligado para todos. Hoje a geração inclui quem tem
 *    um papel com comissão (GenericCommissionMethods); o interruptor só tira,
 *    o papel continua a decidir as regras.
 *  - receives_salary: o is_interno de hoje («Interno (pagamento de
 *    salário)»), que é quem os Pagamentos internos listam.
 *
 * O histórico (user_pay_flag_changes) começa vazio: sem linhas, o valor é o
 * da coluna (PayFlags::valueAt). Sem chaves estrangeiras de propósito: o dev
 * tem tabelas MyISAM e o histórico é um registo de dinheiro que não deve ir em
 * cascata com a conta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'receives_commissions')) {
                $table->boolean('receives_commissions')->default(true);
            }
            if (! Schema::hasColumn('users', 'receives_salary')) {
                $table->boolean('receives_salary')->default(false);
            }
        });

        DB::table('users')->update(['receives_salary' => DB::raw('COALESCE(is_interno, 0)')]);

        if (! Schema::hasTable('user_pay_flag_changes')) {
            Schema::create('user_pay_flag_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                // receives_commissions | receives_salary (PayFlags::FLAGS)
                $table->string('flag', 32);
                $table->boolean('old_value');
                $table->boolean('new_value');
                // Sempre o dia 1 de um mês: o interruptor vale ao mês.
                $table->date('effective_from');
                $table->unsignedBigInteger('changed_by_user_id')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'flag', 'effective_from'], 'idx_pay_flag_user_flag_from');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_pay_flag_changes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['receives_commissions', 'receives_salary']);
        });
    }
};
