<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `down_payment` was left behind by 2025_12_12_142012, which widened
 * requested_capital and loan_capital to decimal(15,2) but not this column. It
 * stayed decimal(10,4) — a ceiling of 999.999,9999 — while the emission
 * validator was already accepting up to 999.999.999.999,99, so any entry above
 * ~1M passed validation and then blew up on INSERT with SQLSTATE[22003].
 *
 * Widening to decimal(15,2) lines it up with the other monetary columns. The
 * two lost decimal places are not in use: down_payment is money and every write
 * path already rounds to cents.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            $table->decimal('down_payment', 15, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            $table->decimal('down_payment', 10, 4)->nullable()->change();
        });
    }
};
