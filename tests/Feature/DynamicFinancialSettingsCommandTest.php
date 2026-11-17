<?php

namespace Tests\Feature;

use App\Services\DynamicSettings\BpstatProvider;
use App\Services\DynamicSettings\DreProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DynamicFinancialSettingsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
    }

    public function test_disabled_sources_do_not_fetch_or_create_proposals(): void
    {
        config(['dynamic_financial_settings.euribor_frequency' => null, 'dynamic_financial_settings.dre_enabled' => false]);
        $bpstat = Mockery::mock(BpstatProvider::class);
        $bpstat->shouldNotReceive('fetch');
        $dre = Mockery::mock(DreProvider::class);
        $dre->shouldNotReceive('observations');
        $this->app->instance(BpstatProvider::class, $bpstat);
        $this->app->instance(DreProvider::class, $dre);
        $this->artisan('settings:detect-external')->assertExitCode(0);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
    }

    public function test_provider_failure_returns_failure_without_applying_settings(): void
    {
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average', 'dynamic_financial_settings.dre_enabled' => false]);
        Log::spy();
        $bpstat = Mockery::mock(BpstatProvider::class);
        $bpstat->shouldReceive('fetch')->andThrow(new \RuntimeException('SYNTHETIC_REMOTE_BODY_MUST_NOT_BE_LOGGED'));
        $this->app->instance(BpstatProvider::class, $bpstat);
        $this->artisan('settings:detect-external')->assertExitCode(1);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
        foreach (['rates.euribor_6m', 'rates.euribor_12m'] as $key) {
            Log::shouldHaveReceived('warning')->with('Variáveis dinâmicas: recolha BPstat falhou', [
                'variable' => $key, 'error_type' => \RuntimeException::class,
            ])->once();
        }
    }

    public function test_repeated_commands_create_no_duplicate_proposals_or_notifications(): void
    {
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $recipient = \App\Models\User::factory()->create();
        $recipient->assignRole('CEO');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average', 'dynamic_financial_settings.dre_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            '*series/*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/metadata.json')), true)),
            '*13168438*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/13168438.json')), true)),
            '*13168437*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/13168437.json')), true)),
        ]);
        $version = \App\Services\CreditSimulatorSettings::version();
        $this->artisan('settings:detect-external')->assertExitCode(0);
        $this->artisan('settings:detect-external')->assertExitCode(0);
        // Two sources, metadata + data each, across two detector runs.
        Http::assertSentCount(8);
        $this->assertDatabaseCount('external_setting_observations', 3);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 3);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertSame('2.217', \App\Models\GeneralSetting::getValue('vh_default_euribor'));
        $credit = \App\Models\ExternalSettingObservation::where('variable_key', 'rates.euribor_12m')->firstOrFail();
        $housing = \App\Models\ExternalSettingObservation::where('variable_key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame($credit->source_identifier, $housing->source_identifier);
        $this->assertSame($credit->reference_date->toDateString(), $housing->reference_date->toDateString());
        $this->assertSame($credit->value, $housing->metadata['source_value']);
        $this->assertSame($version, \App\Services\CreditSimulatorSettings::version());
    }

    public function test_scheduler_has_daily_overlap_protection_and_lisbon_timezone(): void
    {
        $events = collect(Schedule::events())->filter(fn ($event) => str_contains($event->command ?? '', 'settings:detect-external'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertSame('30 18 * * *', $event->expression);
    }
}
