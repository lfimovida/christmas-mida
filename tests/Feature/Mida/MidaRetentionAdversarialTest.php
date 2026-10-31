<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaRetentionAdversarialTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;
    use \Tests\Concerns\ControlsMidaRetentionEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.retention_purge_enabled' => true]);
        $this->setRetentionPurgeEnvironment('true');
        $this->setUpProcessEmail();
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        $this->restoreRetentionPurgeEnvironment();
        parent::tearDown();
    }

    public static function missingPolicy(): array
    {
        return [[null], [''], [0], [-1], ['2.5'], [true], [false], ['unapproved'], [' 90'], ['90 '], ['090'], ['1e2'], ['+90'], ['9223372036854775808'], [PHP_INT_MAX]];
    }

    #[DataProvider('missingPolicy')]
    public function test_explicit_invalid_policy_cannot_delete_history(mixed $policy): void
    {
        $user = $this->staff('CEO', 'retention-pending@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => now()->subYears(2), 'updated_at' => now()->subYears(2)]);
        config(['services.mida.retention_days' => $policy]);

        $this->artisan('mida:prune-private-history')->assertFailed();

        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
    }

    public function test_approved_default_and_daily_schedule_remain_active_with_mida_off(): void
    {
        $this->assertSame(90, config('services.mida.retention_days'));
        config(['services.mida.enabled' => false]);
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command ?? '', 'mida:prune-private-history'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
        config(['services.mida.retention_days' => null]);
        $this->assertTrue($event->filtersPass($this->app), 'Invalid config must be reported by the command instead of silently skipped.');
    }

    public static function boundaries(): array
    {
        return [['UTC', -1, false], ['UTC', 0, true], ['UTC', 1, true], ['Europe/Lisbon', -1, false], ['Europe/Lisbon', 0, true], ['Europe/Lisbon', 1, true]];
    }

    public function test_disabled_purge_preserves_normal_opaque_history_and_quarantine_but_allows_dry_run(): void
    {
        $user = $this->staff('CEO', 'retention-disabled@synthetic.test');
        $date = now()->subDays(100);
        $normal = MidaConversation::create(['user_id' => $user->id, 'title' => 'SYNTHETIC_NORMAL', 'created_at' => $date, 'updated_at' => $date]);
        $visible = $normal->messages()->create(['role' => 'assistant', 'created_at' => $date]);
        $this->assertSame(1, app(\App\Services\Mida\MidaFragmentStore::class)->write($visible, [['content' => 'SYNTHETIC_VISIBLE']], $user, []));
        DB::table('mida_conversations')->where('id', $normal->id)->update(['updated_at' => $date]);
        $opaque = MidaConversation::create(['user_id' => $user->id, 'title' => 'SYNTHETIC_OPAQUE', 'created_at' => $date, 'updated_at' => $date]);
        $hidden = $opaque->messages()->create(['role' => 'assistant', 'content' => 'SYNTHETIC_LEGACY', 'created_at' => $date]);
        $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'old', 'value' => 'SYNTHETIC', 'source' => 'stated', 'retention_started_at' => $date->copy()->utc()->format('Y-m-d H:i:s')]);
        $this->assertSame('SYNTHETIC_VISIBLE', $visible->fresh()->content);
        $this->assertSame('Removido', $hidden->fresh()->content);
        config(['services.mida.retention_purge_enabled' => false]);
        $this->setRetentionPurgeEnvironment('false');
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->artisan('mida:prune-private-history', ['--dry-run' => true])
            ->expectsOutputToContain('conversations=2, quarantined_memories=1, failures=0')->assertSuccessful();
        $this->assertDatabaseHas('mida_conversations', ['id' => $normal->id]);
        $this->assertDatabaseHas('mida_conversations', ['id' => $opaque->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertFalse(DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->exists());
    }

    #[DataProvider('boundaries')]
    public function test_default_window_is_inclusive_and_dry_run_is_safe(string $timezone, int $extraSeconds, bool $expired): void
    {
        config(['app.timezone' => $timezone]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-06-20 12:00:00', $timezone));
        $user = $this->staff('CEO', 'retention-boundary@synthetic.test');
        $date = now()->setTimezone($timezone)->subDays(90)->subSeconds($extraSeconds)->format('Y-m-d H:i:s');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $date, 'updated_at' => $date]);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'SYNTHETIC_BOUNDARY', 'created_at' => $date]);
        $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'boundary', 'value' => 'SYNTHETIC_MEMORY', 'source' => 'stated', 'created_at' => $date, 'updated_at' => $date, 'retention_started_at' => \Illuminate\Support\Carbon::parse($date, $timezone)->utc()->format('Y-m-d H:i:s')]);

        $this->artisan('mida:prune-private-history', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseHas('mida_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertFalse(DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->exists());
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertSame(! $expired, DB::table('mida_conversations')->where('id', $chat->id)->exists());
        $this->assertSame(! $expired, DB::table('mida_memories')->where('id', $memory->id)->exists());
        $this->artisan('mida:prune-private-history')->assertSuccessful();
    }

    public function test_old_conversation_does_not_shorten_young_quarantine_and_own_dates_are_not_usage_dates(): void
    {
        $user = $this->staff('CEO', 'retention-own-date@synthetic.test');
        $old = now()->subDays(91);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);
        $young = MidaMemory::create(['user_id' => $user->id, 'key' => 'young', 'value' => 'YOUNG_QUARANTINE', 'source' => 'stated']);
        $changed = MidaMemory::create(['user_id' => $user->id, 'key' => 'changed', 'value' => 'CHANGED_QUARANTINE', 'source' => 'stated', 'created_at' => $old, 'updated_at' => now()->subDay(), 'retention_started_at' => now()->subDay()->utc()->format('Y-m-d H:i:s')]);
        $expired = MidaMemory::create(['user_id' => $user->id, 'key' => 'expired', 'value' => 'OLD_QUARANTINE', 'source' => 'stated', 'created_at' => $old, 'updated_at' => $old, 'last_used_at' => now(), 'retention_started_at' => $old->copy()->utc()->format('Y-m-d H:i:s')]);
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseMissing('mida_conversations', ['id' => $chat->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $young->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $changed->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $expired->id]);
        // Explicit erasure retains its stronger existing privacy semantics.
        $explicit = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(\App\Services\Mida\MidaFragmentStore::class)->deleteConversation($explicit);
        $this->assertDatabaseMissing('mida_memories', ['id' => $young->id]);
    }

    public function test_missing_or_out_of_range_dates_are_preserved_reported_and_do_not_block_other_rows(): void
    {
        Log::spy();
        $user = $this->staff('CEO', 'retention-anomaly@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'PRIVATE_TITLE_ANOMALY']);
        // A corrupt independent clock must be reported rather than falling
        // back to generic timestamps. Normal inserts cannot create NULL clocks.
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = ''");
        try {
            $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'PRIVATE_KEY', 'value' => 'PRIVATE_VALUE', 'source' => 'stated', 'retention_started_at' => '0999-12-31 12:00:00']);
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }
        $healthy = MidaMemory::create(['user_id' => $user->id, 'key' => 'healthy', 'value' => 'OLD', 'source' => 'stated', 'created_at' => now()->subDays(91), 'updated_at' => now()->subDays(91), 'retention_started_at' => now()->subDays(91)->utc()->format('Y-m-d H:i:s')]);
        DB::table('mida_conversations')->where('id', $chat->id)->update(['updated_at' => null, 'created_at' => null]);
        DB::table('mida_memories')->where('id', $memory->id)->update(['updated_at' => null, 'created_at' => null]);
        $this->assertSame('0999-12-31 12:00:00', DB::table('mida_memories')->where('id', $memory->id)->value('retention_started_at'));
        $this->assertSame(1, Artisan::call('mida:prune-private-history'));
        $this->assertStringContainsString('failures=2', Artisan::output());
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $healthy->id]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'PRIVATE_'))->twice();

        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = ''");
        try {
            DB::table('mida_memories')->where('id', $memory->id)->update(['created_at' => '0000-00-00 00:00:00']);
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
    }

    public function test_missing_message_date_prevents_expiry_and_latest_activity_controls_history(): void
    {
        $user = $this->staff('CEO', 'retention-message-date@synthetic.test');
        $old = now()->subDays(100);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);
        $message = $chat->messages()->create(['role' => 'user', 'content' => 'SYNTHETIC_MESSAGE']);
        DB::table('mida_messages')->where('id', $message->id)->update(['created_at' => null]);
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        DB::table('mida_messages')->where('id', $message->id)->update(['created_at' => now()->subDays(89)]);
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        DB::table('mida_messages')->where('id', $message->id)->update(['created_at' => now()->subDays(90)]);
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
    }

    public function test_ambiguous_lisbon_dates_use_later_occurrence_and_invalid_dates_are_preserved(): void
    {
        config(['app.timezone' => 'Europe/Lisbon']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-03-01 12:00:00', 'Europe/Lisbon'));
        $user = $this->staff('CEO', 'retention-dst@synthetic.test');
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'SYNTHETIC_DST']);
        foreach (['2026-10-25 01:30:00'] as $date) {
            DB::table('mida_conversations')->where('id', $conversation->id)->update(['created_at' => $date, 'updated_at' => $date]);
            $this->artisan('mida:prune-private-history')->assertSuccessful();
            $this->assertDatabaseMissing('mida_conversations', ['id' => $conversation->id]);
        }
        // MySQL TIMESTAMP itself refuses the missing spring hour. Exercise
        // malformed legacy date inputs at the parser without weakening DB mode.
        $parser = new \ReflectionMethod(\App\Console\Commands\PruneMidaPrivateHistory::class, 'persistedDate');
        $later = $parser->invoke(app(\App\Console\Commands\PruneMidaPrivateHistory::class), '2026-10-25 01:30:00');
        $this->assertSame('2026-10-25 01:30:00', $later->copy()->utc()->format('Y-m-d H:i:s'));
        foreach (['2026-03-29 01:30:00', '2026-02-30 12:00:00'] as $invalid) {
            try {
                $parser->invoke(app(\App\Console\Commands\PruneMidaPrivateHistory::class), $invalid);
                $this->fail('An invalid persisted date must not become another date.');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([-1, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([0, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([1, true])]
    public function test_repeated_hour_has_an_inclusive_ninety_day_boundary(int $seconds, bool $expired): void
    {
        config(['app.timezone' => 'Europe/Lisbon']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-23 01:30:00', 'UTC')->addSeconds($seconds));
        $user = $this->staff('CEO', 'dst-boundary@synthetic.test');
        $date = '2026-10-25 01:30:00';
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'SYNTHETIC_DST', 'created_at' => $date, 'updated_at' => $date]);
        $chat->messages()->create(['role' => 'user', 'content' => 'SYNTHETIC_DST', 'created_at' => $date]);
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertSame(! $expired, DB::table('mida_conversations')->where('id', $chat->id)->exists());
    }

    public function test_shared_window_erases_expired_chats_and_orphan_quarantine_without_crossing_owners(): void
    {
        config(['services.mida.retention_days' => 7, 'services.mida.enabled' => false]);
        $oldOwner = $this->staff('CEO', 'retention-old@synthetic.test');
        $other = $this->staff('CEO', 'retention-recent@synthetic.test');
        $old = now()->subDays(8);
        $chat = MidaConversation::create(['user_id' => $oldOwner->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'OLD_OPAQUE_HISTORY', 'created_at' => $old]);
        $orphan = MidaMemory::create(['user_id' => $other->id, 'key' => 'old', 'value' => 'OLD_ORPHAN_QUARANTINE', 'source' => 'stated', 'created_at' => $old, 'updated_at' => $old, 'retention_started_at' => $old->copy()->utc()->format('Y-m-d H:i:s')]);
        $recent = MidaMemory::create(['user_id' => $other->id, 'key' => 'recent', 'value' => 'RECENT_QUARANTINE', 'source' => 'stated']);
        app(MidaMemoryService::class)->remember($other, 'presentation', 'Responde com frases curtas', 'stated');
        DB::table('mida_memories')->where('user_id', $other->id)->where('key', 'presentation')->update(['created_at' => $old, 'updated_at' => $old]);

        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->artisan('mida:prune-private-history')->assertSuccessful();

        $this->assertDatabaseMissing('mida_conversations', ['id' => $chat->id]);
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $orphan->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $recent->id]);
        $this->assertDatabaseHas('mida_memories', ['user_id' => $other->id, 'key' => 'presentation']);
        $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $orphan->id)->value('revoked'));
    }

    public function test_latest_message_activity_keeps_an_old_conversation_and_dry_run_never_deletes(): void
    {
        config(['services.mida.retention_days' => 7]);
        $user = $this->staff('CEO', 'retention-activity@synthetic.test');
        $old = now()->subDays(8);
        $active = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);
        $active->messages()->create(['role' => 'user', 'content' => 'RECENT_ACTIVITY']);
        $expired = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);

        $this->artisan('mida:prune-private-history', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseHas('mida_conversations', ['id' => $expired->id]);
        $this->artisan('mida:prune-private-history')->assertSuccessful();

        $this->assertDatabaseHas('mida_conversations', ['id' => $active->id]);
        $this->assertDatabaseMissing('mida_conversations', ['id' => $expired->id]);
    }

    public function test_busy_owner_retention_is_retryable_and_never_claims_a_successful_purge(): void
    {
        config(['services.mida.retention_days' => 7]);
        $user = $this->staff('CEO', 'retention-busy@synthetic.test');
        $old = now()->subDays(8);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa', 'created_at' => $old, 'updated_at' => $old]);
        config(['database.connections.retention_blocker' => DB::connection()->getConfig()]);
        $blocker = DB::connection('retention_blocker');
        $name = 'mida-rgpd:'.substr(hash('sha256', $blocker->getDatabaseName()), 0, 16).':user:'.$user->id;
        $this->assertSame(1, (int) $blocker->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        try {
            $this->artisan('mida:prune-private-history')->assertFailed();
            $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        } finally {
            $blocker->select('SELECT RELEASE_LOCK(?)', [$name]);
            DB::purge('retention_blocker');
        }

        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseMissing('mida_conversations', ['id' => $chat->id]);
    }
}
