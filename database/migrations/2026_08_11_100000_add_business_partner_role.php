<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Introduces the "Parceiro(a) de Negócio" (BusinessPartner) role — the external
 * partner/referrer tied to a credit process. Unlike the rede comercial roles a
 * Business Partner is not part of the internal hierarchy: he only sees the
 * processes he partners on (proposals.business_partner_id) and the channel
 * communication directed at him, and can be picked as a recipient in the email
 * settings + per-process communication channel (see PR — Parceiro de Negócio
 * nos canais de comunicação).
 *
 * Kept as a migration (not seeder-only) so the role is guaranteed present in
 * every environment that runs migrations, mirroring
 * 2026_06_18_120000_add_credit_team_manager_role.
 */
return new class extends Migration
{
    public function up(): void
    {
        $role = Role::findOrCreate('BusinessPartner');
        $role->display_name = 'Parceiro(a) de Negócio';
        $role->save();
    }

    public function down(): void
    {
        Role::where('name', 'BusinessPartner')->delete();
    }
};
