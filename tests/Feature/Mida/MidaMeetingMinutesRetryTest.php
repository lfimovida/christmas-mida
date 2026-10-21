<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\MidaMeet\MeetingMinutes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaMeetingMinutesRetryTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('CEO', 'web');
        $this->ceo = User::factory()->create(['email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
        Http::preventStrayRequests();
        config(['services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => 'secret']);
    }

    private function meeting(string $status = 'ended', ?string $minutes = null): MidaMeeting
    {
        return MidaMeeting::create([
            'uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(),
            'title' => 'Ata sintética', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/123', 'variant' => 'web_gpu',
            'requested_by' => $this->ceo->id, 'status' => $status,
            'muted' => false, 'suggestions_enabled' => true, 'minutes' => $minutes,
            'callback_token_hash' => hash('sha256', 'synthetic-callback'),
        ]);
    }

    public function test_active_meeting_rejects_retry_without_contacting_worker(): void
    {
        $meeting = $this->meeting('live');
        Http::fake();
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])
            ->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_terminal_retry_forwards_generation_and_request_id(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn (HttpRequest $request) => Http::response(['ok' => true, 'retry' => ['status' => 'running']], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])
            ->assertSessionHas('success');
        Http::assertSent(function (HttpRequest $request) use ($meeting) {
            return str_ends_with($request->url(), '/actions')
                && $request['action'] === 'retry_minutes'
                && $request['generation'] === $meeting->generation
                && is_string($request['request_id']);
        });
        $this->assertSame(1, $meeting->events()->where('kind', 'error')->count());
    }

    public function test_retry_timeout_reuses_pending_request_id(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => Http::response(['error' => 'busy'], 503));
        foreach (range(1, 2) as $_) {
            $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes']);
        }
        $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => str_ends_with($r->url(), '/actions'));
        $this->assertCount(2, $requests);
        $this->assertSame($requests->first()['request_id'], $requests->last()['request_id']);
        $this->assertSame(1, $meeting->fresh()->events()->where('kind', 'error')->count());
    }

    public function test_completed_minutes_cannot_be_retried_or_contact_worker(): void
    {
        $meeting = $this->meeting('ended', '# Ata final');
        Http::fake();
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])
            ->assertSessionHas('error');
        Http::assertNothingSent();
        $this->assertSame(0, $meeting->fresh()->events()->count());
    }

    public function test_non_owner_cannot_retry_another_users_meeting(): void
    {
        Role::findOrCreate('Consultant', 'web');
        $other = User::factory()->create(['email_verified_at' => now()]);
        $other->assignRole('Consultant');
        $meeting = $this->meeting();
        Http::fake();
        $this->actingAs($other)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_retry_key_is_bound_to_current_generation(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => Http::response(['ok' => true, 'retry' => ['status' => 'running']], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), [
            'action' => 'retry_minutes', 'retry_key' => 'client-key',
        ])->assertSessionHas('success');
        $request = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/actions'));
        $this->assertNotSame('client-key', $request['request_id']);
        $this->assertStringStartsWith('minutes-', $request['request_id']);
    }

    public function test_durable_minutes_close_pending_receipt_of_the_current_generation_only(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => Http::response(['ok' => true, 'retry' => ['status' => 'running']], 200));
        $old = $meeting->events()->create(['at' => now(), 'kind' => 'error', 'text' => json_encode([
            'type' => 'minutes_retry', 'generation' => 'old-generation', 'status' => 'pending', 'request_id' => 'old-request',
        ])]);
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes']);
        $this->assertSame(2, $meeting->events()->count());
        $result = MeetingMinutes::store($meeting, '# Recovered synthetic minutes', $meeting->generation);
        $this->assertTrue($result['stored']);
        $current = $meeting->events()->whereKeyNot($old->id)->firstOrFail();
        $this->assertSame('completed', json_decode($current->text, true)['status']);
        $this->assertSame('pending', json_decode($old->fresh()->text, true)['status']);
    }

    public function test_definitive_failure_closes_receipt_and_a_new_attempt_has_another_identity(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => Http::response(['ok' => true, 'retry' => ['status' => 'failed']], 200));
        foreach (range(1, 2) as $_) {
            $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes']);
        }
        $requests = collect(Http::recorded())->pluck('0');
        $this->assertNotSame($requests[0]['request_id'], $requests[1]['request_id']);
        $this->assertSame(['failed', 'failed'], $meeting->events()->get()->map(fn ($event) => json_decode($event->text, true)['status'])->all());
    }

    public function test_connection_timeout_preserves_the_idempotency_key(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Synthetic timeout'));
        foreach (range(1, 2) as $_) {
            $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])->assertSessionHas('error');
        }
        $this->assertSame(1, $meeting->events()->count());
        $this->assertSame('pending', json_decode($meeting->events()->first()->text, true)['status']);
    }

    public function test_expired_or_released_meetings_cannot_contact_worker(): void
    {
        Http::fake();
        foreach (['data_purged_at', 'worker_released_at'] as $column) {
            $meeting = $this->meeting();
            $meeting->forceFill([$column => now()])->save();
            $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])->assertSessionHas('error');
        }
        Http::assertNothingSent();
    }

    public function test_old_generation_minutes_cannot_complete_current_pending_retry(): void
    {
        $meeting = $this->meeting();
        Http::fake(fn () => Http::response(['ok' => true, 'retry' => ['status' => 'running']], 200));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes']);
        $result = MeetingMinutes::store($meeting, '# Old synthetic minutes', (string) Str::uuid());
        $this->assertFalse($result['stored']);
        $this->assertNull($meeting->fresh()->minutes);
        $this->assertSame('pending', json_decode($meeting->events()->first()->text, true)['status']);
    }

    public function test_worker_conflict_closes_retry_but_preserves_previous_results(): void
    {
        $meeting = $this->meeting();
        $meeting->forceFill(['previous_minutes' => '# Prior synthetic generation'])->save();
        Http::fake(fn () => Http::response(['error' => 'Synthetic retry limit'], 409));
        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes'])->assertSessionHas('error');
        $this->assertSame('failed', json_decode($meeting->events()->first()->text, true)['status']);
        $this->assertSame('# Prior synthetic generation', $meeting->fresh()->previous_minutes);
    }

    public function test_two_meetings_have_independent_retry_receipts_and_results(): void
    {
        $a = $this->meeting();
        $b = $this->meeting('failed');
        Http::fake(fn () => Http::response(['ok' => true, 'retry' => ['status' => 'running']], 200));
        foreach ([$a, $b] as $meeting) {
            $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'retry_minutes', 'retry_key' => 'same-client-key']);
        }
        $ra = json_decode($a->events()->first()->text, true);
        $rb = json_decode($b->events()->first()->text, true);
        $this->assertNotSame($ra['request_id'], $rb['request_id']);
        MeetingMinutes::store($a, '# A synthetic minutes', $a->generation);
        $this->assertNull($b->fresh()->minutes);
        $this->assertSame('pending', json_decode($b->events()->first()->text, true)['status']);
    }
}
