<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Impostos de escritura" (IMT + Imposto do Selo) as a row of its own.
 *
 * They used to be added into the DPA cell together with the notary expenses.
 * That inflated every bank column by the same amount and hid the difference
 * between banks — which is the only thing a comparison map exists to show. The
 * taxes do not depend on the bank, so they get their own line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_simulation_maps', 'impostos_escritura')) {
                $table->string('impostos_escritura')->nullable()->after('custos_operacao');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (Schema::hasColumn('funding_simulation_maps', 'impostos_escritura')) {
                $table->dropColumn('impostos_escritura');
            }
        });
    }
};
