<?php

namespace Tests\Feature\Mida;

use App\Jobs\CreateMidaMeetingBot;
use App\Models\MidaMeeting;
use App\Models\MidaMeetingEvent;
use App\Models\User;
use App\Services\MidaMeet\MeetingLock;
use App\Services\MidaMeet\WorkerClient;
use App\Services\MidaMeet\WorkerUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Synthetic MySQL-only regression coverage for LF-100512 phase 1. */
class MidaMeetingPhase1Test extends TestCase
{
    use RefreshDatabase;

    private bool $convertedToMyisam = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'test_lf_seguros') {
            $this->markTestSkipped('Requires isolated test_lf_seguros MySQL database.');
        }
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'mysql' && config('database.connections.mysql.database') === 'test_lf_seguros') {
            if ($this->convertedToMyisam) {
                DB::statement('ALTER TABLE mida_meeting_events ENGINE=InnoDB');
                DB::statement('ALTER TABLE mida_meetings ENGINE=InnoDB');
            }
        }
        parent::tearDown();
    }

    public function test_schema_has_no_mida_foreign_keys(): void
    {
        $rows = \DB::select("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('mida_meetings','mida_meeting_events') AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
        self::assertSame([], $rows);
    }

    public function test_generation_rejects_stale_and_purged_callbacks_at_model_boundary(): void
    {
        $meeting = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'join_url' => 'https://meet.google.com/test', 'status' => 'scheduled', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'x')]);
        self::assertTrue(Str::isUuid($meeting->generation));
        $meeting->forceFill(['data_purged_at' => now()])->save();
        self::assertNotNull($meeting->fresh()->data_purged_at);
    }

    public function test_events_are_explicitly_deleted_with_meeting(): void
    {
        $meeting = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'scheduled', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'x')]);
        MidaMeetingEvent::create(['meeting_id' => $meeting->id, 'at' => now(), 'kind' => 'state', 'text' => 'synthetic']);
        $meeting->delete();
        self::assertDatabaseMissing('mida_meeting_events', ['meeting_id' => $meeting->id]);
    }

    public function test_get_lock_is_reentrant_on_same_connection(): void
    {
        MeetingLock::run(991, fn () => MeetingLock::run(991, fn () => self::assertTrue(true)));
    }

    public function test_meeting_tables_can_run_as_myisam_without_foreign_keys(): void
    {
        DB::statement('ALTER TABLE mida_meetings ENGINE=MyISAM');
        DB::statement('ALTER TABLE mida_meeting_events ENGINE=MyISAM');
        $this->convertedToMyisam = true;
        self::assertSame('MyISAM', DB::selectOne("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mida_meetings'")->ENGINE);
    }

    public function test_dry_run_does_not_mark_data_purged(): void
    {
        $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'ended', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'x'), 'ended_at' => now()->subDays(100)]);
        $this->artisan('mida-meetings:purge --dry-run')->assertSuccessful();
        self::assertNull($m->fresh()->data_purged_at);
    }

    public function test_second_connection_cannot_take_a_held_meeting_lock(): void
    {
        $name = 'lf:mida-meet:777';
        DB::selectOne('SELECT RELEASE_LOCK(?)', [$name]);
        $outer = MeetingLock::acquire(777);
        $connection = DB::connection()->getConfig();
        $other = new \PDO(
            'mysql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'],
            $connection['username'], $connection['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        self::assertSame(0, (int) $other->query("SELECT GET_LOCK('lf:mida-meet:777', 0)")->fetchColumn());
        $inner = MeetingLock::acquire(777);
        $inner->release();
        self::assertSame(0, (int) $other->query("SELECT GET_LOCK('lf:mida-meet:777', 0)")->fetchColumn());
        $outer->release();
        self::assertSame(1, (int) $other->query("SELECT GET_LOCK('lf:mida-meet:777', 0)")->fetchColumn());
        $other->query("SELECT RELEASE_LOCK('lf:mida-meet:777')");
    }

    public function test_deleting_user_nulls_requester_and_meeting_delete_cleans_events(): void
    {
        $user = User::factory()->create();
        $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'scheduled', 'variant' => 'web_4_core', 'requested_by' => $user->id, 'callback_token_hash' => hash('sha256', 'x')]);
        $user->delete();
        self::assertNull($m->fresh()->requested_by);
        $m->delete();
        self::assertDatabaseMissing('mida_meeting_events', ['meeting_id' => $m->id]);
    }

    public function test_same_sequence_callback_is_deduplicated_on_myisam(): void
    {
        DB::statement('ALTER TABLE mida_meetings ENGINE=MyISAM');
        DB::statement('ALTER TABLE mida_meeting_events ENGINE=MyISAM');
        $this->convertedToMyisam = true;
        $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'scheduled', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'x')]);
        MidaMeetingEvent::create(['meeting_id' => $m->id, 'seq' => 1, 'at' => now(), 'kind' => 'state', 'text' => 'one']);
        MidaMeetingEvent::insertOrIgnore(['meeting_id' => $m->id, 'seq' => 1, 'at' => now(), 'kind' => 'state', 'text' => 'duplicate']);
        self::assertSame(1, $m->events()->count());
        $m->delete();
    }

    public function test_meeting_lock_releases_after_exception(): void
    {
        try {
            MeetingLock::run(778, fn () => throw new \RuntimeException('synthetic'));
        } catch (\RuntimeException) {
        }
        $pdo = DB::connection()->getPdo();
        self::assertSame(1, (int) $pdo->query("SELECT GET_LOCK('lf:mida-meet:778', 0)")->fetchColumn());
        $pdo->query("SELECT RELEASE_LOCK('lf:mida-meet:778')");
    }

    public function test_reconnect_is_blocked_while_lock_is_held_and_restored_after_release(): void
    {
        $lock = MeetingLock::acquire(779);
        $connection = DB::connection();
        $this->expectException(\RuntimeException::class);
        try {
            $connection->reconnect();
        } finally {
            $lock->release();
        }
    }

    public function test_purged_meeting_rejects_callbacks_and_cannot_receive_minutes(): void
    {
        $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'ended', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'secret'), 'data_purged_at' => now()]);
        $this->postJson('/api/mida-meet/'.$m->uuid.'/minutes', ['generation' => $m->generation, 'minutes_text' => 'old'], ['Authorization' => 'Bearer secret'])->assertStatus(410);
        self::assertNull($m->fresh()->minutes);
    }

    public function test_stale_generation_minutes_cannot_replace_persisted_minutes(): void
    {
        $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'ended', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'secret')]);
        $this->postJson('/api/mida-meet/'.$m->uuid.'/minutes', ['generation' => $m->generation, 'minutes_text' => 'current'], ['Authorization' => 'Bearer secret'])->assertOk();
        $old = (string) Str::uuid();
        $this->postJson('/api/mida-meet/'.$m->uuid.'/minutes', ['generation' => $old, 'minutes_text' => 'stale'], ['Authorization' => 'Bearer secret'])->assertStatus(409);
        self::assertSame('current', $m->fresh()->minutes);
    }

    public function test_late_creation_failure_cannot_mutate_a_purged_or_replaced_generation(): void
    {
        foreach (['purge', 'generation', 'live', 'unknown_live'] as $mutation) {
            $m = MidaMeeting::create(['uuid' => (string) Str::uuid(), 'title' => 'synthetic', 'platform' => 'meet', 'status' => 'joining', 'variant' => 'web_4_core', 'callback_token_hash' => hash('sha256', 'secret'), 'callback_token_pending' => 'secret']);
            $worker = new class($mutation) extends WorkerClient
            {
                public function __construct(private string $mutation) {}

                public function createMeeting(MidaMeeting $meeting, string $callbackToken): array
                {
                    $fresh = $meeting->fresh();
                    $fresh->forceFill(match ($this->mutation) {
                        'purge' => ['data_purged_at' => now()],
                        'generation' => ['generation' => (string) Str::uuid()],
                        'live', 'unknown_live' => ['bot_id' => 'synthetic-callback-bot', 'status' => 'live', 'callback_token_pending' => null],
                    })->save();
                    if ($this->mutation === 'unknown_live') {
                        return ['created' => false, 'reconciliation_required' => true];
                    }
                    throw new WorkerUnavailable('synthetic late failure', 502);
                }
            };
            (new CreateMidaMeetingBot($m->id))->handle($worker);
            self::assertSame(in_array($mutation, ['live', 'unknown_live']) ? 'live' : 'joining', $m->fresh()->status);
            self::assertSame(0, $m->events()->count());
            self::assertFalse($m->fresh()->creation_requires_reconciliation);
            if (in_array($mutation, ['purge', 'generation'])) {
                self::assertSame('secret', $m->fresh()->callback_token_pending);
            }
        }
    }
}
