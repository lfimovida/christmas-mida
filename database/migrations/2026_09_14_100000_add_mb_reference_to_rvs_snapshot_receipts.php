<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Entidade MB" / "Referencia MB" — two columns every Real Vida receipt export
 * already carries, and which we were dropping on import.
 *
 * The pop-up shown to a consultant whose client is in the second month of
 * arrears has a Multibanco box: entity, reference, amount. Only the amount was
 * ever filled, because the other two were hardcoded empty strings (LF-100229) —
 * the client was being shown a payment box without the two numbers needed to
 * pay. They exist in the export, so they are stored and passed through now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rvs_snapshot_receipts', function (Blueprint $table) {
            $table->string('entity_mb', 32)->nullable()->after('posicao_sdd');
            $table->string('reference_mb', 64)->nullable()->after('entity_mb');
        });
    }

    public function down(): void
    {
        Schema::table('rvs_snapshot_receipts', function (Blueprint $table) {
            $table->dropColumn(['entity_mb', 'reference_mb']);
        });
    }
};
