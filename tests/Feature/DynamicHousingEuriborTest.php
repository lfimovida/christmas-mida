<?php

namespace Tests\Feature;

use App\Models\ExternalSettingObservation;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DynamicHousingEuriborTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
        $this->withoutVite();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);
    }

    private function user(string $role = 'CEO'): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function observation(array $overrides = []): array
    {
        return array_replace([
            'provider' => 'bpstat',
            'variable_key' => 'vh_default_euribor',
            'unit' => 'percent',
            'value' => '2.9537',
            'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null,
            'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ], $overrides);
    }

    public function test_equal_rounded_housing_rate_records_observation_without_proposal(): void
    {
        GeneralSetting::setValue('vh_default_euribor', '2.954');
        $this->user();
        $proposal = app(DynamicSettingService::class)->record($this->observation());

        $this->assertNull($proposal);
        $observation = ExternalSettingObservation::where('variable_key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame('13168437', $observation->source_identifier);
        $this->assertSame('2.954', $observation->value);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_housing_normalization_rounds_half_up_at_the_third_decimal(): void
    {
        $service = app(DynamicSettingService::class);
        $this->assertSame('2.954', $service->record($this->observation(['value' => '2.9535']))->observation->value);
        $this->assertSame('2.953', $service->record($this->observation(['value' => '2.9534']))->observation->value);
    }

    public function test_housing_rate_proposal_preserves_raw_source_and_applies_general_setting(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation([
            'metadata' => ['frequency' => 'monthly_average', 'source_value' => '4.9999'],
        ]));
        $actor = $this->user();

        $this->assertNotNull($proposal);
        $this->assertSame('2.9537', $proposal->observation->metadata['source_value']);
        $this->assertSame(2.954, (float) $proposal->observation->value);
        $this->assertSame('approved', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve'));
        $this->assertSame('2.954', GeneralSetting::getValue('vh_default_euribor'));
        $decision = $proposal->fresh();
        $this->assertSame('2.217', $decision->current_value);
        $this->assertSame(2.954, $decision->applied_value);
        $this->assertSame($actor->id, $decision->decided_by);
        $this->assertNotNull($decision->decided_at);
        $this->assertSame('https://bpstat.bportugal.pt/serie/13168437', $decision->observation->source_url);
        $this->assertSame($this->observation()['reference_date'], $decision->observation->reference_date->format('Y-m-d'));
        $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
    }

    public function test_housing_proposal_does_not_touch_credit_rate_and_credit_decision_does_not_touch_housing(): void
    {
        $service = app(DynamicSettingService::class);
        $housing = $service->record($this->observation());
        $credit = $service->record($this->observation([
            'variable_key' => 'rates.euribor_12m',
            'value' => '3.1000',
            'source_identifier' => '13168437',
        ]));
        $actor = $this->user();
        $creditBefore = CreditSimulatorSettings::all()['rates.euribor_12m'];

        $service->decide($housing->id, $actor, 'approve');
        $this->assertSame($creditBefore, CreditSimulatorSettings::all()['rates.euribor_12m']);
        $this->assertSame('pending', $credit->fresh()->status);
        $service->decide($credit->id, $actor, 'reject', 'Manter valor atual.');
        $this->assertSame('2.954', GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame('rejected', $credit->fresh()->status);
    }

    public function test_manual_general_setting_write_makes_housing_proposal_stale(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        GeneralSetting::setValue('vh_default_euribor', '3.100');

        $this->assertSame('stale', app(DynamicSettingService::class)->decide($proposal->id, $this->user(), 'approve'));
        $this->assertSame('3.100', GeneralSetting::getValue('vh_default_euribor'));
    }

    public function test_housing_aba_write_with_later_timestamp_is_stale_even_when_value_returns(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $this->travel(2)->seconds();
        GeneralSetting::setValue('vh_default_euribor', '3.100');
        $this->travel(2)->seconds();
        GeneralSetting::setValue('vh_default_euribor', '2.217');

        $this->assertSame('stale', app(DynamicSettingService::class)->decide($proposal->id, $this->user(), 'approve'));
    }

    public function test_housing_rejection_keeps_value_and_does_not_create_audit(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $before = GeneralSetting::getValue('vh_default_euribor');
        $creditBefore = CreditSimulatorSettings::all()['rates.euribor_12m'];

        $this->assertSame('rejected', app(DynamicSettingService::class)->decide($proposal->id, $this->user(), 'reject', 'Sem alteração.'));
        $this->assertSame($before, GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame($creditBefore, CreditSimulatorSettings::all()['rates.euribor_12m']);
        $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
    }

    public function test_credit_approval_leaves_housing_proposal_approvable(): void
    {
        $service = app(DynamicSettingService::class);
        $housing = $service->record($this->observation());
        $credit = $service->record($this->observation([
            'variable_key' => 'rates.euribor_12m',
            'value' => '3.1000',
        ]));
        $actor = $this->user();

        $this->assertSame('approved', $service->decide($credit->id, $actor, 'approve'));
        $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame('pending', $housing->fresh()->status);
        $this->assertSame('approved', $service->decide($housing->id, $actor, 'approve'));
        $this->assertSame(3.1, (float) CreditSimulatorSettings::all()['rates.euribor_12m']);
    }

    public function test_newer_housing_observation_blocks_older_proposal(): void
    {
        $service = app(DynamicSettingService::class);
        $old = $service->record($this->observation(['reference_date' => now('UTC')->subMonths(2)->endOfMonth()->format('Y-m-d')]));
        $service->record($this->observation(['reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'), 'value' => '3.0000']));

        $this->assertSame('stale', $service->decide($old->id, $this->user(), 'approve'));
    }

    public function test_recipient_can_read_notifications_but_cannot_decide(): void
    {
        $recipient = $this->user('User');
        config(['dynamic_financial_settings.recipient_user_ids' => [$recipient->id]]);
        $proposal = app(DynamicSettingService::class)->record($this->observation());

        $this->assertCount(1, $recipient->fresh()->notifications);
        $this->actingAs($recipient)
            ->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])
            ->assertForbidden();
    }

    public function test_pending_duplicate_decision_returns_conflict(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $actor = $this->user();

        app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve');
        $this->actingAs($actor)
            ->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])
            ->assertStatus(409);
    }

    public function test_non_decider_cannot_decide_housing_proposal(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DynamicSettingService::class)->decide($proposal->id, $this->user('User'), 'approve');
    }

    public function test_invalid_housing_observation_fails_closed(): void
    {
        $this->expectException(ValidationException::class);
        app(DynamicSettingService::class)->record($this->observation(['value' => '9.9999']));
    }

    public function test_missing_general_setting_cannot_apply_and_leaves_proposal_pending(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        GeneralSetting::where('key', 'vh_default_euribor')->delete();

        try {
            app(DynamicSettingService::class)->decide($proposal->id, $this->user(), 'approve');
            $this->fail('Approval should fail closed when the setting row is missing.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            $this->assertSame('pending', $proposal->fresh()->status);
            $this->assertNull($proposal->fresh()->applied_value);
            $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
        }
    }

    public function test_general_settings_update_keeps_existing_required_form_validation_and_access(): void
    {
        $payload = [
            'cc_upload_mandatory' => false,
            'cc_upload_mandatory_funding' => false,
            'vh_default_euribor' => '2.900',
            'vh_euribor_version' => GeneralSetting::vhEuriborVersion(GeneralSetting::where('key', 'vh_default_euribor')->first()),
            'life_quote_itp60' => false,
            'life_quote_doencas_graves' => false,
            'life_quote_update_capital' => false,
        ];

        $this->actingAs($this->user('User'))
            ->putJson(route('admin.general-settings.update'), $payload)
            ->assertForbidden();
        $this->actingAs($this->user())
            ->put(route('admin.general-settings.update'), $payload)
            ->assertRedirect();
        $this->assertSame('2.900', GeneralSetting::getValue('vh_default_euribor'));
    }

    public function test_invalid_manual_housing_rate_is_rejected_without_changing_setting(): void
    {
        $payload = [
            'cc_upload_mandatory' => false,
            'cc_upload_mandatory_funding' => false,
            'vh_default_euribor' => '5.001',
            'life_quote_itp60' => false,
            'life_quote_doencas_graves' => false,
            'life_quote_update_capital' => false,
        ];

        $this->actingAs($this->user())->put(route('admin.general-settings.update'), $payload)
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));
    }

    public function test_old_general_settings_form_cannot_undo_an_approved_housing_rate(): void
    {
        $actor = $this->user();
        $this->actingAs($actor)->get(route('admin.general-settings.index'))->assertOk();
        $version = GeneralSetting::vhEuriborVersion(GeneralSetting::where('key', 'vh_default_euribor')->first());
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve');
        $before = GeneralSetting::getValue('cc_upload_mandatory');

        $this->put(route('admin.general-settings.update'), $this->manualPayload($version, '2.217'))
            ->assertSessionHasErrors('vh_default_euribor');

        $this->assertSame('2.954', GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame($before, GeneralSetting::getValue('cc_upload_mandatory'));
        $this->assertSame('approved', $proposal->fresh()->status);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
    }

    public function test_manual_housing_write_requires_current_version_and_updates_it_for_the_next_save(): void
    {
        $this->actingAs($this->user());
        $this->put(route('admin.general-settings.update'), $this->manualPayload(null, '3.100'))
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));

        $old = GeneralSetting::vhEuriborVersion(GeneralSetting::where('key', 'vh_default_euribor')->first());
        $this->put(route('admin.general-settings.update'), $this->manualPayload($old, '3.100'))
            ->assertSessionHasNoErrors();
        $new = GeneralSetting::vhEuriborVersion(GeneralSetting::where('key', 'vh_default_euribor')->first());
        $this->assertNotSame($old, $new);
        $this->get(route('admin.general-settings.index'))->assertInertia(fn ($page) => $page
            ->where('vhEuriborVersion', $new)->where('settings.vh_default_euribor.value', '3.100'));
        $this->put(route('admin.general-settings.update'), $this->manualPayload($old, '3.200'))
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame('3.100', GeneralSetting::getValue('vh_default_euribor'));
        $this->put(route('admin.general-settings.update'), $this->manualPayload($new, '3.200'))
            ->assertSessionHasNoErrors();
        $this->assertSame('3.200', GeneralSetting::getValue('vh_default_euribor'));
    }

    private function manualPayload(?string $version, string $value): array
    {
        return [
            'cc_upload_mandatory' => false,
            'cc_upload_mandatory_funding' => false,
            'vh_default_euribor' => $value,
            'vh_euribor_version' => $version,
            'life_quote_itp60' => false,
            'life_quote_doencas_graves' => false,
            'life_quote_update_capital' => false,
        ];
    }
}
