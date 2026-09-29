<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100233 — which BankFine populated this map column, if any. Deliberately NO
 * foreign key: bank_fines rows are hard-deleted (deleteFine), and a FK with
 * cascade/null-on-delete would erase exactly the signal this column exists to
 * keep — that the column WAS backed by a FINE that is now gone. FineReportWriter
 * checks whether the id still resolves to a live bank_fines row at report time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_simulation_maps', 'source_bank_fine_id')) {
                $table->unsignedBigInteger('source_bank_fine_id')->nullable()->after('bank_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            if (Schema::hasColumn('funding_simulation_maps', 'source_bank_fine_id')) {
                $table->dropColumn('source_bank_fine_id');
            }
        });
    }
};
