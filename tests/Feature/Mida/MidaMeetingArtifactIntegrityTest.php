<?php

namespace Tests\Feature\Mida;

use App\Jobs\CopyMidaMeetingArtifacts;
use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\MeetingMinutes;
use App\Services\MidaMeet\MeetingState;
use App\Services\MidaMeet\WorkerClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MidaMeetingArtifactIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private MidaMeeting $meeting;

    private WorkerClient $worker;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        Storage::fake('local');
        $this->meeting = MidaMeeting::create([
            'uuid' => (string) Str::uuid(), 'title' => 'Synthetic integrity meeting',
            'platform' => 'meet', 'variant' => 'web_4_core', 'status' => 'ended',
            'ended_at' => now(), 'callback_token_hash' => hash('sha256', 'synthetic'),
        ]);
        $this->worker = new class($this->meeting) extends WorkerClient
        {
            public array $files;

            public array $overrides = [];

            public int $acks = 0;

            public int $deletes = 0;

            public array $missing = [];

            public ?array $usage = null;

            public function __construct(private MidaMeeting $meeting)
            {
                $this->files = [
                    'recording' => [pack('N', 24).'ftypisom'.str_repeat("\0", 16), 'video/mp4'],
                    'transcript' => ['Synthetic transcript.', 'text/plain'],
                    'minutes' => ['# Synthetic minutes', 'text/markdown'],
                ];
            }

            public function manifest(MidaMeeting $meeting): array
            {
                $entries = [];
                foreach ($this->files as $kind => [$body, $type]) {
                    $entries[$kind] = ['status' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'content_type' => $type];
                }

                return ['uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'status' => 'ended',
                    'usage' => $this->usage ?? ['session' => $meeting->generation, 'llm_tokens' => 40],
                    'artifacts' => array_replace($entries, $this->overrides)];
            }

            public function artifact(MidaMeeting $meeting, string $kind): ?Response
            {
                return in_array($kind, $this->missing, true) ? null
                    : new Response(new PsrResponse(200, ['Content-Type' => $this->files[$kind][1]], $this->files[$kind][0]));
            }

            public function acknowledge(MidaMeeting $meeting, array $receipts): void
            {
                $this->acks++;
            }

            public function release(MidaMeeting $meeting): void
            {
                $this->deletes++;
            }
        };
    }

    public function test_lost_minutes_callback_is_recovered_and_only_verified_receipts_allow_release(): void
    {
        $artifacts = new MeetingArtifacts($this->worker);
        $job = new CopyMidaMeetingArtifacts($this->meeting->id, true);
        $job->handle($artifacts, $this->worker);
        $this->meeting->refresh();
        self::assertSame('# Synthetic minutes', $this->meeting->minutes);
        self::assertNotNull($this->meeting->worker_released_at);
        self::assertTrue($artifacts->receiptsIntact($this->meeting));
        self::assertSame(1, $this->worker->acks);
        self::assertSame(1, $this->worker->deletes);
        $job->handle($artifacts, $this->worker);
        self::assertSame(1, $this->worker->deletes);
    }

    public function test_state_minutes_manifest_and_sync_share_one_financial_session_without_legacy_session_field(): void
    {
        $usage = ['llm_tokens' => 40, 'tts_chars' => 20];
        MeetingState::apply($this->meeting, ['generation' => $this->meeting->generation, 'status' => 'ended', 'usage' => $usage]);
        MeetingMinutes::store($this->meeting, '# Synthetic minutes', $this->meeting->generation, $usage);
        $this->worker->usage = $usage;
        $artifacts = new MeetingArtifacts($this->worker);
        $artifacts->copyFromWorker($this->meeting->fresh());
        $artifacts->copyFromWorker($this->meeting->fresh());
        $stored = $this->meeting->fresh()->usage;
        self::assertSame(40, $stored['llm_tokens']);
        self::assertSame(20, $stored['tts_chars']);
        self::assertCount(1, $stored['sessions']);
        self::assertSame($this->meeting->generation, $stored['sessions'][0]['session']);
    }

    public function test_checksum_failure_never_publishes_a_receipt_or_releases_the_worker(): void
    {
        $entry = $this->worker->manifest($this->meeting)['artifacts']['recording'];
        $entry['sha256'] = str_repeat('a', 64);
        $this->worker->overrides['recording'] = $entry;
        (new CopyMidaMeetingArtifacts($this->meeting->id, true))->handle(new MeetingArtifacts($this->worker), $this->worker);
        self::assertEmpty($this->meeting->fresh()->artifact_receipts);
        self::assertSame(0, $this->worker->deletes);
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_404_never_becomes_delivery_proof_after_twenty_four_hours(): void
    {
        $this->meeting->forceFill(['ended_at' => now()->subHours(25)])->save();
        $this->worker->missing = ['recording'];
        (new CopyMidaMeetingArtifacts($this->meeting->id, true))->handle(new MeetingArtifacts($this->worker), $this->worker);
        self::assertNull($this->meeting->fresh()->worker_released_at);
        self::assertSame(0, $this->worker->acks);
        self::assertSame(0, $this->worker->deletes);
    }

    public function test_pending_or_failed_minutes_are_never_replaced_with_empty_content(): void
    {
        foreach (['pending', 'failed'] as $status) {
            $this->worker->overrides['minutes'] = ['status' => $status];
            (new CopyMidaMeetingArtifacts($this->meeting->id, true))->handle(new MeetingArtifacts($this->worker), $this->worker);
            self::assertNull($this->meeting->fresh()->minutes);
            self::assertSame(0, $this->worker->deletes);
        }
    }

    public function test_failed_meeting_can_recover_its_own_artifacts(): void
    {
        $this->meeting->forceFill(['status' => 'failed'])->save();
        (new CopyMidaMeetingArtifacts($this->meeting->id, true))->handle(new MeetingArtifacts($this->worker), $this->worker);
        self::assertNotNull($this->meeting->fresh()->worker_released_at);
    }

    public function test_disk_full_and_rename_failure_do_not_publish_receipts(): void
    {
        foreach (['write', 'rename'] as $failure) {
            $artifacts = new class($this->worker, $failure) extends MeetingArtifacts
            {
                public function __construct(WorkerClient $worker, private string $failure)
                {
                    parent::__construct($worker);
                }

                protected function writeChunk($output, string $chunk): int|false
                {
                    return $this->failure === 'write' ? false : parent::writeChunk($output, $chunk);
                }

                protected function publish(string $temp, string $target): bool
                {
                    return false;
                }
            };
            (new CopyMidaMeetingArtifacts($this->meeting->id, true))->handle($artifacts, $this->worker);
            self::assertEmpty($this->meeting->fresh()->artifact_receipts);
            self::assertSame([], Storage::disk('local')->allFiles());
            self::assertSame(0, $this->worker->deletes);
        }
    }

    public function test_partial_file_and_generation_mismatch_cannot_be_reused(): void
    {
        $path = $this->meeting->storageDir().'/'.$this->meeting->generation.'/recording.mp4';
        Storage::disk('local')->put($path, 'partial');
        $entry = $this->worker->manifest($this->meeting)['artifacts']['recording'];
        $this->meeting->forceFill(['artifact_receipts' => ['recording' => $entry + ['generation' => (string) Str::uuid(), 'path' => $path]]])->save();
        $artifacts = new MeetingArtifacts($this->worker);
        self::assertFalse($artifacts->receiptsIntact($this->meeting));
        self::assertTrue($artifacts->copyFromWorker($this->meeting));
        $this->meeting->refresh();
        self::assertTrue($artifacts->receiptsIntact($this->meeting));
        self::assertNotSame($path, $this->meeting->recording_path);
    }
}
