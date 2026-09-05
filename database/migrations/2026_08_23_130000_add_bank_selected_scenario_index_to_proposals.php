<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100112 / review HIGH-2: record WHICH scenario the client actually chose.
 *
 * bank_choice_scenario_index means "the scenario the GC SENT" and keeps that
 * meaning. Once the client can switch between scenarios, the same bank can sit
 * in two tabs with different money (600€/mês fixa vs 450€/mês variável), so the
 * platform must store the tab the client confirmed — otherwise staff cannot
 * tell which offer was accepted. Nullable: an old cached page that posts no
 * scenario_index leaves it null (the choice still records the bank).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('proposals', 'bank_selected_scenario_index')) {
                $table->unsignedInteger('bank_selected_scenario_index')->nullable()->after('bank_selected_confirmed_ip');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (Schema::hasColumn('proposals', 'bank_selected_scenario_index')) {
                $table->dropColumn('bank_selected_scenario_index');
            }
        });
    }
};
