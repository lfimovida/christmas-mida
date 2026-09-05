<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-264 (A1/A2/A3) — valores regulatórios do simulador de crédito editáveis
 * pelo backoffice, sem deploy.
 *
 * Chave/valor com o valor em JSON, porque os "valores" vão de um booleano
 * (mostrar a TAEG) a uma tabela inteira (os escalões de IMT). `updated_by`
 * responde ao "por quem" que a página tem de mostrar.
 *
 * A tabela é SEMEADA com os valores que hoje estão em config/credit_simulator.php,
 * por isso o simulador comporta-se exatamente como antes até alguém editar.
 */
return new class extends Migration
{
    /** Chaves geridas — espelham CreditSimulatorSettings::KEYS. */
    private const KEYS = [
        'imt_hpp_continente',
        'imt_confirmed',
        'imt_confirmed_at',
        'selo',
        'taeg_enabled',
        'taeg_charges',
        'taeg_exemplo_representativo',
        'show_total_cost_public',
    ];

    public function up(): void
    {
        Schema::create('credit_simulator_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            // JSON em texto: o valor tanto pode ser um escalar como uma tabela.
            $table->longText('value')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });

        $now = now();
        foreach (self::KEYS as $key) {
            DB::table('credit_simulator_settings')->insert([
                'key' => $key,
                'value' => json_encode(config('credit_simulator.'.$key)),
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_simulator_settings');
    }
};
