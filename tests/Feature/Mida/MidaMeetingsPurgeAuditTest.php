<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100934 (audit round 6) — mida-meetings:purge cases no other test pins.
 * Each test was seen failing with its mutant applied (card).
 */
class MidaMeetingsPurgeAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create();
    }

    private function meeting(string $status, ?int $endedDaysAgo, int $createdDaysAgo = 0): MidaMeeting
    {
        $uuid = (string) Str::uuid();
        Storage::disk('local')->put("mida-meetings/{$uuid}/recording.mp4", 'mp4');
        Storage::disk('local')->put("mida-meetings/{$uuid}/transcript.txt", 'texto');

        $meeting = new MidaMeeting([
            'uuid' => $uuid,
            'title' => 'Reunião sintética',
            'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/1?pwd=x',
            'variant' => 'web_gpu',
            'requested_by' => $this->owner->id,
            'status' => $status,
            'ended_at' => $endedDaysAgo === null ? null : now()->subDays($endedDaysAgo),
            'minutes' => 'Ata',
            'participants' => ['Ana'],
            'recording_path' => "mida-meetings/{$uuid}/recording.mp4",
            'transcript_path' => "mida-meetings/{$uuid}/transcript.txt",
        ]);
        $meeting->issueCallbackToken();
        $meeting->save();
        $meeting->forceFill(['created_at' => now()->subDays($createdDaysAgo)])->saveQuietly();
        MidaMeetingEvent::create(['meeting_id' => $meeting->id, 'at' => now(), 'kind' => 'transcript', 'text' => 'olá']);

        return $meeting;
    }

    /** P14: a FAILED meeting loses its data like an ended one (counted from its end). */
    public function test_a_failed_meeting_is_purged_like_an_ended_one(): void
    {
        $failed = $this->meeting(MidaMeeting::STATUS_FAILED, 91, 92);

        $this->artisan('mida-meetings:purge')->assertSuccessful();

        $failed->refresh();
        $this->assertNull($failed->recording_path);
        $this->assertNull($failed->transcript_path);
        $this->assertNull($failed->participants);
        $this->assertSame(0, $failed->events()->count());
        Storage::disk('local')->assertMissing("mida-meetings/{$failed->uuid}/recording.mp4");
        $this->assertSame('Ata', $failed->minutes);
    }

    /**
     * P2: a meeting live for 40 days (not yet stuck: < 90) is not a purge
     * candidate. The real run is also protected by the recheck under the lock,
     * but the dry-run counts straight from the query: it must report 0.
     */
    public function test_a_live_meeting_under_the_stuck_limit_is_not_a_candidate(): void
    {
        $live = $this->meeting(MidaMeeting::STATUS_LIVE, null, 40);

        $this->artisan('mida-meetings:purge', ['--dry-run' => true])
            ->expectsOutputToContain('[simulação] Gravações: 0 · transcrições: 0 · eventos: 0')
            ->assertSuccessful();

        $this->artisan('mida-meetings:purge')->assertSuccessful();
        $live->refresh();
        $this->assertNotNull($live->recording_path);
        Storage::disk('local')->assertExists($live->recording_path);
        $this->assertSame(1, $live->events()->count());
    }
}
