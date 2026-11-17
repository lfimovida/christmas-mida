<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DynamicHousingRevisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
    }

    private function actor(): User
    {
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');

        return $actor;
    }

    private function proposal()
    {
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);

        return app(DynamicSettingService::class)->record([
            'provider' => 'bpstat', 'variable_key' => 'vh_default_euribor', 'unit' => 'percent',
            'value' => '2.9537', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ]);
    }

    public function test_no_op_and_unrelated_settings_do_not_increment_vh_revision(): void
    {
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $version = GeneralSetting::vhEuriborVersion($row);
        $this->assertTrue(GeneralSetting::setValue('vh_default_euribor', $row->value));
        GeneralSetting::setValue('cc_upload_mandatory', false);
        $this->assertSame($row->vh_euribor_revision, $row->fresh()->vh_euribor_revision);
        $this->assertSame($version, GeneralSetting::vhEuriborVersion($row->fresh()));
    }

    public function test_value_and_revision_are_written_by_one_database_statement(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            GeneralSetting::setValue('vh_default_euribor', '3.100');
            $updates = collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with(
                strtolower(ltrim($query['query'])), 'update `general_settings`'
            ))->values();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(1, $updates);
        $sql = strtolower($updates->first()['query']);
        $this->assertStringContainsString('`value` =', $sql);
        $this->assertStringContainsString('`vh_euribor_revision` =', $sql);
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame('3.100', $row->value);
        $this->assertSame(1, $row->vh_euribor_revision);
    }

    public function test_legacy_proposal_without_revision_is_stale_even_with_a_matching_token(): void
    {
        $proposal = $this->proposal();
        $proposal->current_revision = null;
        $proposal->saveOrFail();
        $this->assertSame('stale', app(DynamicSettingService::class)->decide($proposal->id, $this->actor(), 'approve'));
        $this->assertNull($proposal->fresh()->applied_value);
        $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));
    }

    public function test_rollback_preserves_revision_then_human_approval_increments_and_audits_once(): void
    {
        $actor = $this->actor();
        $proposal = $this->proposal();
        $revision = $proposal->current_revision;
        try {
            DB::transaction(function () {
                GeneralSetting::setValue('vh_default_euribor', '3.100');
                throw new \RuntimeException('Synthetic rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic rollback', $exception->getMessage());
        }
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame('2.217', $row->value);
        $this->assertSame($revision, $row->vh_euribor_revision);
        $this->assertSame('approved', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve', 'Synthetic decision'));
        $this->assertSame($revision + 1, $row->fresh()->vh_euribor_revision);
        $this->assertSame('2.954', $row->fresh()->value);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        $this->assertSame('Synthetic decision', $proposal->fresh()->decision_note);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve');
    }

    public function test_cached_manual_form_cannot_bypass_same_second_aba_by_supplying_a_revision(): void
    {
        $this->withoutVite();
        $this->travelTo(\Carbon\Carbon::parse('2026-10-23 10:00:00'));
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $version = GeneralSetting::vhEuriborVersion($row);
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        GeneralSetting::setValue('vh_default_euribor', $row->value);
        $payload = [
            'cc_upload_mandatory' => false, 'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => false, 'life_quote_doencas_graves' => false, 'life_quote_update_capital' => false,
            'vh_default_euribor' => '3.200', 'vh_euribor_version' => $version, 'vh_euribor_revision' => 2,
        ];
        $this->actingAs($this->actor())->put(route('admin.general-settings.update'), $payload)
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame($row->value, $row->fresh()->value);
        $this->assertSame($row->vh_euribor_revision + 2, $row->fresh()->vh_euribor_revision);
        $payload['vh_euribor_version'] = GeneralSetting::vhEuriborVersion($row->fresh());
        $this->put(route('admin.general-settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame($row->vh_euribor_revision + 3, $row->fresh()->vh_euribor_revision);
    }

    public function test_cached_manual_form_is_refused_after_a_legacy_writer_changes_value_without_revision(): void
    {
        $this->withoutVite();
        $this->travelTo(\Carbon\Carbon::parse('2026-10-23 10:00:00'));
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $this->assertGreaterThan(0, $row->vh_euribor_revision);
        $version = GeneralSetting::vhEuriborVersion($row);

        // A rollback can restore a writer that updates only the value.
        DB::table('general_settings')->where('key', $row->key)->update(['value' => '3.200']);
        $this->assertSame($row->vh_euribor_revision, $row->fresh()->vh_euribor_revision);
        $payload = [
            'cc_upload_mandatory' => false, 'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => false, 'life_quote_doencas_graves' => false, 'life_quote_update_capital' => false,
            'vh_default_euribor' => '3.300', 'vh_euribor_version' => $version,
        ];
        $this->actingAs($this->actor())->put(route('admin.general-settings.update'), $payload)
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame('3.200', $row->fresh()->value);
        $this->assertSame($row->vh_euribor_revision, $row->fresh()->vh_euribor_revision);

        $payload['vh_euribor_version'] = GeneralSetting::vhEuriborVersion($row->fresh());
        $this->put(route('admin.general-settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('3.300', $row->fresh()->value);
        $this->assertSame($row->vh_euribor_revision + 1, $row->fresh()->vh_euribor_revision);
    }

    public function test_rejection_is_audited_without_incrementing_revision(): void
    {
        $actor = $this->actor();
        $proposal = $this->proposal();
        $this->assertSame('rejected', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'reject', 'Synthetic rejection'));
        $this->assertSame($proposal->current_revision, GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        $this->assertNotNull($proposal->fresh()->decided_at);
        $this->assertSame('Synthetic rejection', $proposal->fresh()->decision_note);
    }

    public function test_obsolete_proposal_can_be_rejected_without_changing_housing_value(): void
    {
        $actor = $this->actor();
        $proposal = $this->proposal();
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        $before = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision;

        $this->assertSame('rejected', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'reject', 'Synthetic stale rejection'));

        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame('3.100', $row->value);
        $this->assertSame($before, $row->vh_euribor_revision);
        $this->assertSame('rejected', $proposal->fresh()->status);
        $this->assertNull($proposal->fresh()->applied_value);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        $this->assertNotNull($proposal->fresh()->decided_at);
    }

    public function test_same_second_aba_cannot_reapprove_a_superseded_housing_baseline(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-23 10:00:00', config('app.timezone')));
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);
        // Ensure the baseline itself is persisted within the frozen second.
        // Saving the migration default unchanged would not touch updated_at.
        GeneralSetting::setValue('vh_default_euribor', '2.000');
        GeneralSetting::setValue('vh_default_euribor', '2.217');
        $service = app(DynamicSettingService::class);
        $proposal = $service->record([
            'provider' => 'bpstat', 'variable_key' => 'vh_default_euribor', 'unit' => 'percent',
            'value' => '2.9537', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => '2026-09-30', 'publication_date' => null,
            'fetched_at' => now('UTC'), 'metadata' => ['frequency' => 'monthly_average'],
        ]);
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $before = GeneralSetting::vhEuriborVersion($row);
        $revision = $row->vh_euribor_revision;
        $this->assertSame($revision, $proposal->current_revision);
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        GeneralSetting::setValue('vh_default_euribor', '2.217');
        $after = GeneralSetting::vhEuriborVersion(GeneralSetting::where('key', 'vh_default_euribor')->first());
        $this->assertNotSame($before, $after);
        $this->assertSame($revision + 2, $row->fresh()->vh_euribor_revision);
        $this->assertSame('stale', $service->decide($proposal->id, $actor, 'approve'));
        $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));
        $this->assertNull($proposal->fresh()->applied_value);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        $this->assertNotNull($proposal->fresh()->decided_at);
    }
}
