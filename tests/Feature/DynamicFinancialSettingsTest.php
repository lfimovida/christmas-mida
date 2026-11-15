<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DynamicFinancialSettingsTest extends TestCase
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
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function observation(array $overrides = []): array
    {
        return array_replace([
            'provider' => 'bpstat', 'variable_key' => 'rates.euribor_6m', 'unit' => 'percent',
            'value' => '2.8500', 'source_identifier' => '13168438',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168438',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'), 'publication_date' => null,
            'fetched_at' => now('UTC'), 'metadata' => ['frequency' => 'monthly_average'],
        ], $overrides);
    }

    public function test_record_creates_one_pending_proposal_without_writing_settings_and_is_idempotent(): void
    {
        $this->user('CEO');
        $this->user('SuperAdmin');
        $service = app(DynamicSettingService::class);
        $before = CreditSimulatorSettings::version();
        $proposal = $service->record($this->observation());

        $this->assertNotNull($proposal);
        $this->assertSame('pending', $proposal->status);
        $this->assertSame($before, CreditSimulatorSettings::version());
        $this->assertDatabaseCount('external_setting_observations', 1);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 1);
        $this->assertDatabaseCount('notifications', 2);
        $duplicate = $service->record($this->observation());
        $this->assertSame($proposal->id, $duplicate?->id);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 1);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_approval_applies_value_and_audits_source_user_and_date(): void
    {
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation());
        $user = $this->user();

        $this->assertSame('approved', $service->decide($proposal->id, $user, 'approve'));
        $this->assertSame(2.85, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
        $this->assertDatabaseHas('credit_simulator_setting_audits', ['changed_by' => $user->id]);
        $this->assertDatabaseHas('dynamic_setting_change_proposals', ['id' => $proposal->id, 'status' => 'approved']);
        $this->assertSame('approved', $proposal->fresh()->status);
        $audit = \App\Models\CreditSimulatorSettingAudit::latest('id')->first();
        $this->assertSame(2.75, $audit->old_values['rates.euribor_6m']);
        $this->assertSame(2.85, $audit->new_values['rates.euribor_6m']);
        $this->assertStringContainsString('https://bpstat.bportugal.pt/serie/13168438', $audit->summary);
        $this->assertStringContainsString($proposal->observation->reference_date->format('Y-m-d'), $audit->summary);
        $this->assertSame($user->id, $proposal->fresh()->decided_by);
        $this->assertNotNull($proposal->fresh()->decided_at);
    }

    public function test_reject_does_not_apply_and_duplicate_decision_is_conflict(): void
    {
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation());
        $user = $this->user();
        $this->assertSame('rejected', $service->decide($proposal->id, $user, 'reject', 'incorreta'));
        $this->assertSame(2.75, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->decide($proposal->id, $user, 'reject');
    }

    public function test_stale_manual_write_and_newer_observation_cannot_apply(): void
    {
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation());
        CreditSimulatorSettings::put(['rates.euribor_6m' => 3.1], null);
        $this->assertSame('stale', $service->decide($proposal->id, $this->user(), 'approve'));

        $service = app(DynamicSettingService::class);
        $old = $service->record($this->observation([
            'variable_key' => 'rates.euribor_12m', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonths(2)->format('Y-m-d'),
        ]));
        $newer = $service->record($this->observation([
            'variable_key' => 'rates.euribor_12m', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonth()->format('Y-m-d'), 'value' => '2.8600',
        ]));
        $this->assertNotNull($old);
        $this->assertNotNull($newer);
        $this->assertSame('stale', $service->decide($old->id, $this->user(), 'approve'));
    }

    public static function euriborRates(): array
    {
        return [
            '6m' => ['rates.euribor_6m', '13168438', 2.75],
            '12m' => ['rates.euribor_12m', '13168437', 2.95],
        ];
    }

    #[DataProvider('euriborRates')]
    public function test_same_second_aba_invalidates_a_rate_proposal_and_rechecking_can_be_approved(string $key, string $source, float $baseline): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-23 10:00:00', config('app.timezone')));
        $actor = $this->user();
        CreditSimulatorSettings::put([$key => $baseline], $actor->id);
        $service = app(DynamicSettingService::class);
        $observation = $this->observation([
            'variable_key' => $key, 'source_identifier' => $source,
            'source_url' => 'https://bpstat.bportugal.pt/serie/'.$source,
        ]);
        $proposal = $service->record($observation);
        $before = DB::table('credit_simulator_settings')->where('key', $key)->first();

        CreditSimulatorSettings::put([$key => 3.1], $actor->id);
        CreditSimulatorSettings::put([$key => $baseline], $actor->id);
        $after = DB::table('credit_simulator_settings')->where('key', $key)->first();
        $this->assertSame($before->value, $after->value);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame($before->updated_by, $after->updated_by);
        $audits = DB::table('credit_simulator_setting_audits')->count();

        $this->assertSame('stale', $service->decide($proposal->id, $actor, 'approve'));
        $this->assertEquals($after, DB::table('credit_simulator_settings')->where('key', $key)->first());
        $this->assertDatabaseCount('credit_simulator_setting_audits', $audits);
        $this->assertNull($proposal->fresh()->applied_value);
        $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        $this->assertNotNull($proposal->fresh()->decided_at);

        $new = $service->record($observation);
        $this->assertNotSame($proposal->id, $new->id);
        $this->assertNotSame($proposal->current_version, $new->current_version);
        $this->assertSame($new->id, $service->record($observation)->id);
        $this->assertSame('approved', $service->decide($new->id, $actor, 'approve'));
        $this->assertSame(2.85, (float) CreditSimulatorSettings::all()[$key]);
        $this->assertDatabaseCount('credit_simulator_setting_audits', $audits + 1);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 2);
    }

    #[DataProvider('euriborRates')]
    public function test_manual_http_same_second_aba_invalidates_a_rate_proposal(string $key, string $source, float $baseline): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-23 10:00:00', config('app.timezone')));
        $actor = $this->user();
        CreditSimulatorSettings::put([$key => $baseline], $actor->id);
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation([
            'variable_key' => $key, 'source_identifier' => $source,
            'source_url' => 'https://bpstat.bportugal.pt/serie/'.$source,
        ]));
        $before = DB::table('credit_simulator_settings')->where('key', $key)->first();
        $defaults = CreditSimulatorSettings::defaults();
        $field = str_replace('rates.', '', $key);
        foreach ([3.1, $baseline] as $value) {
            $this->actingAs($actor)->put(route('admin.credit-simulator-settings.update'), [
                'version' => CreditSimulatorSettings::version(),
                'imt_hpp_continente' => $defaults['imt_hpp_continente'],
                'imt_confirmed' => false, 'selo' => $defaults['selo'],
                'taeg_enabled' => $defaults['taeg_enabled'], 'taeg_charges' => $defaults['taeg_charges'],
                'show_total_cost_public' => true, 'simulador_publico_ativo' => $defaults['simulador_publico_ativo'],
                $field => $value,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $after = DB::table('credit_simulator_settings')->where('key', $key)->first();
        $this->assertSame($before->value, $after->value);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame($before->updated_by, $after->updated_by);
        $audits = DB::table('credit_simulator_setting_audits')->count();
        $this->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])
            ->assertRedirect()->assertSessionHas('warning', 'A proposta ficou desatualizada e não foi aplicada.');
        $this->assertSame('stale', $proposal->fresh()->status);
        $this->assertEquals($after, DB::table('credit_simulator_settings')->where('key', $key)->first());
        $this->assertDatabaseCount('credit_simulator_setting_audits', $audits);
        $this->assertNull($proposal->fresh()->applied_value);
    }

    public function test_dre_review_requires_note_and_never_applies_settings(): void
    {
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation([
            'provider' => 'dre', 'variable_key' => 'imt_hpp_continente', 'unit' => 'review_required',
            'value' => null, 'source_identifier' => 'diploma-2026',
            'source_url' => 'https://files.diariodarepublica.pt/1s/2026/09/18000/0000100002.pdf',
            'metadata' => ['evidence' => 'artigo 3.º', 'raw_hash' => str_repeat('a', 64), 'effective_date' => null],
        ]));
        $actor = $this->user();
        try {
            app(DynamicSettingService::class)->decide($proposal->id, $actor, 'review');
            $this->fail('A DRE review without a note should fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }
        $this->assertSame('reviewed', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'review', 'Revisto no diploma.'));
        $this->assertSame(2.75, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
    }

    public function test_roles_and_recipient_view_access_are_enforced(): void
    {
        $service = app(DynamicSettingService::class);
        $plain = $this->user('User');
        $this->assertFalse($service->canView($plain));
        $this->assertFalse($service->canDecide($plain));
        config(['dynamic_financial_settings.recipient_user_ids' => [$plain->id]]);
        $this->assertTrue($service->canView($plain));
        $this->assertFalse($service->canDecide($plain));
    }

    public function test_disabled_frequency_blocks_approval(): void
    {
        config(['dynamic_financial_settings.euribor_frequency' => null]);
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DynamicSettingService::class)->decide($proposal->id, $this->user(), 'approve');
    }

    public function test_observation_schema_has_required_unique_indexes_and_no_foreign_keys(): void
    {
        $indexes = collect(DB::select('SHOW INDEX FROM external_setting_observations'))->pluck('Key_name')->unique();
        $this->assertTrue($indexes->contains('external_setting_observations_fingerprint_unique'));
        $proposalIndexes = collect(DB::select('SHOW INDEX FROM dynamic_setting_change_proposals'))->pluck('Key_name')->unique();
        $this->assertTrue($proposalIndexes->contains('dynamic_setting_proposal_baseline_unique'));
        $this->assertSame([], DB::select("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('external_setting_observations','dynamic_setting_change_proposals') AND REFERENCED_TABLE_NAME IS NOT NULL"));
    }

    public function test_equal_value_saves_an_observation_without_proposal_or_notification(): void
    {
        $this->assertNull(app(DynamicSettingService::class)->record($this->observation(['value' => '2.7500'])));
        $this->assertDatabaseCount('external_setting_observations', 1);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_notification_recipient_can_read_but_cannot_decide_via_backend(): void
    {
        $plain = $this->user('User');
        $this->actingAs($plain)->get(route('admin.dynamic-settings.index'))->assertForbidden();
        config(['dynamic_financial_settings.recipient_user_ids' => [$plain->id]]);
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $this->assertCount(1, $plain->fresh()->notifications);
        $notification = $plain->fresh()->notifications->first();
        $this->assertSame(route('admin.dynamic-settings.index', ['proposal' => $proposal->id]), $notification->data['data']['url']);
        $this->assertSame('dynamic_financial_setting', $notification->data['type']);
        $this->get(route('admin.dynamic-settings.index'))->assertOk();
        $this->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])->assertForbidden();
        $this->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'reject'])->assertForbidden();
        $this->assertSame('pending', $proposal->fresh()->status);
    }

    public function test_authorized_http_decision_applies_once_and_unauthenticated_requests_redirect(): void
    {
        $this->get(route('admin.dynamic-settings.index'))->assertRedirect(route('login'));
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $this->actingAs($this->user('SuperAdmin'))
            ->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])->assertRedirect();
        $this->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])->assertStatus(409);
        $this->assertDatabaseCount('credit_simulator_setting_audits', 1);
    }

    public function test_rechecking_after_stale_creates_one_proposal_for_the_new_baseline(): void
    {
        $service = app(DynamicSettingService::class);
        $old = $service->record($this->observation());
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.8], null);
        $this->assertSame('stale', $service->decide($old->id, $this->user(), 'approve'));
        $new = $service->record($this->observation());
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(2.8, $new->current_value);
        $this->assertSame($new->id, $service->record($this->observation())->id);
        $this->assertSame('approved', $service->decide($new->id, $this->user(), 'approve'));
    }

    public function test_unrelated_setting_changes_do_not_invalidate_a_rate_proposal(): void
    {
        $service = app(DynamicSettingService::class);
        $proposal = $service->record($this->observation());
        CreditSimulatorSettings::put(['rates.euribor_12m' => 3.1], null);
        $this->assertSame('approved', $service->decide($proposal->id, $this->user(), 'approve'));
    }

    public function test_dre_values_cannot_be_approved_and_rejection_does_not_update_fiscal_configuration(): void
    {
        $service = app(DynamicSettingService::class);
        $before = CreditSimulatorSettings::all();
        $proposal = $service->record($this->observation([
            'provider' => 'dre', 'variable_key' => 'selo', 'unit' => 'review_required', 'value' => null,
            'source_identifier' => 'Lei n.º 1/2026',
            'source_url' => 'https://files.diariodarepublica.pt/1s/2026/09/18000/0000100002.pdf',
            'metadata' => ['evidence' => 'Imposto do Selo', 'raw_hash' => str_repeat('a', 64), 'effective_date' => null],
        ]));
        $this->actingAs($this->user())->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])->assertStatus(422);
        $this->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'reject', 'note' => 'Sem alteração aplicável'])->assertRedirect();
        $this->assertSame($before, CreditSimulatorSettings::all());
        $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
    }

    public function test_dates_are_preserved_in_lisbon_and_notification_is_database_only(): void
    {
        $proposal = app(DynamicSettingService::class)->record($this->observation(['fetched_at' => '2026-09-28T00:30:00Z']));
        $observation = $proposal->observation->fresh();
        $this->assertSame('2026-09-28T00:30:00.000000Z', $observation->fetched_at->toISOString());
        $this->assertSame($this->observation()['reference_date'], $observation->toArray()['reference_date']);
        $notification = new \App\Notifications\DynamicSettingChangeNotification($proposal);
        $this->assertSame(['database'], $notification->via($this->user()));
    }
}
