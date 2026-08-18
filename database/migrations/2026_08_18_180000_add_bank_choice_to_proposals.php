<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public bank-choice flow (LF-100065): the client report email carries a
 * tokenized link to the public "Simulações e Comparações" page, where the
 * client confirms the bank — recorded here, moving the stage to "Banco
 * Selecionado" automatically. The token follows the docs_request_token
 * pattern: generated once on the first report send, no expiry (the page
 * locks itself by process state).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->string('bank_choice_token', 64)->nullable()->unique()->after('banks_daily_reminder_last_sent_on');
            $table->timestamp('bank_choice_sent_at')->nullable()->after('bank_choice_token');
            // Which simulation-map scenario the client sees (the one active
            // when the GC sent the report).
            $table->unsignedInteger('bank_choice_scenario_index')->nullable()->after('bank_choice_sent_at');
            $table->string('selected_bank_name')->nullable()->after('bank_choice_scenario_index');
            $table->timestamp('bank_selected_at')->nullable()->after('selected_bank_name');
            $table->string('bank_selected_confirmed_ip', 45)->nullable()->after('bank_selected_at');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn([
                'bank_choice_token',
                'bank_choice_sent_at',
                'bank_choice_scenario_index',
                'selected_bank_name',
                'bank_selected_at',
                'bank_selected_confirmed_ip',
            ]);
        });
    }
};
