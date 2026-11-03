<?php

namespace Tests\Feature;

use App\Models\AcademyModule;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Support\Features;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100597 — flags de go-live, desligadas por omissão:
 * ACADEMY_VIDEO_GENERATION_ENABLED e DYNAMIC_FINANCIAL_SETTINGS_ENABLED.
 */
class GoLiveFlagsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function scheduled(string $needle)
    {
        return collect(Schedule::events())->first(fn ($e) => str_contains($e->command ?? '', $needle));
    }

    public function test_both_flags_are_off_by_default(): void
    {
        $this->assertFalse(Features::academyVideoGeneration());
        $this->assertFalse(Features::dynamicFinancialSettings());
    }

    // ---- vídeo da Academia ----

    public function test_video_off_hides_the_panel_data_and_answers_404_on_store_and_retry(): void
    {
        $director = $this->user('AcademyDirector');
        $module = AcademyModule::create(['nome' => 'Dia 4', 'tipo' => 'consultor', 'ordem' => 0]);

        $this->actingAs($director)->get(route('academy.modules.edit', $module->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('videoGenerationEnabled', false)
                ->where('videoGeneratorConfigured', false)
                ->where('videoGenerations', []));

        $this->actingAs($director)->post(route('academy.modules.video-generations.store', $module->id), [
            'titulo' => 'x', 'script' => 'y',
        ])->assertNotFound();
        $this->actingAs($director)->post(route('academy.modules.video-generations.retry', [$module->id, 1]))
            ->assertNotFound();
        $this->assertDatabaseCount('academy_video_generations', 0);
    }

    public function test_video_on_shows_the_panel_and_accepts_requests(): void
    {
        config(['features.academy_video_generation' => true]);
        $director = $this->user('AcademyDirector');
        $module = AcademyModule::create(['nome' => 'Dia 4', 'tipo' => 'consultor', 'ordem' => 0]);

        $this->actingAs($director)->get(route('academy.modules.edit', $module->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('videoGenerationEnabled', true));

        $this->actingAs($director)->post(route('academy.modules.video-generations.store', $module->id), [
            'titulo' => 'ITA', 'script' => 'Olá!',
        ])->assertRedirect();
        $this->assertDatabaseCount('academy_video_generations', 1);
    }

    public function test_video_sync_is_scheduled_only_when_the_flag_is_on(): void
    {
        $event = $this->scheduled('academy:video-generations-sync');
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass($this->app));

        config(['features.academy_video_generation' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_the_video_ready_email_type_is_created_disabled(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);

        $type = EmailNotificationType::where('key', 'academy_video_ready')->firstOrFail();
        $this->assertFalse((bool) EmailNotificationSetting::where('email_notification_type_id', $type->id)->firstOrFail()->is_enabled);
    }

    // ---- variáveis financeiras dinâmicas ----

    public function test_dynamic_off_page_and_decide_answer_404_and_the_link_is_hidden(): void
    {
        $ceo = $this->user('CEO');
        $this->withoutVite();

        $this->actingAs($ceo)->get(route('admin.dynamic-settings.index'))->assertNotFound();
        $this->actingAs($ceo)->post(route('admin.dynamic-settings.decide', 1), ['action' => 'approve'])->assertNotFound();

        $this->actingAs($ceo)->get(route('admin.credit-simulator-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('dynamicSettingsEnabled', false));
    }

    public function test_dynamic_on_page_works_and_the_link_is_shown(): void
    {
        config(['features.dynamic_financial_settings' => true]);
        $ceo = $this->user('CEO');
        $this->withoutVite();

        $this->actingAs($ceo)->get(route('admin.dynamic-settings.index'))->assertOk();
        $this->actingAs($ceo)->get(route('admin.credit-simulator-settings.index'))
            ->assertInertia(fn ($page) => $page->where('dynamicSettingsEnabled', true));
    }

    public function test_dynamic_detection_is_scheduled_only_when_on_and_the_command_does_nothing_when_off(): void
    {
        $event = $this->scheduled('settings:detect-external');
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass($this->app));

        Notification::fake();
        $this->artisan('settings:detect-external')->assertExitCode(0);
        $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
        $this->assertDatabaseCount('external_setting_observations', 0);
        Notification::assertNothingSent();

        config(['features.dynamic_financial_settings' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
