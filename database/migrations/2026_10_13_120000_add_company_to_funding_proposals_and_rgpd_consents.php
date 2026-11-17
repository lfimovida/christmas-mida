<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1494 — «Crédito Empresarial (Hipotecário)»: the company a credit process
 * is for.
 *
 *  - funding_proposals.company_*: the company's name, NIF and email. Only
 *    filled for a company financing type (App\Support\FinancingType::COMPANY);
 *    NULL on every existing process, which keeps reading exactly as before.
 *  - proposal_rgpd_consents.company_*: what the managing partner saw and
 *    signed for, frozen at signing time like client_name/client_nif already
 *    are. The consent proof goes to the banks, so it must not change when
 *    someone later edits the company on the process.
 *
 * Additive and nullable; down() drops only these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('funding_proposals', 'company_name')) {
                $table->string('company_name', 255)->nullable()->after('financing_type');
            }
            if (! Schema::hasColumn('funding_proposals', 'company_nif')) {
                $table->string('company_nif', 9)->nullable()->after('company_name');
            }
            if (! Schema::hasColumn('funding_proposals', 'company_email')) {
                $table->string('company_email', 255)->nullable()->after('company_nif');
            }
        });

        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            if (! Schema::hasColumn('proposal_rgpd_consents', 'company_name')) {
                $table->string('company_name', 255)->nullable()->after('client_phone');
            }
            if (! Schema::hasColumn('proposal_rgpd_consents', 'company_nif')) {
                $table->string('company_nif', 9)->nullable()->after('company_name');
            }
            if (! Schema::hasColumn('proposal_rgpd_consents', 'company_email')) {
                $table->string('company_email', 255)->nullable()->after('company_nif');
            }
        });
    }

    public function down(): void
    {
        foreach (['proposal_rgpd_consents', 'funding_proposals'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                foreach (['company_email', 'company_nif', 'company_name'] as $column) {
                    if (Schema::hasColumn($tableName, $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
