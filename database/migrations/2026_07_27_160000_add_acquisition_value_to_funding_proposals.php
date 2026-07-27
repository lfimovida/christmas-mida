<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Valor de Aquisição" on a credit process. The consultant states it when
 * submitting the process; it pre-fills the Mapa de Simulações and is editable by
 * the GC. acquisition_value_submitted keeps the consultant's original value (an
 * immutable record of what was first submitted), while acquisition_value holds
 * the current, GC-editable value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            if (!Schema::hasColumn('funding_proposals', 'acquisition_value')) {
                $table->decimal('acquisition_value', 15, 2)->nullable()->after('loan_capital');
            }
            if (!Schema::hasColumn('funding_proposals', 'acquisition_value_submitted')) {
                $table->decimal('acquisition_value_submitted', 15, 2)->nullable()->after('acquisition_value');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            $table->dropColumn(['acquisition_value', 'acquisition_value_submitted']);
        });
    }
};
