<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * "[expurgado]" was the first placeholder used by
     * RgpdConsentWithdrawalService to mark anonymised fields after a client
     * retired their RGPD consent. The word reads as jargon to clients/staff,
     * so we rewrite every stored occurrence to a plain "Removido".
     */
    public function up(): void
    {
        // Account holders
        DB::statement("UPDATE account_holders SET name = 'Removido' WHERE name = '[expurgado]'");
        DB::statement("UPDATE account_holders SET phone_number = 'Removido' WHERE phone_number = '[expurgado]'");
        DB::statement("UPDATE account_holders SET email = 'removido@removido.local' WHERE email = '[expurgado]@expurgado.local'");

        // RGPD consent snapshot
        DB::statement("UPDATE proposal_rgpd_consents SET client_name = 'Removido' WHERE client_name = '[expurgado]'");
        DB::statement("UPDATE proposal_rgpd_consents SET client_email = 'Removido' WHERE client_email = '[expurgado]'");

        // Documents
        DB::statement("UPDATE documents SET name = 'Removido' WHERE name = '[expurgado]'");

        // Process notes
        DB::statement("UPDATE process_notes SET note = 'Removido' WHERE note = '[expurgado]'");

        // Proposal status history descriptions
        DB::statement(
            "UPDATE proposal_status_histories
             SET description = 'Descrição removida — cliente retirou consentimento RGPD.'
             WHERE description = '[descrição expurgada — cliente retirou consentimento RGPD]'"
        );
    }

    public function down(): void
    {
        // Best-effort revert — only rolls back rows that look like our rewrite.
        DB::statement("UPDATE account_holders SET name = '[expurgado]' WHERE name = 'Removido'");
        DB::statement("UPDATE account_holders SET phone_number = '[expurgado]' WHERE phone_number = 'Removido'");
        DB::statement("UPDATE account_holders SET email = '[expurgado]@expurgado.local' WHERE email = 'removido@removido.local'");
        DB::statement("UPDATE proposal_rgpd_consents SET client_name = '[expurgado]' WHERE client_name = 'Removido'");
        DB::statement("UPDATE proposal_rgpd_consents SET client_email = '[expurgado]' WHERE client_email = 'Removido'");
        DB::statement("UPDATE documents SET name = '[expurgado]' WHERE name = 'Removido'");
        DB::statement("UPDATE process_notes SET note = '[expurgado]' WHERE note = 'Removido'");
        DB::statement(
            "UPDATE proposal_status_histories
             SET description = '[descrição expurgada — cliente retirou consentimento RGPD]'
             WHERE description = 'Descrição removida — cliente retirou consentimento RGPD.'"
        );
    }
};
