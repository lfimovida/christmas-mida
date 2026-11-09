<?php

use App\Support\MidaDailyLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100651 — limite diário de mensagens da Mida por utilizador.
 *
 * `mida_daily_usage` guarda só um contador por pessoa e por dia de Lisboa (sem
 * texto): MidaDailyLimit::consume() incrementa-o com um UPDATE condicional
 * atómico, que vale em InnoDB e em MyISAM (o DEV é um dump de produção com as
 * tabelas mida_* em MyISAM) sem SELECT ... FOR UPDATE. Quando nasce a linha de
 * um dia novo, as dessa pessoa de dias anteriores saem.
 *
 * O limite é uma definição de negócio (Definições Gerais), por omissão
 * MidaDailyLimit::DEFAULT_LIMIT: cerca de 3x o máximo medido no DEV em 60 dias.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_daily_usage')) {
            Schema::create('mida_daily_usage', function (Blueprint $table) {
                $table->id();
                // Sem FK, como as outras mida_* (MyISAM no DEV): o User::deleting
                // apaga os contadores explicitamente. O índice único serve user_id.
                $table->unsignedBigInteger('user_id');
                $table->date('usage_date');
                $table->unsignedInteger('turns')->default(0);
                $table->timestamps();
                $table->unique(['user_id', 'usage_date']);
            });
        }

        if (! DB::table('general_settings')->where('key', MidaDailyLimit::SETTING_KEY)->exists()) {
            DB::table('general_settings')->insert([
                'key' => MidaDailyLimit::SETTING_KEY,
                'value' => (string) MidaDailyLimit::DEFAULT_LIMIT,
                'type' => 'integer',
                'description' => 'Número máximo de mensagens que cada pessoa pode enviar à Mida por dia (o dia de Lisboa). 0 = sem limite.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('general_settings')->where('key', MidaDailyLimit::SETTING_KEY)->delete();
        Schema::dropIfExists('mida_daily_usage');
    }
};
