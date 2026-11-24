<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\MidaMeet\MeetingCapture;
use App\Services\MidaMeet\MeetingInformation;
use App\Services\MidaMeet\MeetingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MidaMeetingCaptureControlTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private User $other;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['CEO', 'Consultant', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->ceo = $this->user('CEO');
        $this->other = $this->user('Consultant');
        $this->super = $this->user('SuperAdmin');
        config(['services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => 'secret']);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $u->assignRole($role);

        return $u;
    }

    private function meeting(string $status = 'live'): MidaMeeting
    {
        return MidaMeeting::create(['uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(), 'title' => 'Teste', 'platform' => 'zoom', 'join_url' => 'https://zoom.us/j/1', 'variant' => 'web_gpu', 'requested_by' => $this->ceo->id, 'status' => $status, 'muted' => false, 'suggestions_enabled' => true, 'callback_token_hash' => hash('sha256', 'callback')]);
    }

    private function prepareInformation(MidaMeeting $meeting): void
    {
        \Tests\Fixtures\MidaMeetingNotificationFake::install();
        MeetingInformation::prepare($meeting, $this->ceo, [$this->ceo->email], true);
    }

    public function test_capture_snapshot_is_idempotent_and_rejects_stale_conflict_and_reopen(): void
    {
        $meeting = $this->meeting();
        $this->prepareInformation($meeting);
        MeetingState::apply($meeting, ['generation' => $meeting->generation, 'status' => 'live', 'capture' => ['mode' => 'controlled', 'state' => 'capturing', 'revision' => 2, 'generation' => $meeting->generation, 'reason' => 'approved', 'provider_confirmed' => true]]);
        $count = $meeting->events()->where('kind', 'state')->count();
        MeetingState::apply($meeting, ['generation' => $meeting->generation, 'status' => 'live', 'capture' => ['mode' => 'controlled', 'state' => 'capturing', 'revision' => 2, 'generation' => $meeting->generation, 'reason' => 'approved', 'provider_confirmed' => true]]);
        $this->assertSame($count, $meeting->events()->where('kind', 'state')->count());
        MeetingState::apply($meeting, ['generation' => $meeting->generation, 'status' => 'live', 'capture' => ['mode' => 'controlled', 'state' => 'authorized', 'revision' => 1, 'generation' => $meeting->generation, 'provider_confirmed' => true]]);
        $this->assertSame('capturing', \App\Services\MidaMeet\MeetingCapture::current($meeting)['state']);
        MeetingState::apply($meeting, ['generation' => $meeting->generation, 'status' => 'live', 'capture' => ['mode' => 'controlled', 'state' => 'authorized', 'revision' => 2, 'generation' => $meeting->generation, 'provider_confirmed' => false]]);
        $this->assertSame('blocked', \App\Services\MidaMeet\MeetingCapture::current($meeting)['state']);
        $this->assertStringNotContainsString('secret', (string) $meeting->events()->latest('id')->value('text'));
    }

    public function test_owner_can_request_stop_and_forged_fields_are_not_forwarded(): void
    {
        $meeting = $this->meeting();
        $this->prepareInformation($meeting);
        Http::fake(fn () => Http::response(['ok' => true], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'start_capture', 'retry_key' => 'stable', 'valid' => true, 'evidence' => 'forged'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'start_capture' && $r['generation'] === $meeting->generation && $r['request_id'] === 'stable' && ! isset($r['valid']) && ! isset($r['evidence']) && ! isset($r['text']));
    }

    public function test_non_owner_and_superadmin_cannot_control_private_meeting_and_http423_is_propagated(): void
    {
        $meeting = $this->meeting();
        $this->prepareInformation($meeting);
        $this->actingAs($this->other)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'start_capture'])->assertForbidden();
        $this->actingAs($this->super)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'start_capture'])->assertForbidden();
        Http::fake(fn () => Http::response(['error' => 'provider_pre_capture_unverified'], 423));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'start_capture'])->assertSessionHas('error');
    }

    public function test_stop_capture_remains_available_after_meeting_ended(): void
    {
        $meeting = $this->meeting('ended');
        Http::fake(fn () => Http::response(['ok' => true], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop-1'])->assertSessionHas('success');
    }

    public function test_capture_callbacks_are_delivery_idempotent_and_cannot_reopen_a_blocked_generation(): void
    {
        $meeting = $this->meeting();
        $token = $meeting->issueCallbackToken();
        $meeting->save();
        $snapshot = ['mode' => 'controlled', 'state' => 'awaiting_authorization', 'revision' => 1,
            'generation' => $meeting->generation, 'reason' => null, 'provider_confirmed' => false,
            'participantIds' => ['must-not-persist'], 'evidence' => 'must-not-persist'];
        $data = ['status' => 'live', 'generation' => $meeting->generation, 'capture' => $snapshot];
        $url = route('mida-meet.callback.state', $meeting->uuid);
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Mida-Meet-Delivery' => 'capture:1'];
        $this->postJson($url, $data, $headers)->assertOk();
        $this->postJson($url, $data, $headers)->assertOk();
        $this->assertSame(1, $meeting->events()->where('text', 'like', '{"type":"capture_control"%')->count());
        $this->assertStringNotContainsString('must-not-persist', (string) $meeting->events()->value('text'));
        $blocked = [...$snapshot, 'state' => 'blocked', 'revision' => 2, 'reason' => 'uncovered_participant'];
        $this->postJson($url, [...$data, 'capture' => $blocked], [...$headers, 'X-Mida-Meet-Delivery' => 'capture:2'])->assertOk();
        $this->postJson($url, [...$data, 'capture' => [...$snapshot, 'state' => 'capturing', 'provider_confirmed' => true, 'revision' => 999]],
            [...$headers, 'X-Mida-Meet-Delivery' => 'capture:3'])->assertOk();
        $this->assertSame('blocked', MeetingCapture::current($meeting)['state']);
        $this->postJson($url, [...$data, 'generation' => (string) Str::uuid()], [...$headers, 'X-Mida-Meet-Delivery' => 'capture:foreign'])->assertStatus(409);
        $this->assertSame('blocked', MeetingCapture::current($meeting)['state']);
    }

    public function test_new_generation_never_inherits_the_previous_capture_snapshot(): void
    {
        $meeting = $this->meeting();
        MeetingState::apply($meeting, ['status' => 'live', 'generation' => $meeting->generation, 'capture' => [
            'mode' => 'controlled', 'generation' => $meeting->generation, 'state' => 'capturing', 'revision' => 20, 'provider_confirmed' => true,
        ]]);
        $meeting->forceFill(['generation' => (string) Str::uuid()])->save();
        $this->assertFalse(MeetingCapture::current($meeting)['provider_confirmed']);
        MeetingState::apply($meeting, ['status' => 'live', 'generation' => $meeting->generation, 'capture' => [
            'mode' => 'controlled', 'generation' => $meeting->generation, 'state' => 'joining', 'revision' => 1, 'provider_confirmed' => false,
        ]]);
        $this->assertSame('joining', MeetingCapture::current($meeting)['state']);
    }

    public function test_operational_role_alone_cannot_control_another_users_meeting(): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_meetings_access_roles'], ['value' => json_encode(['CEO', 'Consultant']), 'type' => 'json']);
        $meeting = $this->meeting();
        $owner = $this->user('Consultant');
        $meeting->forceFill(['requested_by' => $owner->id])->save();
        Http::fake(fn () => Http::response(['ok' => true], 200));
        $this->actingAs($this->other)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop'])->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop'])->assertSessionHas('success');
    }

    /** LF-100740 L1: released by the worker, the stop is refused here and the worker is not asked. */
    public function test_stop_capture_after_release_is_refused_without_calling_the_worker(): void
    {
        foreach (['ended', 'failed'] as $status) {
            foreach ([['worker_released_at' => now()], ['worker_released_at' => now(), 'data_purged_at' => now()]] as $fill) {
                $meeting = $this->meeting($status);
                $meeting->forceFill($fill)->save();
                Http::fake(fn () => Http::response(['ok' => true], 200));
                $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop-1'])
                    ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Não é possível interromper a captação nesta página porque a reunião já foi libertada pelo serviço.'));
                Http::assertNothingSent();
                // The existing access check still runs first, and nothing reaches the worker either.
                $this->actingAs($this->other)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture'])->assertForbidden();
                Http::assertNothingSent();
            }
        }
    }

    /** Purged data does not remove the emergency stop: the worker may still hold the meeting. Nothing is stored again. */
    public function test_stop_capture_with_purged_data_still_reaches_the_worker_and_stores_nothing(): void
    {
        $meeting = $this->meeting('ended');
        $meeting->forceFill(['data_purged_at' => now(), 'participants' => null, 'join_url' => null])->save();
        Http::fake(fn () => Http::response(['ok' => true, 'capture' => ['state' => 'stopped'], 'participants' => ['Ana']], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop-p'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'stop_capture' && $r['generation'] === $meeting->generation && $r['request_id'] === 'stop-p'
            && array_keys($r->data()) === ['action', 'generation', 'request_id']);
        $fresh = $meeting->fresh();
        $this->assertSame(0, $fresh->events()->count());
        $this->assertNull($fresh->participants);
        $this->assertNotNull($fresh->data_purged_at);
        // A worker callback for the purged meeting is refused (410), so its state cannot come back either.
        $this->postJson(route('mida-meet.callback.state', $meeting->uuid), ['status' => 'ended', 'generation' => $meeting->generation, 'participants' => ['Ana']],
            ['Authorization' => 'Bearer callback', 'X-Mida-Meet-Delivery' => 'state:p1'])->assertStatus(410);
        $this->assertNull($meeting->fresh()->participants);
    }

    public function test_stop_capture_after_the_end_still_reaches_the_worker_while_it_holds_the_meeting_and_is_idempotent(): void
    {
        foreach (['ended', 'failed'] as $status) {
            $meeting = $this->meeting($status);
            Http::fake(fn () => Http::response(['ok' => true], 200));
            foreach ([1, 2] as $attempt) {
                $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'stop_capture', 'retry_key' => 'stop-1'])->assertSessionHas('success');
            }
            // The same retry key goes to the worker both times (its stop() answers a repeated id with the same result).
            $this->assertCount(2, Http::recorded(fn (HttpRequest $r) => $r['generation'] === $meeting->generation && $r['request_id'] === 'stop-1'));
            Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'stop_capture' && $r['generation'] === $meeting->generation && $r['request_id'] === 'stop-1');
        }
    }

    public function test_meeting_payload_says_whether_the_worker_released_the_meeting(): void
    {
        $meeting = $this->meeting('ended');
        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $meeting->uuid))->assertOk()->assertJsonPath('meeting.worker_released', false);
        $meeting->forceFill(['worker_released_at' => now()])->save();
        $this->actingAs($this->ceo)->getJson(route('mida-meetings.state', $meeting->uuid))->assertOk()->assertJsonPath('meeting.worker_released', true);
    }
}
