<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-264 (H-B) — histórico das alterações aos valores regulatórios do
 * simulador de crédito.
 *
 * Antes desta tabela não havia rasto nenhum: nem histórico, nem uma linha de
 * log. Uma tabela de IMT errada em produção não se conseguia datar, atribuir
 * nem reverter — e, com duas pessoas a editar a mesma página, a última a
 * gravar apagava a alteração da outra sem que nada o registasse.
 *
 * Guarda-se o CONJUNTO de valores antes e depois (não só a chave alterada):
 * é o conjunto que produz o número que sai para o cliente.
 *
 * A migração acrescenta ainda as duas chaves novas a
 * `credit_simulator_settings`, semeadas a partir da config:
 *  - `imt_confirmed_fingerprint` (H-A): a impressão digital dos valores que a
 *    L&F confirmou — nula, porque nenhuma confirmação anterior a esta migração
 *    pode provar a que valores dizia respeito;
 *  - `simulador_publico_ativo`: o interruptor da superfície pública.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credit_simulator_setting_audits')) {
            Schema::create('credit_simulator_setting_audits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                // As chaves alteradas nesta gravação (JSON), para a lista.
                $table->text('changed_keys')->nullable();
                $table->longText('old_values')->nullable();
                $table->longText('new_values')->nullable();
                // Nota legível ("confirmação da L&F removida", por exemplo).
                $table->string('summary', 500)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index('created_at');
            });
        }

        $now = now();
        foreach (['imt_confirmed_fingerprint', 'simulador_publico_ativo'] as $key) {
            $exists = DB::table('credit_simulator_settings')->where('key', $key)->exists();
            if ($exists) {
                continue;
            }
            DB::table('credit_simulator_settings')->insert([
                'key' => $key,
                'value' => json_encode(config('credit_simulator.'.$key)),
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Item 1 (Francisco, 29/08) — a TAEG passa a sair ESCONDIDA de origem.
        // A TAEG que calculamos é um limite INFERIOR: encargos legalmente
        // incluídos que não modelamos (multirriscos, comissão de processamento
        // da prestação, manutenção de conta) só a fariam subir, e uma TAEG
        // subestimada na página pública de um intermediário de crédito
        // registado é exposição que nenhuma configuração corrige. Ligá-la passa
        // a ser um ato deliberado de quem leu isto.
        //
        // Só se mexe na linha que ninguém editou (`updated_by IS NULL`): quem
        // já ligou a TAEG de propósito não a vê desligar-se por baixo dos pés.
        DB::table('credit_simulator_settings')
            ->where('key', 'taeg_enabled')
            ->whereNull('updated_by')
            ->update(['value' => json_encode(false), 'updated_at' => $now]);
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_simulator_setting_audits');

        DB::table('credit_simulator_settings')
            ->whereIn('key', ['imt_confirmed_fingerprint', 'simulador_publico_ativo'])
            ->delete();
    }
};
