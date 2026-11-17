<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1755 — L&F's own (intermediary) number at each bank. Filled in once per
 * bank in «Bancos Mutuantes» and quoted in every email to that bank. Nullable:
 * no number = nothing changes. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('bank_contacts', 'lf_internal_number')) {
            return;
        }

        Schema::table('bank_contacts', function (Blueprint $table) {
            $table->string('lf_internal_number', 64)->nullable()->after('bank_name');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('bank_contacts', 'lf_internal_number')) {
            Schema::table('bank_contacts', function (Blueprint $table) {
                $table->dropColumn('lf_internal_number');
            });
        }
    }
};
