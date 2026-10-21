<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\WorkerClient;
use App\Support\MidaMeetingAccess;
use App\Support\ProcessEmailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaMeetingPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    private function meeting(int $days): MidaMeeting
    {
        return MidaMeeting::create([
            'uuid' => (string) Str::uuid(), 'title' => 'Synthetic phase 2',
            'platform' => 'meet', 'status' => 'ended', 'variant' => 'web_4_core',
            'ended_at' => now()->subDays($days), 'callback_token_hash' => hash('sha256', 'synthetic'),
            'minutes' => '# Current minutes', 'previous_minutes' => '# Historical minutes',
        ]);
    }

    public function test_purge_reaches_superseded_generations_and_interrupted_copies_without_current_paths(): void
    {
        $expired = $this->meeting(100);
        $recent = $this->meeting(20);
        $month = $this->meeting(40);
        $disk = Storage::disk('local');
        foreach ([$expired, $recent, $month] as $meeting) {
            foreach (['recording.mp4', 'transcript.txt', 'old/recording-'.str_repeat('a', 64).'.webm',
                'old/transcript-'.str_repeat('b', 64).'.json.'.Str::uuid().'.part', 'minutes.md'] as $file) {
                $disk->put($meeting->storageDir().'/'.$file, 'synthetic');
            }
        }
        $this->artisan('mida-meetings:purge --dry-run')->assertSuccessful();
        self::assertCount(5, $disk->allFiles($expired->storageDir()));
        self::assertNull($expired->fresh()->data_purged_at);
        $this->artisan('mida-meetings:purge')->assertSuccessful();
        self::assertSame([$expired->storageDir().'/minutes.md'], $disk->allFiles($expired->storageDir()));
        self::assertCount(3, $disk->allFiles($month->storageDir()));
        self::assertCount(5, $disk->allFiles($recent->storageDir()));
        self::assertSame('# Current minutes', $expired->fresh()->minutes);
        self::assertSame('# Historical minutes', $expired->fresh()->previous_minutes);
        $this->postJson('/api/mida-meet/'.$expired->uuid.'/minutes',
            ['generation' => $expired->generation, 'minutes_text' => 'late'], ['Authorization' => 'Bearer synthetic'])->assertStatus(410);
        self::assertSame('# Current minutes', $expired->fresh()->minutes);
    }

    public function test_copy_deletion_failure_preserves_evidence_and_retries_on_the_next_purge(): void
    {
        $meeting = $this->meeting(100);
        $path = $meeting->storageDir().'/old/transcript.txt';
        Storage::disk('local')->put($path, 'synthetic');
        $artifacts = new class(new WorkerClient) extends MeetingArtifacts
        {
            public function deleteFile(?string $path): bool
            {
                return false;
            }
        };
        $this->app->instance(MeetingArtifacts::class, $artifacts);
        $this->artisan('mida-meetings:purge')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        self::assertNotNull($meeting->fresh()->data_purged_at);
        $this->app->instance(MeetingArtifacts::class, new MeetingArtifacts(new WorkerClient));
        $this->artisan('mida-meetings:purge')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_historical_null_generation_cannot_accept_callbacks_or_copy_artifacts(): void
    {
        $meeting = $this->meeting(10);
        $meeting->forceFill(['generation' => null])->save();
        foreach (['state' => ['status' => 'live'], 'minutes' => ['minutes_text' => 'late'],
            'events' => ['events' => [['seq' => 1, 'kind' => 'transcript', 'text' => 'late']]]] as $endpoint => $body) {
            $this->postJson('/api/mida-meet/'.$meeting->uuid.'/'.$endpoint,
                ['generation' => (string) Str::uuid()] + $body, ['Authorization' => 'Bearer synthetic'])->assertStatus(409);
        }
        self::assertFalse((new MeetingArtifacts(new WorkerClient))->copyFromWorker($meeting));
        Http::assertNothingSent();
        self::assertNull($meeting->fresh()->generation);
        self::assertSame('# Current minutes', $meeting->fresh()->minutes);
        self::assertSame(0, $meeting->events()->count());
    }

    public function test_general_settings_keep_email_and_meeting_access_independent_and_preserve_omitted_fields(): void
    {
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $ceo = User::factory()->create(['email_verified_at' => now()]);
        $ceo->assignRole('CEO');
        $payload = ['cc_upload_mandatory' => true, 'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true, 'life_quote_doencas_graves' => true, 'life_quote_update_capital' => true,
            'mida_visible_roles' => ['CEO']];
        GeneralSetting::setValue(MidaMeetingAccess::SETTING_KEY, ['CEO', 'CreditManager']);
        GeneralSetting::setValue(ProcessEmailAccess::SETTING_KEY, ['CEO']);
        $this->actingAs($ceo)->get(route('admin.general-settings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('processEmailAccess.current', ['CEO'])
                ->where('midaMeetingsAccess.current', ['CEO', 'CreditManager']));
        $this->putJson(route('admin.general-settings.update'), $payload)->assertSessionHasNoErrors();
        self::assertSame(['CEO', 'CreditManager'], MidaMeetingAccess::roles());
        self::assertSame(['CEO'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        $this->putJson(route('admin.general-settings.update'), $payload + ['mida_meetings_access_roles' => []])->assertSessionHasNoErrors();
        self::assertSame([], MidaMeetingAccess::roles());
        self::assertSame(['CEO'], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        $this->putJson(route('admin.general-settings.update'), $payload + ['process_email_access_roles' => []])->assertSessionHasNoErrors();
        self::assertSame([], GeneralSetting::getValue(ProcessEmailAccess::SETTING_KEY));
        self::assertSame([], MidaMeetingAccess::roles());
        $this->actingAs($ceo)->get(route('mida-meetings.index'))->assertForbidden();
    }
}
