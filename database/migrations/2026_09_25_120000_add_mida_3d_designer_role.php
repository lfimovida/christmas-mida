<?php

use App\Models\GeneralSetting;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        $role = Role::findOrCreate('3D Designer', 'web');
        $role->display_name = '3D Designer';
        $role->save();
        $role->givePermissionTo(Permission::findOrCreate('manage mida visual assets', 'web'));

        // Existing deployments have a persisted visibility list. Extend only
        // the previous default; preserve explicit choices (including []).
        $setting = GeneralSetting::where('key', 'mida_visible_roles')->first();
        if ($setting && GeneralSetting::getValue('mida_visible_roles') === ['CEO', 'SuperAdmin', 'MarketingDirector']) {
            $setting->value = json_encode(['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer']);
            $setting->save();
        }
    }

    public function down(): void
    {
        // Keep assigned users and explicitly configured visibility intact.
    }
};
