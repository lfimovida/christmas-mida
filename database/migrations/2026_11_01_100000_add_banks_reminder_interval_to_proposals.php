<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-1098: de quantos em quantos dias úteis sai o lembrete automático aos
     * bancos. 1 = todos os dias úteis, que é o que todos os processos já faziam
     * — o default mantém o comportamento de hoje sem tocar em linhas.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('proposals', 'banks_reminder_interval_business_days')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->unsignedTinyInteger('banks_reminder_interval_business_days')
                    ->default(1)
                    ->after('banks_daily_reminder_last_sent_on');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposals', 'banks_reminder_interval_business_days')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropColumn('banks_reminder_interval_business_days');
            });
        }
    }
};
