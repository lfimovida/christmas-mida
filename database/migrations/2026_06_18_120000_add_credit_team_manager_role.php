<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Introduces the team-scoped "Gestor(a) de Crédito" (CreditTeamManager) role and
 * relabels the existing all-seeing CreditManager as "Super Gestor(a) de Crédito".
 *
 * The CreditManager *identifier* is intentionally left untouched (only its
 * display_name changes) so the dozens of hardcoded references across controllers,
 * middleware and the rank table keep working. The new role slots between the Super
 * Gestor and the DDJ in the hierarchy.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Relabel the original Gestor(a) de Crédito -> Super Gestor(a) de Crédito.
        $superManager = Role::where('name', 'CreditManager')->first();
        if ($superManager && $superManager->display_name !== 'Super Gestor(a) de Crédito') {
            $superManager->display_name = 'Super Gestor(a) de Crédito';
            $superManager->save();
        }

        // Create the new team-scoped Gestor(a) de Crédito role.
        $teamManager = Role::findOrCreate('CreditTeamManager');
        $teamManager->display_name = 'Gestor(a) de Crédito';
        $teamManager->save();
    }

    public function down(): void
    {
        Role::where('name', 'CreditTeamManager')->delete();

        $superManager = Role::where('name', 'CreditManager')->first();
        if ($superManager) {
            $superManager->display_name = 'Gestor(a) de Crédito';
            $superManager->save();
        }
    }
};
