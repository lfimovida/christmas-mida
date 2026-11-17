<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\BpstatProvider;
use App\Services\DynamicSettings\DreProvider;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Mockery;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DynamicFinancialSettingsRefreshTest extends TestCase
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

    private function proposal(array $overrides = [])
    {
        return app(DynamicSettingService::class)->record(array_replace([
            'provider' => 'bpstat', 'variable_key' => 'rates.euribor_6m', 'unit' => 'percent',
            'value' => '2.8500', 'source_identifier' => '13168438',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168438',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ], $overrides));
    }

    public function test_decision_endpoint_enforces_authorization_for_valid_and_missing_ids(): void
    {
        $proposal = $this->proposal();
        $plain = $this->user('User');

        $this->actingAs($plain)->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'approve'])
            ->assertForbidden();
        $this->actingAs($plain)->post(route('admin.dynamic-settings.decide', 999999), ['action' => 'approve'])
            ->assertForbidden();
        $this->actingAs($this->user('SuperAdmin'))
            ->post(route('admin.dynamic-settings.decide', 999999), ['action' => 'approve'])
            ->assertNotFound();
    }

    public function test_notification_link_after_decision_shows_resolved_status(): void
    {
        $actor = $this->user('SuperAdmin');
        $proposal = $this->proposal();
        $notification = $actor->fresh()->notifications()->firstOrFail();

        $this->actingAs($actor)->post(route('admin.dynamic-settings.decide', $proposal->id), ['action' => 'reject'])
            ->assertRedirect();
        $this->actingAs($actor)->get($notification->data['data']['url'])
            ->assertInertia(fn ($page) => $page
                ->where('selectedProposal', $proposal->id)
                ->where('proposals.data.0.id', $proposal->id)
                ->where('proposals.data.0.status', 'rejected'));
    }

    public function test_owner_can_read_own_notification_after_foreign_read_is_rejected(): void
    {
        $owner = $this->user('CEO');
        $other = $this->user('CEO');
        config(['dynamic_financial_settings.recipient_user_ids' => [$owner->id]]);
        $this->proposal();
        $notification = $owner->fresh()->notifications()->firstOrFail();

        $this->actingAs($other)->post(route('notifications.mark-read', $notification->id))->assertNotFound();
        $this->actingAs($owner)->post(route('notifications.mark-read', $notification->id))->assertRedirect();
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_scheduler_uses_three_hour_overlap_expiry(): void
    {
        $event = collect(Schedule::events())->first(fn ($event) => str_contains($event->command ?? '', 'settings:detect-external'));
        $this->assertNotNull($event);
        $this->assertSame(180, $event->expiresAt);
        $this->assertTrue($event->mutex->create($event));
        $this->assertTrue($event->mutex->exists($event));
        $this->assertFalse($event->mutex->create($event));
        $event->mutex->forget($event);
        $this->assertFalse($event->mutex->exists($event));
    }

    public function test_bpstat_failure_does_not_prevent_other_series_or_dre_and_does_not_log_payload(): void
    {
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average', 'dynamic_financial_settings.dre_enabled' => true]);
        Log::spy();
        $bpstat = Mockery::mock(BpstatProvider::class);
        $bpstat->shouldReceive('fetch')->with('rates.euribor_6m')->andThrow(new \RuntimeException('secret response body'));
        $bpstat->shouldReceive('fetch')->with('rates.euribor_12m')->andReturn($this->observation([
            'variable_key' => 'rates.euribor_12m', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
        ]));
        $dre = Mockery::mock(DreProvider::class);
        $dre->shouldReceive('observations')->once()->andReturn([]);
        $this->app->instance(BpstatProvider::class, $bpstat);
        $this->app->instance(DreProvider::class, $dre);

        $this->artisan('settings:detect-external')->assertExitCode(1);
        $this->assertDatabaseHas('external_setting_observations', ['variable_key' => 'rates.euribor_12m']);
        $this->assertDatabaseHas('external_setting_observations', ['variable_key' => 'vh_default_euribor']);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 2);
        $this->assertSame(2.75, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
        Log::shouldHaveReceived('warning')->with('Variáveis dinâmicas: recolha BPstat falhou', [
            'variable' => 'rates.euribor_6m', 'error_type' => \RuntimeException::class,
        ])->once();
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_dynamic_setting_proposal_sends_no_email(): void
    {
        Mail::fake();
        $this->user('CEO');
        $this->proposal();
        $this->assertDatabaseCount('notifications', 1);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    private function observation(array $overrides = []): array
    {
        return array_replace([
            'provider' => 'bpstat', 'variable_key' => 'rates.euribor_6m', 'unit' => 'percent',
            'value' => '2.8500', 'source_identifier' => '13168438',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168438',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ], $overrides);
    }
}
