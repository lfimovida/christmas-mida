<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-1100: emails em CC por processo, por banco (lista JSON). O cadastro do
     * banco mantém um email; isto é só deste processo. Contactos profissionais
     * do banco, como o resto da linha (inventário RGPD: proposal_bank_managers).
     */
    public function up(): void
    {
        if (!Schema::hasColumn('proposal_bank_managers', 'cc_emails')) {
            Schema::table('proposal_bank_managers', function (Blueprint $table) {
                $table->json('cc_emails')->nullable()->after('gestor_contacto');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposal_bank_managers', 'cc_emails')) {
            Schema::table('proposal_bank_managers', function (Blueprint $table) {
                $table->dropColumn('cc_emails');
            });
        }
    }
};
