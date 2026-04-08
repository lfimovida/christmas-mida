<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds an opening retention fund balance per user so Francisco and Liliana
     * can import historical retention fund values from Liliana's "Comissoes em
     * atraso" workbook AND edit them by hand on the Dívida page. The stored
     * value is treated as an additive constant to the accumulated retention fund
     * everywhere it's displayed (dialog, PDF, Dívida page) and in the
     * accumulated cap calculation (BaseCommissionCalculator::computeRetentionFund).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('opening_retention_fund', 15, 2)->default(0)->after('wallet_unlocked');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('opening_retention_fund');
        });
    }
};
