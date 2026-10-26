<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingArtifacts;
use App\Services\MidaMeet\WorkerClient;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MidaMeetingAudioArtifactTest extends TestCase
{
    use RefreshDatabase;

    private MidaMeeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->meeting = MidaMeeting::create([
            'uuid' => (string) Str::uuid(), 'title' => 'Synthetic audio meeting',
            'platform' => 'zoom', 'variant' => 'web_4_core', 'status' => 'ended',
            'ended_at' => now(), 'callback_token_hash' => hash('sha256', 'synthetic'),
        ]);
    }

    private function worker(string $body, string $type = 'audio/mpeg'): WorkerClient
    {
        $meeting = $this->meeting;

        return new class($body, $type) extends WorkerClient
        {
            public function __construct(private string $body, private string $type) {}

            public function manifest(MidaMeeting $meeting): array
            {
                $entry = ['status' => 'ready', 'size' => strlen($this->body), 'sha256' => hash('sha256', $this->body), 'content_type' => $this->type];

                return ['uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'status' => 'ended', 'artifacts' => [
                    'recording' => $entry, 'transcript' => ['status' => 'not_produced'], 'minutes' => ['status' => 'not_produced'],
                ]];
            }

            public function artifact(MidaMeeting $meeting, string $kind): ?Response
            {
                return $kind === 'recording' ? new Response(new PsrResponse(200, ['Content-Type' => $this->type], $this->body)) : null;
            }

            public function acknowledge(MidaMeeting $meeting, array $receipts): void {}

            public function release(MidaMeeting $meeting): void {}
        };
    }

    public function test_valid_mp3_is_copied_with_hash_and_receipt(): void
    {
        // Same MPEG-1 Layer III silent frames used by the actual avatar playback fixture.
        $body = str_repeat("\xff\xfb\x90\x64".str_repeat("\0", 413), 3);
        $worker = $this->worker($body);
        $artifacts = new MeetingArtifacts($worker);
        self::assertTrue($artifacts->copyFromWorker($this->meeting));
        $stored = $this->meeting->fresh();
        self::assertStringEndsWith('.mp3', $stored->recording_path);
        self::assertSame(hash('sha256', $body), $stored->artifact_receipts['recording']['sha256']);
        self::assertTrue($artifacts->receiptsIntact($stored));
    }

    public function test_text_and_mislabeled_mp4_are_rejected(): void
    {
        foreach ([['plain text', 'audio/mpeg'], ['ID3'.str_repeat("\0", 32), 'audio/mpeg'], [pack('N', 24).'ftypisom'.str_repeat("\0", 16), 'audio/mpeg']] as [$body, $type]) {
            $worker = $this->worker($body, $type);
            $artifacts = new MeetingArtifacts($worker);
            try {
                $artifacts->copyFromWorker($this->meeting);
                self::fail('Invalid MP3 must not be published');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('invalid', $error->getMessage());
            }
            self::assertEmpty($this->meeting->fresh()->artifact_receipts);
            self::assertNull($this->meeting->fresh()->recording_path);
        }
    }
}
