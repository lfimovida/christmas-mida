<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DynamicHousingRevisionMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
    }

    use DatabaseTruncation;

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_additive_upgrade_preserves_values_and_used_revision_cannot_be_rolled_back(): void
    {
        $migration = require database_path('migrations/2026_10_23_120000_add_vh_euribor_revision.php');
        // DatabaseTruncation removes the default VH row between test cases.
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        $proposal = app(DynamicSettingService::class)->record([
            'provider' => 'bpstat', 'variable_key' => 'vh_default_euribor', 'unit' => 'percent',
            'value' => '2.9537', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ]);
        try {
            $migration->down();
            $this->fail('A captured zero revision must also prevent token reuse.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('revisions are in use', $exception->getMessage());
        }
        // Simulate a pre-upgrade proposal with no provable revision.
        DB::table('dynamic_setting_change_proposals')->where('id', $proposal->id)->update(['current_revision' => null]);
        $oldProposal = (array) DB::table('dynamic_setting_change_proposals')->where('id', $proposal->id)->first();
        $before = DB::table('general_settings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('general_settings', 'vh_euribor_revision'));
        $this->assertFalse(Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision'));
        $migration->up();
        $migration->up();
        $this->assertSame($before, DB::table('general_settings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertTrue(Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision'));
        $this->assertSame($oldProposal, (array) DB::table('dynamic_setting_change_proposals')->where('id', $proposal->id)->first());
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        try {
            $migration->down();
            $this->fail('Used revisions must not be reset by schema rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('revisions are in use', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('general_settings', 'vh_euribor_revision'));
        $this->assertSame(1, GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision);
        $this->assertSame('3.100', GeneralSetting::getValue('vh_default_euribor'));
    }
}
