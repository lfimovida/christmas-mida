<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/** The offline prompt reads settings, without requiring an external database. */
trait MidaSettingsMemoryDatabase
{
    private string $midaSettingsPreviousConnection;

    protected function setUpMidaSettingsMemoryDatabase(): void
    {
        $this->midaSettingsPreviousConnection = DB::getDefaultConnection();
        config(['database.connections.mida_settings_unit' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('mida_settings_unit');
        DB::setDefaultConnection('mida_settings_unit');
        (require database_path('migrations/2025_12_18_190000_create_general_settings_table.php'))->up();
    }

    protected function tearDownMidaSettingsMemoryDatabase(): void
    {
        DB::purge('mida_settings_unit');
        DB::setDefaultConnection($this->midaSettingsPreviousConnection);
    }
}
