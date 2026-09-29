<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100386 — what the process does not know and the CPCV needs: each party's
 * address, identity document and marital status, the land registry and tax
 * entries, the use licence, and the place and date of signing. Completed by
 * the consultant on the CPCV card. Additive and nullable: existing CPCVs keep
 * printing «[a preencher]» until someone fills them in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('real_estate_cpcvs', 'particulars')) {
            Schema::table('real_estate_cpcvs', function (Blueprint $table) {
                $table->json('particulars')->nullable()->after('clauses_updated_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('real_estate_cpcvs', 'particulars')) {
            Schema::table('real_estate_cpcvs', function (Blueprint $table) {
                $table->dropColumn('particulars');
            });
        }
    }
};
